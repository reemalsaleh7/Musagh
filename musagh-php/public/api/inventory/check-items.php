<?php
/*
 * POST /api/inventory/check-items.php   body: { "rows": [ {type, karat, weight_g, cost_bhd, ...}, ... ] }
 * Checks item rows WITHOUT saving them, so the employee can fix highlighted errors first (FR11).
 * Also returns cost warnings (unusual purchase cost compared with today's gold value).
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/inventory.php';

require_post_method();
$account = require_capability_api('register_inventory');
require_valid_csrf_token();

$rows = read_json_body()['rows'] ?? null;
if (!is_array($rows) || !array_is_list($rows) || $rows === []) {
    send_json(['error' => 'EMPTY_BATCH'], 422);
}
if (count($rows) > MAX_ITEMS_PER_BATCH) {
    send_json(['error' => 'TOO_MANY_ROWS'], 422);
}

$result = check_item_rows($rows, get_item_check_context((int) $account['shop_id']));
send_json([
    'valid_count'  => count($result['items']),
    'row_errors'   => (object) $result['row_errors'],
    'row_warnings' => (object) $result['row_warnings'],
]);
