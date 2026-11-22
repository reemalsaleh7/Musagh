<?php
/*
 * POST /api/branches/save-branch.php   (shop manager only)
 * Creates a branch, or updates one when "branch_id" is sent (FR05, FR08).
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/validation.php';
require_once __DIR__ . '/../../../src/branches.php';

require_post_method();
$manager = require_capability_api('manage_branches');
require_valid_csrf_token();

$data = read_json_body();
$branch_id = read_optional_id($data, 'branch_id');

// Editing: the branch must belong to this manager's shop.
if ($branch_id !== null && find_branch_in_shop($branch_id, (int) $manager['shop_id']) === null) {
    send_json(['error' => 'NOT_FOUND'], 404);
}

$errors = [];
$input = [
    'name'              => read_bilingual_text($data, 'name_ar', 'name_en', $errors, true),
    'address'           => read_bilingual_text($data, 'address_ar', 'address_en', $errors, false, MAX_ADDRESS_LENGTH),
    'phone'             => read_phone($data, 'phone', $errors, false),
    'discount_limit_bp' => read_percent_as_basis_points($data, 'discount_limit_percent', $errors),
    'is_active'         => read_boolean($data, 'is_active'),
];
send_validation_errors_if_any($errors);

try {
    $saved_id = save_branch($manager, $branch_id, $input);
} catch (BillingError $error) {
    send_json(['error' => $error->getMessage(), 'limit' => $error->fields['limit'] ?? null, 'usage' => $error->fields['usage'] ?? null], $error->http_status);
}
if ($saved_id === 0) {
    send_json(['error' => 'NOT_FOUND'], 404);
}

send_json(['branch_id' => $saved_id]);
