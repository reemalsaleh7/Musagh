<?php
/*
 * POST /api/admin/update-shop.php   (platform administrator only)
 * body: { "shop_id": 5, "name_ar", "name_en", "cr_number", "phone", "address_ar", "address_en", "shop_email" }
 * Edits a shop's details. The CR number must not belong to another shop. Every change is logged.
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/validation.php';
require_once __DIR__ . '/../../../src/shops.php';

require_post_method();
$admin = require_capability_api('admin');
require_valid_csrf_token();

$data = read_json_body();
$shop_id = read_optional_id($data, 'shop_id');
if ($shop_id === null) {
    send_json(['error' => 'NOT_FOUND'], 404);
}

$errors = [];
$input = [
    'name'       => read_bilingual_text($data, 'name_ar', 'name_en', $errors, true),
    'cr_number'  => read_text($data, 'cr_number', $errors, true, 30),
    'address'    => read_bilingual_text($data, 'address_ar', 'address_en', $errors, false, MAX_ADDRESS_LENGTH),
    'phone'      => read_phone($data, 'phone', $errors, true),
    'shop_email' => read_email($data, 'shop_email', $errors, false),
];
send_validation_errors_if_any($errors);

try {
    $result = update_shop_details($admin, $shop_id, $input);
} catch (PDOException $error) {
    // Two administrators saved the same CR number at the same moment: the database's unique rule stops it
    if (is_unique_violation($error, 'shops_cr_number_key')) {
        $result = ['error' => 'CR_TAKEN'];
    } else {
        throw $error;
    }
}

if (($result['error'] ?? '') === 'CR_TAKEN') {
    send_json(['error' => 'CR_TAKEN', 'fields' => ['cr_number' => 'duplicate']], 409);
}
if (isset($result['error'])) {
    send_json(['error' => $result['error']], $result['error'] === 'NOT_FOUND' ? 404 : 409);
}
send_json(['saved' => true, 'changed_count' => count($result['changed'])]);
