<?php
/*
 * Platform administrator: one support ticket (FR28).
 * Opens the support inbox (admin-support.php) with this ticket selected, so links such as admin-ticket.php?id=14
 * keep working. ?saved=reply or ?saved=status shows the success note. An unknown ticket answers 404.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/support.php';

$account = require_capability_page('admin');
$ticket_id = ctype_digit((string) ($_GET['id'] ?? '')) ? (int) $_GET['id'] : 0;
$support_selected_ticket = $ticket_id > 0 ? find_ticket_for_admin($ticket_id) : null;

if ($support_selected_ticket === null) {
    http_response_code(404);
    render_app_start($account, '/admin-support.php', 'Support');
    echo '<div class="panel">';
    render_empty_state('life-buoy', 'الطلب غير موجود', 'Ticket not found', 'ربما أُدخل رقم خاطئ في الرابط.', 'The link may contain a wrong number.');
    echo '</div>';
    render_app_end();
    exit;
}

require __DIR__ . '/admin-support.php';
