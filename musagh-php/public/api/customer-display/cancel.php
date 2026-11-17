<?php
/*
 * POST /api/customer-display/cancel.php   (cashier: signed in, "sell" permission, CSRF token)
 * Headers: X-Cashier-Context, X-Cashier-Nonce (only THIS tab's display is changed)
 * body: { "seq": ... }
 * The sale was cancelled: the display goes back to the welcome screen and keeps nothing of that sale.
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/customer_display.php';

require_post_method();
[$account, $display] = require_cashier_display_api();

$version = clear_customer_display($display, read_display_seq(read_json_body()));
if ($version === null) {
    send_json(['error' => 'STALE_UPDATE'], 409);
}
send_json(['version' => $version]);
