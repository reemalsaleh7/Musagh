<?php
/*
 * POST /api/admin/register-shop.php   (platform administrator only)
 * Registers a shop, its subscription and an invited manager, then emails the activation link
 * (FR02, FR03, FR04).
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/validation.php';
require_once __DIR__ . '/../../../src/shops.php';
require_once __DIR__ . '/../../../src/accounts.php';

require_post_method();
$admin = require_capability_api('admin');
require_valid_csrf_token();

$data = read_json_body();
$errors = [];

$input = [
    'name'          => read_bilingual_text($data, 'name_ar', 'name_en', $errors, true),
    'cr_number'     => read_text($data, 'cr_number', $errors, true, 30),
    'address'       => read_bilingual_text($data, 'address_ar', 'address_en', $errors, false, MAX_ADDRESS_LENGTH),
    'phone'         => read_phone($data, 'phone', $errors, true),
    'shop_email'    => read_email($data, 'shop_email', $errors, false),
    'plan'          => read_choice($data, 'plan', SUBSCRIPTION_PLANS, $errors),
    'start_date'    => read_date($data, 'start_date', $errors),
    'end_date'      => read_date($data, 'end_date', $errors),
    'manager_name'  => read_bilingual_text($data, 'manager_name_ar', 'manager_name_en', $errors, true),
    'manager_email' => read_email($data, 'manager_email', $errors, true),
    'manager_phone' => read_phone($data, 'manager_phone', $errors, false),
];

$dates_are_valid = !isset($errors['start_date']) && !isset($errors['end_date']);
if ($dates_are_valid && $input['end_date'] <= $input['start_date']) {
    $errors['end_date'] = 'end_before_start';
}
send_validation_errors_if_any($errors);

try {
    $result = register_shop($admin, $input);
} catch (PDOException $error) {
    if (is_unique_violation($error, 'shops_cr_number_key')) {
        send_json(['error' => 'CR_TAKEN', 'fields' => ['cr_number' => 'duplicate']], 409);
    }
    if (is_unique_violation($error, 'accounts_email_unique')) {
        send_json(['error' => 'EMAIL_TAKEN', 'fields' => ['manager_email' => 'duplicate']], 409);
    }
    throw $error;
}

send_json([
    'shop_id'                      => $result['shop_id'],
    'development_activation_link'  => get_development_activation_link($result['activation_token']),
]);
