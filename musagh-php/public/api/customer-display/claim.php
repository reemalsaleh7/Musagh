<?php
/*
 * POST /api/customer-display/claim.php   (cashier: signed in, "sell" permission, CSRF token)
 * Headers: X-Cashier-Context, X-Cashier-Nonce
 *
 * Sent by a cashier tab when it loads (first load or refresh) and still holds a context. The server rotates
 * the tab nonce and returns the new one. If another tab still uses the old nonce (it was duplicated), that tab
 * is rejected from now on with CONTEXT_MOVED, so two tabs can never silently share one display.
 * Body {"next": nonce}: the new nonce proposed by the tab (saved by it before sending, see claim_cashier_context).
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/customer_display.php';

require_post_method();
$account = require_capability_api('sell');
require_display_module_api($account);
require_valid_csrf_token();

[$context, $nonce] = read_cashier_context_headers();
$next = read_json_body()['next'] ?? '';   // New nonce proposed (and already saved) by the tab
$result = claim_cashier_context($account, $context, $nonce, is_string($next) ? $next : '');
if (isset($result['error'])) {
    send_json(['error' => $result['error']], 409);
}
send_json(['nonce' => $result['nonce']]);
