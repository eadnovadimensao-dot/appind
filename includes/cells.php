<?php
// Lógica de célula que não é só CRUD de tela (hoje vivia solta dentro de
// pages/cells/*). Primeira função: avisar supervisores quando um relatório
// é enviado, pra dar visibilidade real pra supervisão sem precisar entrar
// no sistema toda hora.

/**
 * Avisa por WhatsApp quem supervisiona a célula que um relatório acabou de
 * ser enviado (reunião aconteceu ou não), com link pra ver o relatório
 * completo. Não avisa o próprio supervisor se foi ele quem mandou o
 * relatório. Mesmo padrão de includes/cell_reminders.php (WhatsApp direto,
 * sem passar pelo sistema de templates editáveis de Configurações).
 */
function notify_cell_supervisors_of_report(
    PDO $db,
    array $cell,
    int $reportId,
    string $reportDate,
    bool $happened,
    array $data,
    string $authorName,
    ?int $submittedByMemberId
): void {
    $supervisors = $db->prepare("
        SELECT m.id, m.name, m.phone
        FROM cell_supervisors cs
        JOIN members m ON m.id = cs.member_id
        WHERE cs.cell_id = ? AND m.phone IS NOT NULL AND m.phone != ''
    ");
    $supervisors->execute([(int)$cell['id']]);
    $supervisors = $supervisors->fetchAll();
    if (!$supervisors) return;

    $authorFirst = explode(' ', trim($authorName))[0];
    $dateLabel   = date_pt($reportDate);
    $link        = APP_URL . '/pages/cells/report_view.php?id=' . $reportId;

    if ($happened) {
        $visitorsNote = ((int)($data['visitors'] ?? 0) > 0) ? " (+{$data['visitors']} visitante(s))" : '';
        $subjectLine  = !empty($data['subject']) ? "\n📖 Tema: {$data['subject']}" : '';
        $body = "📋 {$authorFirst} enviou o relatório da Célula *{$cell['name']}* de {$dateLabel}.\n\n"
              . "👥 Presentes: " . (int)($data['total_present'] ?? 0) . $visitorsNote
              . $subjectLine;
    } else {
        $body = "📋 {$authorFirst} registrou que a Célula *{$cell['name']}* não se reuniu em {$dateLabel}.\n\n"
              . "💬 Motivo: \"" . ($data['no_meeting_reason'] ?? '') . "\"";
    }

    foreach ($supervisors as $sup) {
        if ($submittedByMemberId !== null && (int)$sup['id'] === $submittedByMemberId) continue;

        $first = explode(' ', trim($sup['name']))[0];
        $msg = "Oi, {$first}! 👋\n\n"
             . $body
             . "\n\nVer relatório completo:\n👉 {$link}";

        queue_whatsapp($sup['phone'], $msg, (int)$cell['church_id'], null, 0, (int)$cell['id'], 'cell_report_submitted');
    }
}
