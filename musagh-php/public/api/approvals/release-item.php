<?php
/*
 * POST /api/approvals/release-item.php   (shop manager only, capability 'approve')
 * body: { "item_id": 12, "note": "..." }
 * Releases an inspected item back to available stock. A note (the inspection result) is required.
 * Only for an item waiting for inspection, in an active branch, and not in an open transfer.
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
$note = read_text($data, 'note', $errors, false, APPROVAL_REASON_MAX_LENGTH);
if ($item_id === null) {
    $errors['item_id'] = 'required';
}
send_validation_errors_if_any($errors);

try {
    send_json(release_inspected_item($manager, $item_id, $note));
} catch (ApprovalError $error) {
    send_approval_error($error);
}
