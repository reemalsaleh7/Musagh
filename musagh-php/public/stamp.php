<?php
/*
 * The shop's current stamp, for the shop's manager only (Settings preview and the invoice preview).
 * Issued invoices use their own copy (invoice-asset.php). Anything else answers 404.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/invoice_identity.php';

$account = require_signed_in_page();
$stamp = $account['role'] === 'manager' && $account['shop_id'] !== null ? shop_stamp((int) $account['shop_id']) : null;
$file = $stamp === null ? null : read_logo_file($stamp['file'], 'stamp');

header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; sandbox");
header('Cross-Origin-Resource-Policy: same-origin');
if ($file === null) {
    http_response_code(404);
    header('Cache-Control: no-store');
    exit;
}
header('Content-Type: ' . $file['type']);
header('Content-Length: ' . strlen($file['bytes']));
header('Cache-Control: private, max-age=86400');
echo $file['bytes'];
