<?php
/*
 * POST /api/customer-display/open.php   (cashier: signed in, "sell" permission, CSRF token)
 * Optional headers: X-Cashier-Context and X-Cashier-Nonce (sent when THIS tab already has a context).
 *
 * Pairs a customer display with ONE cashier tab and returns, once: the display token, the tab's context key
 * and its nonce. A new tab gets a new context, so other tabs' displays are never revoked or overwritten.
 * The same tab reopening replaces only its own display. A copied context with the wrong nonce
 * (e.g. a duplicated tab) is refused with CONTEXT_IN_USE.
 *
 * Body {"device": "other"}: the display will run on another device (an iPad scanning a QR code).
 * Then no token is returned, only a link with a one-time pairing code valid for a few minutes, on the laptop's
 * local network address (scripts/start-app-lan.cmd) or, on a hosted server, the site's HTTPS address (config
 * 'app_url'; see display_link_origin()). LAN_NOT_ENABLED when neither is available (a laptop run for itself only).
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/customer_display.php';

require_post_method();
$account = require_capability_api('sell');
require_display_module_api($account);
require_valid_csrf_token();

$branch = get_selling_branch($account);
if ($branch === null) {
    send_json(['error' => 'NO_ACTIVE_BRANCH'], 409);
}

$other_device = (read_json_body()['device'] ?? '') === 'other';
$origin = display_link_origin();
if ($other_device && $origin === null) {
    send_json(['error' => 'LAN_NOT_ENABLED'], 409);
}

[$context, $nonce] = read_cashier_context_headers();
$result = open_customer_display($account, $branch, $context, $nonce, $other_device);
if (isset($result['error'])) {
    send_json(['error' => $result['error']], 409);
}
$answer = ['context' => $result['context'], 'nonce' => $result['nonce'], 'expires_in_hours' => DISPLAY_SESSION_HOURS];
if ($other_device) {
    // The code is in the fragment (#p=...): browsers never send it to the server or in the Referer
    $answer['link'] = $origin . '/customer-display.php#p=' . $result['pairing_code'];
    $answer['pairing_seconds'] = PAIRING_CODE_MINUTES * 60;
} else {
    $answer['token'] = $result['token'];
}
send_json($answer);
