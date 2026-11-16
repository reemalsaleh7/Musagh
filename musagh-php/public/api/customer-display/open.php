<?php
/*
 * POST /api/customer-display/open.php   (cashier: signed in, "sell" permission, CSRF token)
 * Optional headers: X-Cashier-Context and X-Cashier-Nonce (sent when THIS tab already has a context).
 *
 * Pairs a customer display with ONE cashier tab and returns, once: the display token, the tab's context key
 * and its nonce. A new tab gets a new context, so other tabs' displays are never revoked or overwritten.
 * The same tab reopening replaces only its own display. A copied context with the wrong nonce
 * (e.g. a duplicated tab) is refused with CONTEXT_IN_USE.
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/customer_display.php';

require_post_method();
$account = require_capability_api('sell');
require_valid_csrf_token();

$branch = get_selling_branch($account);
if ($branch === null) {
    send_json(['error' => 'NO_ACTIVE_BRANCH'], 409);
}

[$context, $nonce] = read_cashier_context_headers();
$result = open_customer_display($account, $branch, $context, $nonce);
if (isset($result['error'])) {
    send_json(['error' => $result['error']], 409);
}
send_json([
    'token'            => $result['token'],
    'context'          => $result['context'],
    'nonce'            => $result['nonce'],
    'expires_in_hours' => DISPLAY_SESSION_HOURS,
]);
