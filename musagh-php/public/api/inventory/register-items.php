<?php
/*
 * POST /api/inventory/register-items.php   body: { "rows": [ ... ], "confirm_cost_warnings": true|false }
 * Saves a batch of items in the signed-in account's branch (FR09-FR11).
 * The rows are checked again here; if ANY row has an error, nothing is saved.
 * If a purchase cost looks unusual, nothing is saved until the employee confirms it.
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/inventory.php';

require_post_method();
$account = require_capability_api('register_inventory');
require_valid_csrf_token();

$body = read_json_body();
$rows = $body['rows'] ?? null;
if (!is_array($rows) || $rows === []) {
    send_json(['error' => 'EMPTY_BATCH'], 422);
}
if (count($rows) > MAX_ITEMS_PER_BATCH) {
    send_json(['error' => 'TOO_MANY_ROWS'], 422);
}

$branch = get_registration_branch($account);
if ($branch === null) {
    send_json(['error' => 'NO_ACTIVE_BRANCH'], 409);
}

$result = check_item_rows($rows, get_item_check_context((int) $account['shop_id']));
if ($result['row_errors'] !== []) {
    send_json(['error' => 'ROWS_HAVE_ERRORS', 'row_errors' => (object) $result['row_errors']], 422);
}
if ($result['row_warnings'] !== [] && ($body['confirm_cost_warnings'] ?? false) !== true) {
    send_json(['error' => 'COST_NEEDS_CONFIRMATION', 'row_warnings' => (object) $result['row_warnings']], 409);
}

$saved = register_items($account, (int) $branch['id'], $result['items']);
send_json(['items' => $saved, 'branch_id' => (int) $branch['id']]);
