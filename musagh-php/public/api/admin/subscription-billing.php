<?php
/*
 * POST /api/admin/subscription-billing.php   (platform administrator only, CSRF token)
 * body: { "operation": "...", ... }
 *
 *   plan_save          plan_id (empty = new), code (new plans), name_ar, name_en, features [{ar, en}],
 *                      max_branches, max_users, monthly_price, annual_price (BHD text, "" = not configured), note,
 *                      modules: null (not configured) | {reports, insights, transfers, customer_display: bool} ENFORCED
 *                      -> a NEW plan version (existing agreements keep theirs)
 *   plan_status        plan_id, archive (true | false)
 *   settings_save      company details, tax_mode (none | vat), tax_rate_percent, payment_terms_days, grace_days,
 *                      access_enforcement (not_configured | warn_only | restrict), reminder_days "30,7,1"
 *   period_preview     shop_id, plan_version_id, billing_cycle, cycles, start_date ("" = default), discount, discount_reason,
 *                      complimentary (true = FREE period, no invoice) + complimentary_reason + complimentary_confirm (true)
 *   period_create      the same + request_key: creates the period and its invoice (once per key)
 *   payment_record     invoice_id, amount, entry_date, method, reference, note, request_key
 *   payment_reverse    payment_id, kind (reversal | refund), amount, reason, reference, request_key
 *   invoice_void       invoice_id, reason
 *   subscription_cancel shop_id, effective_date (last covered day), reason
 *   period_edit        shop_id, subscription_id, plan_version_id, start_date, end_date, reason,
 *                      expected {plan_version_id, start_date, end_date} (the values the form was made from), confirm_capacity
 *                      -> corrects the plan and dates of one period (src/subscription_edit.php); invoices and payments unchanged
 *
 * Every change is checked again on the server (amounts, dates, overlaps, limits, balances), runs in a transaction
 * with the shop locked, and is written to the subscription history and the activity log.
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/validation.php';
require_once __DIR__ . '/../../../src/subscription_billing.php';
require_once __DIR__ . '/../../../src/billing_input.php';
require_once __DIR__ . '/../../../src/subscription_edit.php';

require_post_method();
$admin = require_capability_api('admin');
require_billing_schema(true);
require_valid_csrf_token();
$data = read_json_body();
$operation = get_string_field($data, 'operation');

try {
    $errors = [];
    switch ($operation) {
        case 'plan_save':
            $plan_id = read_optional_id($data, 'plan_id');
            $features = [];
            foreach (is_array($data['features'] ?? null) ? $data['features'] : [] as $feature) {
                $ar = trim((string) ($feature['ar'] ?? ''));
                $en = trim((string) ($feature['en'] ?? ''));
                if ($ar !== '' || $en !== '') {
                    if ($ar === '' || $en === '' || mb_strlen($ar) > 200 || mb_strlen($en) > 200) {
                        $errors['features'] = 'both_languages';
                    }
                    $features[] = ['ar' => $ar, 'en' => $en];
                }
            }
            $input = [
                'code' => strtolower(get_string_field($data, 'code')),
                'name_ar' => read_text($data, 'name_ar', $errors, true), 'name_en' => read_text($data, 'name_en', $errors, true),
                'features' => array_slice($features, 0, 30),
                'modules' => read_plan_modules($data, $errors),
                'max_branches' => read_optional_whole($data, 'max_branches', 1, 1000, $errors),
                'max_users' => read_optional_whole($data, 'max_users', 1, 10000, $errors),
                'monthly_price_fils' => read_optional_bhd($data, 'monthly_price', $errors),
                'annual_price_fils' => read_optional_bhd($data, 'annual_price', $errors),
                'note' => read_text($data, 'note', $errors, false, MAX_ADDRESS_LENGTH),
            ];
            if ($plan_id === null && !preg_match('/^[a-z][a-z0-9_]{1,39}$/', $input['code'])) {
                $errors['code'] = 'invalid_code';
            }
            send_validation_errors_if_any($errors);
            send_json(save_plan($admin, $plan_id, $input));

        case 'plan_status':
            $plan_id = read_optional_id($data, 'plan_id');
            if ($plan_id === null) {
                send_json(['error' => 'NOT_FOUND'], 404);
            }
            send_json(set_plan_status($admin, $plan_id, ($data['archive'] ?? null) === true));

        case 'settings_save':
            $tax_mode = read_choice($data, 'tax_mode', ['none', 'vat'], $errors);
            $rate = $tax_mode === 'vat' ? read_percent_as_basis_points($data, 'tax_rate_percent', $errors) : null;
            $days = array_values(array_unique(array_filter(array_map('intval', preg_split('/[\s,]+/', (string) ($data['reminder_days'] ?? ''))),
                fn ($d) => $d >= 1 && $d <= 120)));
            rsort($days);
            $input = [
                // Company names may stay empty ("not configured": invoices are refused) so the policy can be saved on its own
                'company_name_ar' => read_text($data, 'company_name_ar', $errors, false), 'company_name_en' => read_text($data, 'company_name_en', $errors, false),
                'company_cr_number' => read_text($data, 'company_cr_number', $errors, false), 'company_vat_number' => read_text($data, 'company_vat_number', $errors, false),
                'company_address_ar' => read_text($data, 'company_address_ar', $errors, false, MAX_ADDRESS_LENGTH),
                'company_address_en' => read_text($data, 'company_address_en', $errors, false, MAX_ADDRESS_LENGTH),
                'company_phone' => read_phone($data, 'company_phone', $errors, false), 'company_email' => read_email($data, 'company_email', $errors, false),
                'tax_mode' => $tax_mode, 'tax_rate_bp' => $rate,
                'payment_terms_days' => read_whole_number($data, 'payment_terms_days', 0, 120, $errors),
                'grace_days' => read_whole_number($data, 'grace_days', 0, 60, $errors),
                'access_enforcement' => read_choice($data, 'access_enforcement', ACCESS_ENFORCEMENT, $errors),
                'reminder_days' => array_slice($days, 0, 6),
            ];
            if ($tax_mode === 'vat' && $rate === 0 && !isset($errors['tax_rate_percent'])) {
                $errors['tax_rate_percent'] = 'required';   // "VAT" with 0 % is almost surely a mistake: choose "no tax" instead
            }
            if ($input['company_vat_number'] === '' && $tax_mode === 'vat') {
                $errors['company_vat_number'] = 'required';
            }
            send_validation_errors_if_any($errors);
            send_json(['settings' => save_billing_settings($admin, $input)]);

        case 'period_preview':
        case 'period_create':
            $shop_id = read_optional_id($data, 'shop_id');
            if ($shop_id === null) {
                send_json(['error' => 'NOT_FOUND'], 404);
            }
            $input = read_period_input($data, $errors);
            send_validation_errors_if_any($errors);
            if ($operation === 'period_preview') {
                $database = get_database_connection();
                $statement = $database->prepare('SELECT * FROM shops WHERE id = :id');
                $statement->execute(['id' => $shop_id]);
                $shop = $statement->fetch();
                if ($shop === false) {
                    send_json(['error' => 'NOT_FOUND'], 404);
                }
                send_json(['quote' => build_period_quote($database, $shop, $input, get_today())]);
            }
            send_json(create_subscription_period($admin, $shop_id, $input, read_request_key($data)));

        case 'payment_record':
            $invoice_id = read_optional_id($data, 'invoice_id');
            if ($invoice_id === null) {
                send_json(['error' => 'NOT_FOUND'], 404);
            }
            $input = [
                'amount_fils' => read_bhd_as_fils($data, 'amount', $errors),
                'entry_date' => read_date($data, 'entry_date', $errors),
                'method' => read_choice($data, 'method', PAYMENT_METHODS, $errors),
                'reference' => read_text($data, 'reference', $errors, false),
                'note' => read_text($data, 'note', $errors, false, MAX_ADDRESS_LENGTH),
            ];
            if (in_array($input['method'], ['bank_transfer', 'card_terminal', 'cheque'], true) && $input['reference'] === '') {
                $errors['reference'] = 'required';
            }
            send_validation_errors_if_any($errors);
            send_json(record_subscription_payment($admin, $invoice_id, $input, read_request_key($data)));

        case 'payment_reverse':
            $payment_id = read_optional_id($data, 'payment_id');
            if ($payment_id === null) {
                send_json(['error' => 'NOT_FOUND'], 404);
            }
            $kind = read_choice($data, 'kind', ['reversal', 'refund'], $errors);
            $input = ['amount_fils' => read_bhd_as_fils($data, 'amount', $errors), 'reason' => read_text($data, 'reason', $errors, true, MAX_ADDRESS_LENGTH),
                      'reference' => read_text($data, 'reference', $errors, false)];
            send_validation_errors_if_any($errors);
            send_json(reverse_subscription_payment($admin, $payment_id, $kind, $input, read_request_key($data)));

        case 'invoice_void':
            $invoice_id = read_optional_id($data, 'invoice_id');
            if ($invoice_id === null) {
                send_json(['error' => 'NOT_FOUND'], 404);
            }
            $reason = read_text($data, 'reason', $errors, true, MAX_ADDRESS_LENGTH);
            send_validation_errors_if_any($errors);
            send_json(void_subscription_invoice($admin, $invoice_id, $reason));

        case 'subscription_cancel':
            $shop_id = read_optional_id($data, 'shop_id');
            if ($shop_id === null) {
                send_json(['error' => 'NOT_FOUND'], 404);
            }
            $date = read_date($data, 'effective_date', $errors);
            $reason = read_text($data, 'reason', $errors, true, MAX_ADDRESS_LENGTH);
            send_validation_errors_if_any($errors);
            send_json(cancel_subscription($admin, $shop_id, $date, $reason));

        case 'period_edit':
            $shop_id = read_optional_id($data, 'shop_id');
            $subscription_id = read_optional_id($data, 'subscription_id');
            $version_id = read_optional_id($data, 'plan_version_id');
            if ($shop_id === null || $subscription_id === null) {
                send_json(['error' => 'NOT_FOUND'], 404);
            }
            if ($version_id === null) {
                $errors['plan_version_id'] = 'required';
            }
            $input = ['plan_version_id' => (int) $version_id, 'start_date' => read_date($data, 'start_date', $errors), 'end_date' => read_date($data, 'end_date', $errors),
                      'reason' => read_text($data, 'reason', $errors, true, MAX_ADDRESS_LENGTH),
                      'expected' => is_array($data['expected'] ?? null) ? $data['expected'] : [], 'confirm_capacity' => ($data['confirm_capacity'] ?? false) === true];
            send_validation_errors_if_any($errors);
            send_json(edit_subscription_period($admin, $shop_id, $subscription_id, $input));

        default:
            send_json(['error' => 'VALIDATION', 'fields' => ['operation' => 'invalid_choice']], 422);
    }
} catch (BillingError $error) {
    send_json(['error' => $error->getMessage(), 'fields' => $error->fields], $error->http_status);
}
