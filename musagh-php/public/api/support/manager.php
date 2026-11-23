<?php
/*
 * POST /api/support/manager.php   (shop manager only)
 * body: { "action": "create", "subject": "...", "description": "...", "branch_id": 3 | "" }
 *       { "action": "reply", "ticket_id": 12, "message": "..." }
 * Scope is the manager's own shop (src/support_manager.php); CSRF required.
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/support_manager.php';

require_post_method();
$account = require_capability_api('use_support');
require_valid_csrf_token();
if ($account['role'] !== 'manager') {
    send_json(['error' => 'FORBIDDEN'], 403);
}

$data = read_json_body();
$action = (string) ($data['action'] ?? '');
if ($action === 'create') {
    $result = create_manager_ticket($account, $data);
} elseif ($action === 'reply') {
    $ticket_id = ctype_digit((string) ($data['ticket_id'] ?? '')) ? (int) $data['ticket_id'] : 0;
    $result = add_manager_reply($account, $ticket_id, (string) ($data['message'] ?? ''));
} else {
    send_json(['error' => 'VALIDATION'], 422);
}
if (isset($result['error'])) {
    $status = ['VALIDATION' => 422, 'NOT_FOUND' => 404, 'TICKET_CLOSED' => 409][$result['error']] ?? 400;
    send_json($result, $status);
}
send_json($result);
