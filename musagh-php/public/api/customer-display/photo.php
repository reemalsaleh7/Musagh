<?php
/*
 * GET /api/customer-display/photo.php?ref=<line ref>   Header: X-Display-Token: <token>
 * For the customer display window: the photo of one item of the quotation it shows now.
 * The ref is a per-display value (not the item ID or code); the token is sent in a header, never in the URL.
 * The photo is sent WITHOUT its hidden metadata (location, date, device…). No photo: 404, and the
 * display shows an icon instead.
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/customer_display.php';

header('Referrer-Policy: no-referrer');
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    send_json(['error' => 'METHOD_NOT_ALLOWED'], 405);
}

$photo = get_customer_display_photo((string) ($_SERVER['HTTP_X_DISPLAY_TOKEN'] ?? ''), (string) ($_GET['ref'] ?? ''));
if ($photo === null) {
    http_response_code(404);
    header('Cache-Control: no-store');
    exit;
}
header('Content-Type: ' . $photo['type']);
header('Content-Length: ' . strlen($photo['bytes']));
header('Cache-Control: no-store');   // Nothing of a sale stays in the display computer's cache
header('X-Content-Type-Options: nosniff');
echo $photo['bytes'];
