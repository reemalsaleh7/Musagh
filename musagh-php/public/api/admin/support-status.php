<?php
/*
 * POST /api/admin/support-status.php   (platform administrator only)
 * body: { "ticket_id": 7, "status": "in_progress" | "resolved" | "closed" }
 * Changes a ticket's status when the change is allowed (see src/support.php). Logged in the activity log.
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
$status = read_choice($data, 'status', TICKET_STATUSES, $errors);
send_validation_errors_if_any($errors);

$result = change_ticket_status($admin, $ticket_id, $status);
if (isset($result['error'])) {
    send_json(['error' => $result['error']], $result['error'] === 'NOT_FOUND' ? 404 : 409);
}
send_json(['saved' => true, 'status' => $result['status']]);
