<?php
/*
 * GET /invoice-asset.php?id=<sale>&kind=logo|stamp - the copy saved with ONE invoice when it was issued.
 * Served only to an account that may open that invoice (the same checks as invoice.php: the manager of the shop, or
 * the branch account of that branch). Anything else answers 404.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/views/employee_views.php';
require_once __DIR__ . '/../src/invoice_identity.php';

$account = require_capability_page('view_invoices');
$kind = ($_GET['kind'] ?? '') === 'stamp' ? 'stamp' : 'logo';
$file = null;
try {
    if ($account['role'] === 'manager') {
        require_once __DIR__ . '/../src/manager_records.php';
        $invoice = manager_invoice($account, employee_id($_GET['id'] ?? 0));
    } elseif ($account['role'] === 'branch') {
        $invoice = employee_invoice($account, employee_id($_GET['id'] ?? 0));
    } else {
        $invoice = null;
    }
    if ($invoice !== null && invoice_identity_ready()) {
        $file = read_invoice_asset($invoice['sale'][$kind === 'stamp' ? 'invoice_stamp_path' : 'invoice_logo_path'] ?? null);
    }
} catch (Throwable) {
    $file = null;
}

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
header('Cache-Control: private, max-age=604800');   // an issued invoice's copy never changes
echo $file['bytes'];
