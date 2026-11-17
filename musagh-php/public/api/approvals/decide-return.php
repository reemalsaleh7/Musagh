<?php
/*
 * POST /api/approvals/decide-return.php   (shop manager only, capability 'approve')
 * body: { "request_id": 12, "decision": "approve" | "reject", "reason": "..." }
 * A reason is required for both decisions. Only a pending request of the manager's own shop can be
 * decided, and only once. The refund itself is completed later by the branch (not here).
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/validation.php';
require_once __DIR__ . '/../../../src/approvals.php';

require_post_method();
$manager = require_capability_api('approve');
require_valid_csrf_token();

$data = read_json_body();
$errors = [];
$request_id = read_optional_id($data, 'request_id');
$decision = read_choice($data, 'decision', ['approve', 'reject'], $errors);
$reason = read_text($data, 'reason', $errors, false, APPROVAL_REASON_MAX_LENGTH);
if ($request_id === null) {
    $errors['request_id'] = 'required';
}
send_validation_errors_if_any($errors);

try {
    send_json(decide_return_request($manager, $request_id, $decision === 'approve', $reason));
} catch (ApprovalError $error) {
    send_approval_error($error);
}
