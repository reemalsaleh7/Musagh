<?php
/*
 * POST /api/inventory/add-item-type.php   body: { "name_ar": "خلخال", "name_en": "Anklet" }
 * Adds an item type for the signed-in account's shop. It is shared by all branches of the shop.
 * Only accounts that may register inventory can add types. A name that matches a type the shop already has
 * (built-in or its own, in either language, or a plural / singular form of one) is refused, and "conflicts" names
 * that existing type. Related words such as "Bangle" are not existing types and can be added.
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
if (!empty($result['errors'])) {
    // conflicts: for a duplicate name, the existing type it matches (shown next to the field)
    send_json(['error' => 'VALIDATION', 'fields' => $result['errors'], 'conflicts' => $result['conflicts'] ?? (object) []], 422);
}

send_json(['type' => $result['type']]);
