<?php
/*
 * POST /api/approvals/return-to-stock.php   (shop manager only, capability 'approve')
 * body: { "item_id": 12, "reason": "..." }
 * A CUSTOMER RETURN of a sold item through the existing return path (src/approvals.php manager_start_return): an
 * approved return request for the item's last sale. The sale's branch completes it (refund through its open cash
 * register and the item's condition); only then is the item available again (or sent to inspection). Within 72 hours.
 * An item marked sold by mistake is corrected with /api/approvals/correct-item-status.php instead (no refund, no 72 hours).
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/validation.php';
require_once __DIR__ . '/../../../src/approvals.php';

require_post_method();
$manager = require_capability_api('approve');
require_valid_csrf_token();

$data = read_json_body();
$errors = [];
$item_id = read_optional_id($data, 'item_id');
$reason = read_text($data, 'reason', $errors, true, APPROVAL_REASON_MAX_LENGTH);
if ($item_id === null) {
    $errors['item_id'] = 'required';
}
send_validation_errors_if_any($errors);

try {
    send_json(manager_start_return($manager, $item_id, $reason));
} catch (ApprovalError $error) {
    send_approval_error($error);
}
