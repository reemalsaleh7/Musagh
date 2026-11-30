<?php
/*
 * POST /api/admin/register-shop.php   (platform administrator only)
 * Registers a shop, its subscription and an invited manager, then emails the activation link
 * (FR02, FR03, FR04).
 *
 * The first subscription period goes through the billing service (subscription_billing.php), exactly like a renewal:
 *   plan_version_id, billing_cycle, cycles, start_date ("" = today), discount, discount_reason
 *       -> a priced period and its invoice, saved together with the shop (or nothing is saved)
 *   complimentary = true, complimentary_reason, complimentary_confirm = true
 *       -> an explicit FREE period (no invoice), kept with its reason in the history and the activity log
 *   preview = true -> only the quote of that period (nothing is saved)
 * There is no period without a price that is not an explicit free period.
 *
 * Before migration 009 is applied (no billing tables), the earlier form is kept: plan, start_date, end_date.
 *
 * request_key (the page sends one per previewed registration): the same key again returns the first registration
 * (duplicate = true) instead of "already used" errors. The invitation email is sent after the registration is saved;
 * its result is invitation_sent (src/shops.php register_shop).
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/validation.php';
require_once __DIR__ . '/../../../src/shops.php';
require_once __DIR__ . '/../../../src/accounts.php';
require_once __DIR__ . '/../../../src/billing_input.php';

require_post_method();
$admin = require_capability_api('admin');
require_valid_csrf_token();

$data = read_json_body();
$errors = [];
$billing = billing_schema_ready();

if ($billing && ($data['preview'] ?? false) === true) {
    $period = read_period_input($data, $errors);
    send_validation_errors_if_any($errors);
    try {
        // A shop that does not exist yet: no periods, no branches, no accounts
        $quote = build_period_quote(get_database_connection(), ['id' => 0, 'status' => 'pending_activation'], $period, get_today());
    } catch (BillingError $error) {
        send_json(['error' => $error->getMessage(), 'fields' => $error->fields], $error->http_status);
    }
    send_json(['quote' => $quote]);
}

$input = [
    'name'          => read_bilingual_text($data, 'name_ar', 'name_en', $errors, true),
    'cr_number'     => read_text($data, 'cr_number', $errors, true, 30),
    'address'       => read_bilingual_text($data, 'address_ar', 'address_en', $errors, false, MAX_ADDRESS_LENGTH),
    'phone'         => read_phone($data, 'phone', $errors, true),
    'shop_email'    => read_email($data, 'shop_email', $errors, false),
    'manager_name'  => read_bilingual_text($data, 'manager_name_ar', 'manager_name_en', $errors, true),
    'manager_email' => read_email($data, 'manager_email', $errors, true),
    'manager_phone' => read_phone($data, 'manager_phone', $errors, false),
];

if ($billing) {
    $input['period'] = read_period_input($data, $errors);
    $key = get_string_field($data, 'request_key');
    $input['request_key'] = preg_match('/^[A-Za-z0-9-]{16,64}$/', $key) ? $key : 'reg-' . bin2hex(random_bytes(16));
} else {
    $input['plan'] = read_choice($data, 'plan', SUBSCRIPTION_PLANS, $errors);
    $input['start_date'] = read_date($data, 'start_date', $errors);
    $input['end_date'] = read_date($data, 'end_date', $errors);
    $dates_are_valid = !isset($errors['start_date']) && !isset($errors['end_date']);
    if ($dates_are_valid && $input['end_date'] <= $input['start_date']) {
        $errors['end_date'] = 'end_before_start';
    }
}
send_validation_errors_if_any($errors);

try {
    $result = register_shop($admin, $input);
} catch (BillingError $error) {
    send_json(['error' => $error->getMessage(), 'fields' => $error->fields], $error->http_status);
} catch (PDOException $error) {
    if (is_unique_violation($error, 'shops_cr_number_key')) {
        send_json(['error' => 'CR_TAKEN', 'fields' => ['cr_number' => 'duplicate']], 409);
    }
    if (is_unique_violation($error, 'accounts_email_unique')) {
        send_json(['error' => 'EMAIL_TAKEN', 'fields' => ['manager_email' => 'duplicate']], 409);
    }
    if (is_unique_violation($error, 'subscriptions_renewal_key_key')) {
        send_json(['error' => 'DUPLICATE_REQUEST'], 409);   // The same registration sent twice: the first one was saved
    }
    throw $error;
}

// The shop is registered (HTTP 200) even when the invitation email could not be sent: invitation_sent = false tells the
// page to say so (the administrator resends it with "Resend activation"). duplicate = true: this request was already
// saved earlier (same request_key), nothing new was created and no email was sent again (invitation_sent = null).
$invitation_sent = $result['invitation_sent'];   // true | false | null (duplicate: not attempted again)
send_json([
    'shop_id'                      => $result['shop_id'],
    'subscription'                 => $result['subscription'] ?? null,
    'invitation_sent'              => $invitation_sent,
    'duplicate'                    => $result['duplicate'],
    'development_activation_link'  => $invitation_sent === true ? get_development_activation_link($result['activation_token']) : null,
]);
