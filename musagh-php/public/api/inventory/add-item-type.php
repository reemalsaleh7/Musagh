<?php
/*
 * POST /api/inventory/add-item-type.php   body: { "name_ar": "خلخال", "name_en": "Anklet" }
 * Adds an item type for the signed-in account's shop. It is shared by all branches of the shop.
 * Only accounts that may register inventory can add types. Duplicate names are refused.
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/item_types.php';
require_once __DIR__ . '/../../../src/validation.php';

require_post_method();
$account = require_capability_api('register_inventory');
require_valid_csrf_token();

$data = read_json_body();
$result = create_item_type($account, get_string_field($data, 'name_ar'), get_string_field($data, 'name_en'));
if (isset($result['error'])) send_json(['error' => $result['error']], 403);
send_validation_errors_if_any($result['errors'] ?? []);

send_json(['type' => $result['type']]);
