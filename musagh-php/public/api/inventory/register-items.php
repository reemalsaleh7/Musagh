<?php
/*
 * POST /api/inventory/register-items.php
 * body: { "rows": [ ... ], "idempotency_key": "...", "confirm_cost_warnings": true|false }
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
if (!is_array($rows) || !array_is_list($rows) || $rows === []) {
    send_json(['error' => 'EMPTY_BATCH'], 422);
}
if (count($rows) > MAX_ITEMS_PER_BATCH) {
    send_json(['error' => 'TOO_MANY_ROWS'], 422);
}

$branch = get_registration_branch($account);
if ($branch === null) {
    send_json(['error' => 'NO_ACTIVE_BRANCH'], 409);
}

$result = register_items($account, (int) $branch['id'], $rows,
    get_string_field($body, 'idempotency_key'), ($body['confirm_cost_warnings'] ?? false) === true);
send_json($result['body'], $result['status']);
