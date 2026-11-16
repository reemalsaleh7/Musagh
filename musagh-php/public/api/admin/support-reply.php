<?php
/*
 * POST /api/admin/support-reply.php   (platform administrator only)
 * body: { "ticket_id": 7, "message": "..." }
 * Adds the administrator's reply to a ticket (not to a closed one). A reply to an "open" ticket
 * moves it to "in progress". Logged in the activity log. No email is sent.
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/validation.php';
require_once __DIR__ . '/../../../src/support.php';

require_post_method();
$admin = require_capability_api('admin');
require_valid_csrf_token();

$data = read_json_body();
$ticket_id = read_optional_id($data, 'ticket_id');
if ($ticket_id === null) {
    send_json(['error' => 'NOT_FOUND'], 404);
}

$errors = [];
$message = read_text($data, 'message', $errors, true, MAX_SUPPORT_REPLY_LENGTH);
send_validation_errors_if_any($errors);

$result = add_admin_reply($admin, $ticket_id, $message);
if (isset($result['error'])) {
    send_json(['error' => $result['error']], $result['error'] === 'NOT_FOUND' ? 404 : 409);
}
send_json(['saved' => true, 'status' => $result['status']]);
