<?php
/*
 * POST /api/settings/save-pricing.php   (shop manager only)
 * Saves the shop's default making charges, default fees, VAT and gold rate age limit (FR07).
 *
 * making_value is typed in the unit of the chosen basis:
 *   per_gram -> BHD per gram, per_item -> BHD per item, percent_gold -> % of the gold value
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/validation.php';
require_once __DIR__ . '/../../../src/pricing.php';
require_once __DIR__ . '/../../../src/shop_settings.php';

require_post_method();
$manager = require_capability_api('settings');
require_valid_csrf_token();

$data = read_json_body();
$errors = [];

$making_basis = read_choice($data, 'making_basis', MAKING_BASES, $errors);
$making_value = $making_basis === 'percent_gold'
    ? read_percent_as_basis_points($data, 'making_value', $errors)
    : read_bhd_as_fils($data, 'making_value', $errors);

$input = [
    'making_basis'       => $making_basis,
    'making_value'       => $making_value,
    'fees_default_fils'  => read_bhd_as_fils($data, 'fees_default', $errors),
    'tax_enabled'        => read_boolean($data, 'tax_enabled'),
    'tax_rate_bp'        => read_percent_as_basis_points($data, 'tax_rate_percent', $errors),
    'tax_base'           => read_choice($data, 'tax_base', TAX_BASES, $errors),
    'rate_max_age_hours' => read_whole_number($data, 'rate_max_age_hours', 1, 168, $errors),
];
send_validation_errors_if_any($errors);

save_pricing_settings($manager, $input);
send_json(['saved' => true]);
