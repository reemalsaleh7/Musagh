<?php
/*
 * POST /api/customer-display/pair.php   Header: X-Pairing-Code: <one-time code from the QR link>
 * For a customer display on ANOTHER device (iPad). No sign-in session, no cookies, no CSRF token: the device
 * exchanges the one-time pairing code (valid a few minutes) for its own display token. The code works once;
 * it is read from a header, never from the URL, so it does not appear in server logs.
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/customer_display.php';

header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
require_post_method();

$token = pair_customer_display_device((string) ($_SERVER['HTTP_X_PAIRING_CODE'] ?? ''));
if ($token === null) {
    send_json(['error' => 'PAIRING_INVALID'], 401);
}
send_json(['token' => $token]);
