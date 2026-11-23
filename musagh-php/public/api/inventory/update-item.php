<?php
/*
 * POST /api/inventory/update-item.php
 * body: { "item_id": 12, "values": {type, karat, weight_g, cost_bhd, ...}, "confirm_cost_warnings": true|false }
 *
 * Edits one saved item. Rules (checked here on the server, not only in the browser):
 *  - the account needs the inventory permission and must be allowed to see the item's branch;
 *  - only "available" items can be edited (not sold, in transit or under inspection),
 *    so invoices and past sales are never changed;
 *  - the item code, branch and status cannot be changed;
 *  - accounts that may not see cost prices cannot change the purchase cost;
 *  - every change is written to the activity log.
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/inventory.php';
require_once __DIR__ . '/../../../src/validation.php';

require_post_method();
$account = require_capability_api('register_inventory');
require_valid_csrf_token();

$body = read_json_body();
$item_id = inventory_read_id($body['item_id'] ?? null);
$item = $item_id === null ? null : find_item_for_account($account, $item_id);
if ($item === null) {
    send_json(['error' => 'NOT_FOUND'], 404);
}
if (!item_can_be_edited($item)) {
    send_json(['error' => 'ITEM_NOT_EDITABLE'], 409);
}

$values = is_array($body['values'] ?? null) ? $body['values'] : [];
if (!account_can($account, 'view_cost')) {
    $values['cost_bhd'] = format_fils_as_bhd((int) $item['cost_fils']);   // Keep the cost as it is
}

$context = get_item_check_context((int) $account['shop_id']);
$checked = check_item_row($values, $context);
if (isset($checked['errors'])) {
    send_json(['error' => 'VALIDATION', 'fields' => $checked['errors']], 422);
}

// The cost warning only matters when the cost itself was changed
$warning = check_cost_warning($checked['item'], $context['rate_24k_fils']);
$cost_changed = $checked['item']['cost_fils'] !== (int) $item['cost_fils'];
if ($warning !== null && $cost_changed && ($body['confirm_cost_warnings'] ?? false) !== true) {
    send_json(['error' => 'COST_NEEDS_CONFIRMATION', 'warning' => $warning], 409);
}

$result = update_item($account, (int) $item['id'], $checked['item'], list_item_types((int) $account['shop_id']));
if (isset($result['error'])) {
    send_json(['error' => $result['error']], $result['error'] === 'NOT_FOUND' ? 404 : 409);
}
send_json(['saved' => true, 'changed_count' => count($result['changed'])]);
