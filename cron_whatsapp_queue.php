<?php
// Processa a fila de WhatsApp aos poucos, com pausa humanizada entre envios,
// pra reduzir o risco de bloqueio do número no WhatsApp.
// Configurar como Cron Job no cPanel rodando a cada 1 minuto, chamando esta URL:
//   https://app.igrejanovadimensao.com.br/cron_whatsapp_queue.php?key=153aba36067d74d99991e4f1b3c1414165dfbf6b
//
// Comando sugerido no cPanel (Cron Jobs → Add New Cron Job → a cada minuto):
//   curl -s "https://app.igrejanovadimensao.com.br/cron_whatsapp_queue.php?key=153aba36067d74d99991e4f1b3c1414165dfbf6b" >/dev/null 2>&1

require_once __DIR__ . '/config/database.php';

// Evitar cache de página (LiteSpeed) nesse endpoint — ele precisa rodar de verdade a cada chamada
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

$SECRET = '153aba36067d74d99991e4f1b3c1414165dfbf6b';
if (($_GET['key'] ?? '') !== $SECRET) { http_response_code(403); exit('forbidden'); }

set_time_limit(90);

$db = db();

// Só uma execução por vez (o lock some sozinho quando a execução termina): se duas
// chamadas coincidirem (várias linhas de cron, execução manual), a segunda sai
// em vez de mandar a mesma mensagem duas vezes.
if (!$db->query("SELECT GET_LOCK('wa_queue_cron', 0)")->fetchColumn()) {
    header('Content-Type: text/plain; charset=utf-8');
    exit("busy\n");
}

// Rotinas do culto. Se qualquer uma falhar, não pode impedir o envio da fila logo abaixo.
// 1) Garante os próximos domingos criados a partir do modelo (idempotente)
try {
    require_once __DIR__ . '/includes/service_generate.php';
    generate_upcoming_services($db);
} catch (\Throwable $e) {
    error_log('cron gerar cultos: ' . $e->getMessage());
}
// 2) Devocional agendado pra hoje: a partir das 6h enfileira pros membros
try {
    require_once __DIR__ . '/includes/devotional.php';
    queue_due_devotionals($db);
} catch (Throwable $e) {
    error_log('cron devocional: ' . $e->getMessage());
}
// 2b) Aniversariantes do dia recebem mensagem de parabéns
try {
    require_once __DIR__ . '/includes/birthdays.php';
    queue_birthday_greetings($db);
} catch (\Throwable $e) {
    error_log('cron aniversario: ' . $e->getMessage());
}
// 2c) Aniversário de casamento do dia recebe mensagem de parabéns
try {
    require_once __DIR__ . '/includes/anniversaries.php';
    queue_wedding_anniversary_greetings($db);
} catch (\Throwable $e) {
    error_log('cron aniversario de casamento: ' . $e->getMessage());
}
// 3) Convida pro check-in quem ainda não foi convidado nos cultos de hoje
try {
    require_once __DIR__ . '/includes/service_checkin.php';
    queue_service_checkins_for_today($db);
} catch (\Throwable $e) {
    error_log('cron checkin: ' . $e->getMessage());
}
// 4) Lembra o líder do ministério se o repertório ainda estiver vazio perto da data
try {
    require_once __DIR__ . '/includes/ministry_activity.php';
    queue_repertoire_reminders_due($db);
} catch (\Throwable $e) {
    error_log('cron repertório: ' . $e->getMessage());
}
// 4a) Lembra o Ministro de Louvor escalado pro próximo domingo de montar o repertório
try {
    require_once __DIR__ . '/includes/ministry_activity.php';
    queue_repertoire_builder_reminders_due($db);
} catch (\Throwable $e) {
    error_log('cron lembrete ministro repertório: ' . $e->getMessage());
}
// 4b) Cobra quem não respondeu a escala e avisa o líder depois que o prazo vence
try {
    require_once __DIR__ . '/includes/ministry_activity.php';
    queue_scale_pending_followups($db);
} catch (\Throwable $e) {
    error_log('cron cobrança escala: ' . $e->getMessage());
}
// 4c) Cuidado pastoral: avisa líder de célula de quem sumiu por várias semanas
try {
    require_once __DIR__ . '/includes/member_care.php';
    queue_absence_alerts($db);
} catch (\Throwable $e) {
    error_log('cron cuidado pastoral: ' . $e->getMessage());
}
// 4c-2) Relatório mensal pra liderança, dia 1 de cada mês
try {
    require_once __DIR__ . '/includes/monthly_report.php';
    queue_monthly_reports($db);
} catch (\Throwable $e) {
    error_log('cron relatorio mensal: ' . $e->getMessage());
}
// 4d) Acompanhamento de visitante (sequência de 3 mensagens nas semanas seguintes)
try {
    require_once __DIR__ . '/includes/visitor_followup.php';
    queue_visitor_followups($db);
} catch (\Throwable $e) {
    error_log('cron acompanhamento visitante: ' . $e->getMessage());
}
// 4e) Lembra os membros no dia da célula que hoje tem reunião
try {
    require_once __DIR__ . '/includes/cell_reminders.php';
    queue_cell_meeting_reminders_for_today($db);
} catch (\Throwable $e) {
    error_log('cron lembrete célula: ' . $e->getMessage());
}
// 4f) Cobra o líder pelo relatório da célula, 2h depois do início
try {
    require_once __DIR__ . '/includes/cell_reminders.php';
    queue_cell_report_reminders_for_today($db);
} catch (\Throwable $e) {
    error_log('cron relatório de célula: ' . $e->getMessage());
}
// 4g) Apaga do servidor os stories do ND News que já venceram
try {
    require_once __DIR__ . '/includes/nd_news.php';
    nd_news_expire_due($db);
} catch (\Throwable $e) {
    error_log('cron expirar ND News: ' . $e->getMessage());
}
// 4h) Convite em massa: cria usuário + manda WhatsApp pros próximos membros
// elegíveis (30/dia) e reenvia pra quem deixou o convite vencer sem ativar
try {
    require_once __DIR__ . '/includes/bulk_invite.php';
    queue_bulk_member_invites($db);
} catch (\Throwable $e) {
    error_log('cron convite em massa: ' . $e->getMessage());
}
// 5) Backup diário do banco (a partir das 3h, uma vez por dia)
try {
    require_once __DIR__ . '/includes/backup.php';
    backup_daily_if_due($db);
} catch (\Throwable $e) {
    error_log('cron backup: ' . $e->getMessage());
}
// 6) Sinal de vida do cron + alerta por e-mail se algo estiver falhando
try {
    require_once __DIR__ . '/includes/health.php';
    health_heartbeat($db);
    health_alert_run($db);
} catch (\Throwable $e) {
    error_log('cron saúde: ' . $e->getMessage());
}

// Proteção do número (o WhatsApp bloqueou por 24h depois de 135 envios num dia):
// 1) convite de check-in que não saiu em 3h perdeu o sentido: vence, não vai depois
$db->exec("UPDATE whatsapp_queue SET status = 'expired'
           WHERE status = 'pending' AND kind = 'checkin'
             AND COALESCE(not_before, created_at) < DATE_SUB(NOW(), INTERVAL 3 HOUR)");

header('Content-Type: text/plain; charset=utf-8');

// 2) número desconectado: segura a fila inteira, sem gastar tentativas
if (!zapi_is_connected(SEDE_ID)) {
    exit("Paused: WhatsApp desconectado (fila mantida)\n");
}

// 3) teto diário de segurança (só contra erro de laço/duplicação, não pra frear o uso normal)
$sentToday = (int)$db->query("SELECT COUNT(*) FROM whatsapp_queue WHERE status = 'sent' AND sent_at >= CURDATE()")->fetchColumn();
$room = WA_DAILY_CAP - $sentToday;
if ($room <= 0) {
    exit("Paused: teto diário de " . WA_DAILY_CAP . " mensagens atingido\n");
}

// Até 2 mensagens por execução — o cron rodando a cada minuto já dá uma
// cadência humana; a pausa abaixo evita rajada mesmo dentro dessa leva.
// Prioridade: avisos de culto primeiro, devocional (volume alto, não urgente) por último.
$limit = min(2, $room);
$batch = $db->query("
    SELECT * FROM whatsapp_queue
    WHERE status = 'pending' AND attempts < 3
      AND (not_before IS NULL OR not_before <= NOW())
    ORDER BY CASE kind WHEN 'checkin' THEN 1 WHEN 'program' THEN 2 WHEN 'meditation' THEN 3 WHEN 'devotional' THEN 5 ELSE 4 END,
             created_at ASC
    LIMIT $limit
")->fetchAll();

$sent = 0;
$failed = 0;

foreach ($batch as $i => $item) {
    $buttons = $item['buttons'] ? json_decode($item['buttons'], true) : null;
    if (!$buttons) {
        $ok = send_whatsapp($item['phone'], $item['message'], $item['church_id']);
    } elseif (($buttons[0]['type'] ?? 'url') === 'reply') {
        $ok = send_whatsapp_reply_buttons($item['phone'], $item['message'], $buttons, $item['church_id']);
    } else {
        $ok = send_whatsapp_buttons($item['phone'], $item['message'], $buttons, $item['church_id']);
    }

    if ($ok) {
        $db->prepare("UPDATE whatsapp_queue SET status='sent', sent_at=NOW() WHERE id=?")->execute([$item['id']]);
        $sent++;
    } else {
        // Falhou porque o número caiu no meio da leva? Para tudo, sem queimar tentativas
        if (!zapi_is_connected(SEDE_ID)) break;
        $attempts = $item['attempts'] + 1;
        $status   = $attempts >= 3 ? 'failed' : 'pending';
        $db->prepare("UPDATE whatsapp_queue SET attempts=?, status=? WHERE id=?")->execute([$attempts, $status, $item['id']]);
        if ($status === 'failed') $failed++;
    }

    // Pausa humanizada entre envios (não pausa depois do último item da leva)
    if ($i < count($batch) - 1) {
        sleep(rand(4, 9));
    }
}

// Limpeza: some com registros antigos já processados (mantém a tabela enxuta).
// Usa COALESCE(sent_at, created_at), não só created_at — uma mensagem pode ter
// sido CRIADA semanas antes (agendada pra data futura via not_before) e só
// enviada agora; se olhasse só created_at, ela já nasceria "velha" e sumiria
// da fila quase na hora de ser enviada, sem dar pra auditar depois.
$db->exec("DELETE FROM whatsapp_queue WHERE status IN ('sent','failed','expired') AND COALESCE(sent_at, created_at) < DATE_SUB(NOW(), INTERVAL 7 DAY)");

echo "Processed: " . count($batch) . " | sent: $sent | failed: $failed\n";
