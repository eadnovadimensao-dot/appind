<?php
// Convite em massa dos membros ativos que ainda não têm usuário — pedido do
// usuário em 2026-11-12: mandar aos poucos (30/dia) em vez de tudo de uma vez,
// pra não estourar o volume de WhatsApp nem deixar gente esperando o link vencer
// (invite_token vence em 3 dias, por isso criar+enviar é sempre no mesmo passo,
// nunca cria usuário num dia pra avisar só dias depois).
// Liga/desliga em church_settings (bulk_invite_enabled, chave da sede).
//
// [2026-12-03] Dois achados no mesmo dia, corrigidos juntos:
// 1) A chamada queue_bulk_member_invites() tinha sumido de cron_whatsapp_queue.php
//    (só existia via edição direta por FTP, nunca foi commitada) — parou de rodar
//    em 17/11 sem ninguém notar, 16 dias sem convidar ninguém novo.
// 2) Quem recebia o convite e deixava o link (3 dias) vencer sem ativar ficava
//    travado pra sempre: a query de elegibilidade só olhava "membro sem usuário
//    nenhum", e criar o usuário (mesmo com convite nunca usado) já tirava a
//    pessoa da lista. Agora reaproveita o orçamento diário (depois de atender
//    quem é novo) pra gerar um link novo pra quem já tem usuário mas o convite
//    expirou sem ser usado.

const BULK_INVITE_DAILY_COUNT = 30;

/**
 * Chamada pelo cron a cada minuto. Uma vez por dia (se ligado em Usuários):
 * 1) cria usuário (perfil Membro) e enfileira o convite por WhatsApp pros
 *    próximos membros ativos sem usuário e com e-mail cadastrado (login exige
 *    e-mail); 2) com o que sobrar do orçamento diário, gera um link novo pros
 *    convites já criados que venceram sem a pessoa ativar. Ganhar usuário já
 *    tira o membro da lista de elegíveis sozinho — só precisa de um marcador
 *    de "já rodou hoje".
 */
function queue_bulk_member_invites(PDO $db): void {
    if (setting('bulk_invite_enabled', '0', SEDE_ID) !== '1') return;

    // Reserva o dia antes de processar: duas execuções do cron no mesmo minuto não duplicam o envio.
    $claim = $db->prepare("INSERT IGNORE INTO bulk_invite_runs (run_date) VALUES (CURDATE())");
    $claim->execute();
    if ($claim->rowCount() !== 1) return;

    $remaining = BULK_INVITE_DAILY_COUNT;

    // 1) Membros que nunca tiveram usuário criado.
    // email é UNIQUE em users; família costuma compartilhar o mesmo e-mail (vários
    // membros, um só endereço), então quem já bateu com um usuário existente fica
    // de fora daqui (senão o INSERT quebra e, sem isso, travava o lote inteiro).
    $members = $db->query("
        SELECT id, church_id, name, email, phone
        FROM members
        WHERE status = 'active' AND email IS NOT NULL AND email != ''
          AND id NOT IN (SELECT member_id FROM users WHERE member_id IS NOT NULL)
          AND LOWER(TRIM(email)) NOT IN (SELECT LOWER(TRIM(email)) FROM users)
        ORDER BY id
        LIMIT " . $remaining . "
    ")->fetchAll();

    $usedEmails = [];
    foreach ($members as $m) {
        $emailKey = mb_strtolower(trim($m['email']));
        // 2 pessoas do lote de hoje com o mesmo e-mail (ex: irmãos ainda sem usuário) —
        // a 1ª leva o e-mail, a 2ª fica pro próximo dia em vez de quebrar o INSERT.
        if (isset($usedEmails[$emailKey])) continue;

        try {
            $token    = bin2hex(random_bytes(32));
            $expires  = date('Y-m-d H:i:s', time() + 86400 * 3);
            $tempHash = password_hash(bin2hex(random_bytes(8)), PASSWORD_BCRYPT);

            $inserted = $db->prepare("
                INSERT INTO users (church_id, member_id, name, email, password_hash, role, invite_token, invite_expires)
                VALUES (?,?,?,?,?,'member',?,?)
            ");
            $inserted->execute([$m['church_id'], $m['id'], $m['name'], $m['email'], $tempHash, $token, $expires]);

            bulk_invite_send_whatsapp($m['name'], $m['phone'], (int)$m['church_id'], $token, false);

            $usedEmails[$emailKey] = true;
            $remaining--;
        } catch (\Throwable $e) {
            // Um membro problemático (ex: corrida rara de e-mail) não pode travar o resto do lote.
            error_log("bulk_invite: falhou pro membro {$m['id']} ({$m['email']}): " . $e->getMessage());
        }
    }

    if ($remaining <= 0) return;

    // 2) Convites já criados que venceram sem a pessoa ativar: gera link novo no
    //    mesmo usuário (não cria registro duplicado), com o que sobrou do orçamento
    //    de hoje. Prioriza quem está esperando há mais tempo.
    $expired = $db->prepare("
        SELECT u.id AS user_id, u.church_id, u.name, m.phone
        FROM users u
        JOIN members m ON m.id = u.member_id
        WHERE u.invite_token IS NOT NULL AND u.invite_expires < NOW()
          AND m.phone IS NOT NULL AND m.phone != ''
        ORDER BY u.invite_expires ASC
        LIMIT " . $remaining . "
    ");
    $expired->execute();

    foreach ($expired->fetchAll() as $u) {
        try {
            $token   = bin2hex(random_bytes(32));
            $expires = date('Y-m-d H:i:s', time() + 86400 * 3);

            $db->prepare("UPDATE users SET invite_token=?, invite_expires=? WHERE id=?")
               ->execute([$token, $expires, $u['user_id']]);

            bulk_invite_send_whatsapp($u['name'], $u['phone'], (int)$u['church_id'], $token, true);
        } catch (\Throwable $e) {
            error_log("bulk_invite: falhou reenvio pro usuario {$u['user_id']}: " . $e->getMessage());
        }
    }
}

/** Mensagem de convite (ou reenvio, pra quem deixou o link vencer) por WhatsApp. */
function bulk_invite_send_whatsapp(string $name, string $phone, int $churchId, string $token, bool $isResend): void {
    $firstName  = explode(' ', trim($name))[0];
    $inviteLink = APP_URL . '/activate.php?token=' . $token;
    $msg = $isResend
        ? "Olá, {$firstName}! 👋\n\nSeu link de acesso ao sistema da igreja tinha vencido. Geramos um novo pra você:\n\nToque aqui pra criar sua senha:\n{$inviteLink}"
        : "Olá, {$firstName}! 👋\n\nPra você acompanhar a agenda, escalas e avisos da igreja pelo celular, criamos seu acesso ao sistema.\n\nToque aqui pra criar sua senha:\n{$inviteLink}";
    queue_whatsapp($phone, $msg, $churchId, null, 0, null, 'user_invite');
}
