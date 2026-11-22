<?php
require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/views/employee_views.php';
$account = employee_page('view_invoices', '/invoices.php', 'nav.invoices');
$printing = ($_GET['print'] ?? '') === '1';
try {
    $invoice = employee_invoice($account, employee_id($_GET['id'] ?? 0), $printing);
} catch (EmployeeWorkflowError $error) {
    http_response_code($error->http_status);
    render_app_start($account, '/invoices.php', 'Invoice');
    echo bilingual('الفاتورة غير متاحة لهذا الحساب.', 'Invoice unavailable for this account.', 'p');
    render_app_end();
    exit;
}
$sale = $invoice['sale'];
render_app_start($account, '/invoices.php', $sale['invoice_no']);
render_page_header('فاتورة ' . $sale['invoice_no'], 'Invoice ' . $sale['invoice_no']);
?>
<article class="panel invoice-document">
  <?= bilingual_field($sale, 'shop_name', 'h2') ?><p><?= bilingual_field($sale, 'branch_name') ?></p>
  <p><?= bilingual('السجل التجاري: ', 'CR: ') ?><?= escape_html($sale['shop_cr_number']) ?> · <?= escape_html($sale['shop_phone']) ?></p>
  <p><?= bilingual_field($sale, 'shop_address') ?> · <?= bilingual_field($sale, 'branch_address') ?></p>
  <p><?= employee_time($sale['created_at']) ?> · <?= bilingual_field($sale, 'seller_name') ?></p>
  <p><?= bilingual('العميل: ', 'Customer: ') ?><?= escape_html($sale['customer_name']) ?></p>
  <p><?= bilingual('طريقة الدفع: ', 'Payment: ') ?><?= escape_html(tx(...match ($sale['payment_method']) {
      'cash' => ['نقدًا', 'Cash'], 'card' => ['بطاقة', 'Card'], default => ['تحويل بنكي', 'Bank transfer'],
  })) ?> · <?= escape_html($sale['payment_reference']) ?></p>
  <div class="table-wrapper"><table class="data-table"><thead><tr>
    <th><?= translated('item.code') ?></th><th><?= translated('item.description') ?></th><th><?= translated('item.karat') ?></th><th><?= translated('item.weight') ?></th>
    <th><?= bilingual('سعر العيار/غ', 'Karat rate/g') ?></th><th><?= translated('price.gold') ?></th><th><?= translated('price.making') ?></th>
    <th><?= translated('price.fees') ?></th><th><?= bilingual('الخصم', 'Discount') ?></th><th><?= translated('price.vat') ?></th><th><?= translated('price.total') ?></th>
  </tr></thead><tbody><?php foreach ($invoice['lines'] as $line): ?><tr>
    <td><?= escape_html($line['item_code']) ?><br><small><?= escape_html($line['rate_source']) ?> · <?= employee_time($line['rate_fetched_at']) ?></small></td><td><?= bilingual_field($line, 'description') ?></td><td><?= (int) $line['karat'] ?>K</td>
    <td><?= escape_html(format_mg_as_grams((int) $line['weight_mg'])) ?> g</td>
    <?php foreach (['karat_rate_fils', 'gold_fils', 'making_fils', 'fees_fils', 'discount_fils', 'vat_fils', 'total_fils'] as $field): ?><td><?= employee_money($line[$field]) ?></td><?php endforeach; ?>
  </tr><?php endforeach; ?></tbody></table></div>
  <dl class="details-list"><?php foreach (['subtotal_fils' => ['قبل الخصم والضريبة', 'Subtotal'], 'discount_fils' => ['الخصم', 'Discount'], 'vat_fils' => ['الضريبة', 'VAT'], 'total_fils' => ['الإجمالي', 'Total']] as $field => $label): ?>
    <div><dt><?= bilingual(...$label) ?></dt><dd><?= employee_money($sale[$field]) ?></dd></div>
  <?php endforeach; ?></dl>
  <p><?= $sale['tax_enabled'] ? bilingual('الضريبة مفعلة', 'Tax enabled') : bilingual('الضريبة غير مفعلة', 'Tax disabled') ?> · <?= bilingual('معدل الضريبة: ', 'Tax rate: ') ?><?= escape_html(format_bp_as_percent((int) $sale['tax_rate_bp'])) ?>%
    · <?= bilingual('أساس الضريبة: ', 'Tax base: ') ?><?= $sale['tax_base'] === 'full' ? bilingual('كامل القيمة', 'Full value') : bilingual('المصنعية والرسوم', 'Making and fees') ?></p>
</article>
<?php if (account_can($account, 'print_invoices')): ?>
  <p class="no-print"><a class="button button-primary" href="/invoice.php?id=<?= (int) $sale['id'] ?>&amp;print=1"><?= bilingual('طباعة / حفظ PDF', 'Print / Save PDF') ?></a></p>
<?php endif; ?>
<?php
// After a sale the cashier lands here: keep this tab's customer display connected (no visible change)
render_app_end(array_merge(account_can($account, 'sell') ? ['/assets/js/customer-display-cashier.js'] : [],
    $printing ? ['/assets/js/invoice-print.js'] : [])); ?>
