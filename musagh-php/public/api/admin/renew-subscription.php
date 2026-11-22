<?php
/*
 * POST /api/admin/renew-subscription.php   (platform administrator only)
 * body: { "shop_id": 5, "plan": "basic", "start_date": "2027-11-13", "end_date": "2028-11-12",
 *         "renewal_key": "<random key from the dialog>", "confirm": false | true }
 *
 * Step 1 (confirm = false): checks the new period and returns it for the confirmation screen. Nothing is saved.
 * Step 2 (confirm = true):  checks again and adds the new subscription period.
 *
 * Rules: the start is not in the past, the end is after the start, the period does not overlap another
 * period of the same shop, and the shop is not a cancelled registration. Sending the same renewal_key
 * again (double click) returns the subscription already created instead of creating a second one.
 * Renewing never changes the shop status or any account. Every renewal is written to the activity log.
 *
 * After saving, the answer also contains the shop's updated table row (row_html) and "covered until",
 * so the page can show the change at once without reloading.
 *
 * After migration 009: routed through the billing service (see below). No unpriced period is created.
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/validation.php';
require_once __DIR__ . '/../../../src/subscriptions.php';
require_once __DIR__ . '/../../../src/subscription_billing.php';
require_once __DIR__ . '/../../../src/views/renewal_views.php';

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
    // After migration 009 any ACTIVE plan of subscription_plans; before it, the three fixed plans
    'plan'        => read_choice($data, 'plan', billing_schema_ready() ? active_plan_codes() : SUBSCRIPTION_PLANS, $errors),
    'start_date'  => read_date($data, 'start_date', $errors),
    'end_date'    => read_date($data, 'end_date', $errors),
    'renewal_key' => get_string_field($data, 'renewal_key'),
];
if (!preg_match('/^[A-Za-z0-9-]{16,64}$/', $input['renewal_key'])) {
    send_json(['error' => 'VALIDATION'], 422);   // The dialog always sends one; a missing key means a broken request
}
send_validation_errors_if_any($errors);

$save = ($data['confirm'] ?? false) === true;

/*
 * After migration 009 this older endpoint goes through the billing service like every other period: the dates must be
 * whole months or years from the start (they become the billing cycle), the plan's newest version must have a price
 * for that cycle and billing must be configured; saving issues the invoice. Otherwise it is refused with the reason
 * (PERIOD_NOT_BILLING_CYCLE, PRICE_NOT_CONFIGURED, BILLING_NOT_CONFIGURED, ...). It never creates a free or unpriced
 * period: a free period is only possible from the subscription page, with a reason.
 */
if (billing_schema_ready()) {
    $database = get_database_connection();
    $statement = $database->prepare('SELECT * FROM shops WHERE id = :id');
    $statement->execute(['id' => $shop_id]);
    $shop = $statement->fetch();
    if ($shop === false) {
        send_json(['error' => 'NOT_FOUND'], 404);
    }
    // The same request again (double click): the billing service answers with the period already created
    $repeat = find_subscription_by_renewal_key($database, $input['renewal_key']) !== null;
    if (!$repeat) {
        if ($shop['status'] === 'cancelled') {
            send_json(['error' => 'SHOP_STATUS_CHANGED'], 409);
        }
        // Same first answers as before for wrong dates (past, end before start, too long, overlap), then the dates
        // must be whole billing cycles
        $date_errors = check_renewal_period(list_shop_subscriptions($database, $shop_id), $input['start_date'], $input['end_date'], get_today());
        if ($date_errors !== []) {
            send_json(['error' => 'VALIDATION', 'fields' => $date_errors], 422);
        }
    }
    $cycles = dates_to_billing_cycles($input['start_date'], $input['end_date']);
    if ($cycles === null) {
        send_json(['error' => 'PERIOD_NOT_BILLING_CYCLE', 'fields' => ['end_date' => 'not_billing_cycle']], 422);
    }
    $version_id = newest_plan_version_id($database, $input['plan']);
    if ($version_id === null) {
        send_json(['error' => 'PLAN_ARCHIVED', 'fields' => ['plan' => 'plan_archived']], 409);
    }
    $period = $cycles + ['plan_version_id' => $version_id, 'start_date' => $input['start_date'], 'discount_fils' => 0, 'discount_reason' => ''];
    try {
        if (!$save) {
            $quote = build_period_quote($database, $shop, $period, get_today());
            send_json(['saved' => false, 'duplicate' => false, 'days' => $quote['days'], 'quote' => $quote,
                       'subscription' => ['plan' => $input['plan'], 'start_date' => $quote['start_date'], 'end_date' => $quote['end_date']]]);
        }
        $created = create_subscription_period($admin, $shop_id, $period, $input['renewal_key']);
    } catch (BillingError $error) {
        send_json(['error' => $error->getMessage(), 'fields' => $error->fields], $error->http_status);
    }
    $statement = $database->prepare('SELECT id, shop_id, plan, start_date, end_date FROM subscriptions WHERE id = :id');
    $statement->execute(['id' => $created['subscription_id']]);
    $today = get_today();
    $updated = list_shop_subscriptions_for_admin(['search' => '', 'status' => null, 'shop_id' => $shop_id], $today);
    send_json([
        'saved' => true, 'duplicate' => $created['duplicate'], 'subscription' => $statement->fetch(), 'days' => null,
        'invoice_id' => $created['invoice_id'] ?? null, 'invoice_number' => $created['invoice_number'] ?? null,
        'covered_until' => $updated[0]['subscription']['covered_until'] ?? null, 'row_html' => get_renewal_row_html($shop_id, $today),
    ]);
}

// Before migration 009 only (no billing tables yet): the earlier renewal without a price
$result = renew_subscription($admin, $shop_id, $input, $save);

if (isset($result['fields'])) {
    send_json(['error' => 'VALIDATION', 'fields' => $result['fields']], 422);
}
if (isset($result['error'])) {
    $status = ['NOT_FOUND' => 404, 'VALIDATION' => 422][$result['error']] ?? 409;
    send_json(['error' => $result['error']], $status);
}

$answer = [
    'saved'        => $save,
    'duplicate'    => $result['duplicate'],
    'subscription' => $result['subscription'],
    'days'         => $result['days'] ?? null,
];
if ($save) {
    $today = get_today();
    $updated = list_shop_subscriptions_for_admin(['search' => '', 'status' => null, 'shop_id' => $shop_id], $today);
    $answer['covered_until'] = $updated[0]['subscription']['covered_until'] ?? null;
    $answer['row_html'] = get_renewal_row_html($shop_id, $today);
}
send_json($answer);
