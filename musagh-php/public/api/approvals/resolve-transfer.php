<?php
/*
 * POST /api/approvals/resolve-transfer.php   (shop manager only, capability 'approve')
 * body: { "transfer_id": 12, "outcome": "returned_to_source" | "received", "note": "..." }
 * Resolves a transfer whose receiving branch reported an issue. A note is required.
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/validation.php';
require_once __DIR__ . '/../../../src/approvals.php';

require_post_method();
$manager = require_capability_api('approve');
require_valid_csrf_token();

$data = read_json_body();
$errors = [];
$transfer_id = read_optional_id($data, 'transfer_id');
$outcome = read_choice($data, 'outcome', ['returned_to_source', 'received'], $errors);
$note = read_text($data, 'note', $errors, false, APPROVAL_REASON_MAX_LENGTH);
if ($transfer_id === null) {
    $errors['transfer_id'] = 'required';
}
send_validation_errors_if_any($errors);

try {
    send_json(resolve_transfer_issue($manager, $transfer_id, $outcome, $note));
} catch (ApprovalError $error) {
    send_approval_error($error);
}
