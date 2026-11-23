<?php
require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/views/employee_views.php';
// Shop manager: Sales & invoices is the sales and invoice report (filters, totals, every invoice of the shop)
$viewer = require_capability_page('view_invoices');
if ($viewer['role'] === 'manager') {
    header('Location: /sales-reports.php', true, 302);
    exit;
}
$account = employee_page('view_invoices', '/invoices.php', 'nav.invoices');
$list = employee_records($account, 'sales', (int) ($_GET['page'] ?? 1));
render_app_start($account, '/invoices.php', 'Invoices');
render_page_header('الفواتير', 'Invoices');
?>
<section class="panel"><table class="data-table"><thead><tr><th><?= bilingual('الفاتورة', 'Invoice') ?></th><th><?= bilingual('التاريخ', 'Date') ?></th><th><?= translated('price.total') ?></th></tr></thead><tbody>
<?php foreach ($list['rows'] as $sale): ?><tr>
  <td><a href="/invoice.php?id=<?= (int) $sale['id'] ?>"><?= escape_html($sale['invoice_no']) ?></a></td>
  <td class="num ltr"><?= employee_time($sale['created_at']) ?></td><td><?= employee_money($sale['total_fils']) ?></td>
</tr><?php endforeach; ?></tbody></table><?php employee_empty($list); employee_pagination($list); ?></section>
<?php render_app_end(); ?>
