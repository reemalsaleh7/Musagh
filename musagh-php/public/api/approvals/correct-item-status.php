<?php
/*
 * POST /api/approvals/correct-item-status.php   (shop manager only, capability 'approve')
 * body: { "item_id": 12, "reason": "...", "confirmed_present": true, "sale_line_id": 34 | null }
 * Corrects an item that is "sold" by mistake (src/approvals.php correct_item_status). Not a return: no refund, no 72 hours.
 *   No sale in force for the item: it becomes available (no return, no register movement).
 *   A sale in force: sale_line_id must be that sale line (as shown on the item page); the sale record is cancelled
 *   (the invoice stays, marked cancelled; taken off the sales; the register only changes while the sale's shift is open).
 * confirmed_present: the manager confirms the item is physically in its branch (required). The reason is optional.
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
$reason = read_text($data, 'reason', $errors, false, APPROVAL_REASON_MAX_LENGTH);   // optional
$sale_line_id = read_optional_id($data, 'sale_line_id');
if ($item_id === null) {
    $errors['item_id'] = 'required';
}
send_validation_errors_if_any($errors);

try {
    send_json(correct_item_status($manager, $item_id, $reason, ($data['confirmed_present'] ?? false) === true, $sale_line_id));
} catch (ApprovalError $error) {
    send_approval_error($error);
}
