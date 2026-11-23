<?php
/*
 * The shop / branch logo for a paired customer display (token in the X-Display-Token header, never in the URL).
 * 404 when the token is not valid or no logo is set (the display then keeps the Musagh logo).
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/customer_display.php';

header('Referrer-Policy: no-referrer');
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    send_json(['error' => 'METHOD_NOT_ALLOWED'], 405);
}
$logo = get_customer_display_logo((string) ($_SERVER['HTTP_X_DISPLAY_TOKEN'] ?? ''));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
if ($logo === null) {
    http_response_code(404);
    exit;
}
header('Content-Type: ' . $logo['type']);
header('Content-Length: ' . strlen($logo['bytes']));
echo $logo['bytes'];
