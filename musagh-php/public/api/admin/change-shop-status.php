<?php
/*
 * POST /api/admin/change-shop-status.php   (platform administrator only)
 * body: { "shop_id": 5, "action": "suspend" | "reactivate" | "cancel_registration", "reason": "..." }
 *
 *   suspend              active shop -> suspended (reason required). Its manager and branch accounts lose
 *                        access on their next request. No data is deleted.
 *   reactivate           suspended shop -> active (or pending activation if the manager never activated).
 *                        Refused when the subscription has ended.
 *   cancel_registration  pending shop -> cancelled. The manager invitation and all activation links stop working.
 *
 * Every change is written to the activity log.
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
$action = read_choice($data, 'action', ['suspend', 'reactivate', 'cancel_registration'], $errors);
$reason = read_text($data, 'reason', $errors, $action === 'suspend', MAX_ADDRESS_LENGTH);
send_validation_errors_if_any($errors);

if ($action === 'suspend') {
    $result = suspend_shop($admin, $shop_id, $reason);
} elseif ($action === 'reactivate') {
    $result = reactivate_shop($admin, $shop_id);
} else {
    $result = cancel_shop_registration($admin, $shop_id, $reason);
}

if (isset($result['error'])) {
    send_json(['error' => $result['error']], $result['error'] === 'NOT_FOUND' ? 404 : 409);
}
// Also in the shop's subscription history (who, when, why, effective date = today)
require_once __DIR__ . '/../../../src/subscription_billing.php';
$event = ['suspend' => 'shop_suspended', 'reactivate' => 'shop_reactivated', 'cancel_registration' => 'registration_cancelled'][$action];
record_status_event($admin, $shop_id, $event, $reason);
send_json(['status' => $result['status']]);
