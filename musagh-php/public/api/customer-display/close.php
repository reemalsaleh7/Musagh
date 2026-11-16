<?php
/*
 * POST /api/customer-display/close.php   (cashier: signed in, "sell" permission, CSRF token)
 * Headers: X-Cashier-Context, X-Cashier-Nonce
 * Ends the customer display of THIS cashier tab only. Other tabs' displays keep working.
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/customer_display.php';

require_post_method();
[$account, $display] = require_cashier_display_api();

revoke_customer_display($display);
send_json(['closed' => true]);
