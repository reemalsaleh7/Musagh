<?php
/*
 * GET /api/customer-display/state.php?since=<version>   Header: X-Display-Token: <token>
 * For the customer display window. No sign-in session and no CSRF token are used here: only the
 * display token, which gives read-only access to the customer-facing state of ONE paired display.
 * The token is read from a header (never from the URL), so it does not appear in server logs.
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/customer_display.php';

header('Referrer-Policy: no-referrer');
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    send_json(['error' => 'METHOD_NOT_ALLOWED'], 405);
}

$token = (string) ($_SERVER['HTTP_X_DISPLAY_TOKEN'] ?? '');
$since = ctype_digit((string) ($_GET['since'] ?? '')) ? (int) $_GET['since'] : 0;

$result = get_display_state($token, $since);
send_json($result, $result['status'] === 'invalid' ? 401 : 200);
