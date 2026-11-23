<?php
require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/views/employee_views.php';
$viewer = require_capability_page('view_invoices');
$is_manager = $viewer['role'] === 'manager';   // Any invoice of the manager's own shop, read only (src/manager_records.php)
$account = $is_manager ? $viewer : employee_page('view_invoices', '/invoices.php', 'nav.invoices');
$printing = ($_GET['print'] ?? '') === '1' && (!$is_manager || account_can($account, 'print_invoices'));
$nav_path = $is_manager ? '/sales-reports.php' : '/invoices.php';
try {
    if ($is_manager) {
        require_once __DIR__ . '/../src/manager_records.php';
    }
    $invoice = $is_manager ? manager_invoice($account, employee_id($_GET['id'] ?? 0)) : employee_invoice($account, employee_id($_GET['id'] ?? 0), $printing);
} catch (EmployeeWorkflowError $error) {
    http_response_code($error->http_status);
    render_app_start($account, $nav_path, 'Invoice');
    echo bilingual('الفاتورة غير متاحة لهذا الحساب.', 'Invoice unavailable for this account.', 'p');
    render_app_end();
    exit;
}
$sale = $invoice['sale'];
// The logo and stamp are the invoice's OWN copies taken when it was issued (src/invoice_identity.php); an invoice issued
// before that has none, and none is invented. No sample stamp ever appears here (only on invoice-preview.php).
require_once __DIR__ . '/../src/views/invoice_view.php';
require_once __DIR__ . '/../src/invoice_identity.php';
$asset = fn (string $kind) => '/invoice-asset.php?id=' . (int) $sale['id'] . '&kind=' . $kind;
$has_logo = invoice_identity_ready() && read_invoice_asset($sale['invoice_logo_path'] ?? null) !== null;
$has_stamp = invoice_identity_ready() && read_invoice_asset($sale['invoice_stamp_path'] ?? null) !== null;
render_app_start($account, $nav_path, $sale['invoice_no']);
?>
<div class="invoice-toolbar no-print">
  <h1 class="page-title"><?= bilingual('فاتورة ' . $sale['invoice_no'], 'Invoice ' . $sale['invoice_no']) ?></h1>
  <?php if (account_can($account, 'print_invoices')): ?>
    <a class="button button-primary button-small" href="/invoice.php?id=<?= (int) $sale['id'] ?>&amp;print=1"><?= icon('printer') ?><?= bilingual('طباعة / حفظ PDF', 'Print / Save PDF') ?></a>
  <?php endif; ?>
</div>
<?php render_invoice_sheet($sale, $invoice['lines'], ['logo_url' => $has_logo ? $asset('logo') : null,
    'stamp' => $has_stamp ? 'real' : 'none', 'stamp_url' => $has_stamp ? $asset('stamp') : null]); ?>
<?php
// After a sale the cashier lands here: keep this tab's customer display connected (no visible change)
render_app_end(array_merge(account_can($account, 'sell') ? ['/assets/js/customer-display-cashier.js'] : [],
    $printing ? ['/assets/js/invoice-print.js'] : [])); ?>
