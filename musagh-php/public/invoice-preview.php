<?php
/*
 * Invoice design preview (shop manager, from Settings -> Shop identity). Shows the invoice sheet with the shop's
 * CURRENT identity (name, CR, contact, logo) and clearly sample items, marked "Preview - not a real invoice" on screen
 * and on paper. The stamp area shows the shop's real stamp when it is uploaded and switched on; otherwise a sample
 * stamp with the shop's name and "نموذج غير معتمد". Nothing is saved and no invoice number is used.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/views/invoice_view.php';
require_once __DIR__ . '/../src/invoice_identity.php';

$account = require_capability_page('settings');
if ($account['role'] !== 'manager') {
    http_response_code(403);
    require __DIR__ . '/no-access.php';
    exit;
}
$database = get_database_connection();
$statement = $database->prepare('SELECT name_ar, name_en, cr_number, phone, email, address_ar, address_en FROM shops WHERE id = :id');
$statement->execute(['id' => (int) $account['shop_id']]);
$shop = $statement->fetch();
$statement = $database->prepare('SELECT name_ar, name_en, address_ar, address_en, phone FROM branches WHERE shop_id = :id AND is_active ORDER BY created_at, id LIMIT 1');
$statement->execute(['id' => (int) $account['shop_id']]);
$branch = $statement->fetch() ?: ['name_ar' => '', 'name_en' => '', 'address_ar' => '', 'address_en' => '', 'phone' => ''];
$stamp = shop_stamp((int) $account['shop_id']);
$logo = resolve_logo((int) $account['shop_id'], null);
$now = gmdate('c');
// Sample items (clearly sample) with consistent sums: gold + making + fees - discount + VAT (10% on making and fees)
$sample = [
    ['قطعة نموذجية: خاتم ذهب', 'Sample item: gold ring', 21, 4250, 38787, 10625, 1000, 0],
    ['قطعة نموذجية: سوار مشغول يدويًا', 'Sample item: hand-made bracelet', 22, 12800, 40634, 32000, 1500, 2000],
];
$lines = [];
$totals = ['gold' => 0, 'making' => 0, 'fees' => 0, 'discount' => 0, 'vat' => 0, 'total' => 0];
foreach ($sample as $i => [$ar, $en, $karat, $mg, $rate, $making, $fees, $discount]) {
    $gold = intdiv($mg * $rate + 500, 1000);
    $vat = intdiv(($making + $fees - $discount) * 1000 + 5000, 10000);
    $total = $gold + $making + $fees - $discount + $vat;
    $lines[] = ['item_code' => 'SAMPLE-' . ($i + 1), 'description_ar' => $ar, 'description_en' => $en, 'karat' => $karat, 'weight_mg' => $mg,
        'karat_rate_fils' => $rate, 'gold_fils' => $gold, 'making_fils' => $making, 'fees_fils' => $fees, 'discount_fils' => $discount,
        'vat_fils' => $vat, 'total_fils' => $total, 'rate_source' => tx('مثال', 'example'), 'rate_fetched_at' => $now];
    foreach (['gold' => $gold, 'making' => $making, 'fees' => $fees, 'discount' => $discount, 'vat' => $vat, 'total' => $total] as $k => $v) {
        $totals[$k] += $v;
    }
}
$sale = [
    'invoice_no' => tx('نموذج', 'SAMPLE'), 'created_at' => $now, 'shop_name_ar' => $shop['name_ar'], 'shop_name_en' => $shop['name_en'],
    'shop_cr_number' => $shop['cr_number'], 'shop_phone' => $shop['phone'], 'shop_email' => $shop['email'],
    'shop_address_ar' => $shop['address_ar'], 'shop_address_en' => $shop['address_en'],
    'branch_name_ar' => $branch['name_ar'], 'branch_name_en' => $branch['name_en'], 'branch_address_ar' => $branch['address_ar'] ?? '',
    'branch_address_en' => $branch['address_en'] ?? '', 'branch_phone' => $branch['phone'] ?? '',
    'customer_name' => tx('اسم العميل (مثال)', 'Customer name (example)'), 'payment_method' => 'cash', 'payment_reference' => '',
    'seller_name_ar' => 'البائع (مثال)', 'seller_name_en' => 'Seller (example)',
    'subtotal_fils' => $totals['gold'] + $totals['making'] + $totals['fees'], 'discount_fils' => $totals['discount'], 'vat_fils' => $totals['vat'],
    'total_fils' => $totals['total'], 'tax_enabled' => true, 'tax_rate_bp' => 1000, 'tax_base' => 'value_add',
];
$use_real = $stamp !== null && $stamp['enabled'];

render_app_start($account, '/settings.php', 'Invoice preview');
?>
<div class="invoice-toolbar no-print">
  <h1 class="page-title"><?= bilingual('معاينة الفاتورة', 'Invoice preview') ?></h1>
  <span>
    <a class="button button-outline button-small" href="/settings.php#shop-stamp"><?= bilingual('العودة إلى الإعدادات', 'Back to settings') ?></a>
    <button type="button" class="button button-primary button-small" data-action="print-preview"><?= icon('printer') ?><?= bilingual('معاينة الطباعة', 'Print preview') ?></button>
  </span>
</div>
<p class="msg invoice-preview-flag" data-tone="info"><?= bilingual('معاينة — ليست فاتورة حقيقية. البنود والمبالغ أمثلة، وبيانات المحل هي الحالية.', 'Preview - not a real invoice. Items and amounts are examples; the shop details are the current ones.') ?>
  <?= $use_real ? bilingual('الختم: ختم المحل المفعّل.', 'Stamp: the shop\'s enabled stamp.') : bilingual('الختم: نموذج تجريبي باسم المحل، لا يظهر في الفواتير الحقيقية.', 'Stamp: a sample with the shop\'s name; it never appears on real invoices.') ?></p>
<?php render_invoice_sheet($sale, $lines, ['logo_url' => $logo['url'] ?? null, 'stamp' => $use_real ? 'real' : 'sample',
    'stamp_url' => $use_real ? $stamp['url'] : null, 'sample_name' => tx($shop['name_ar'], $shop['name_en'] !== '' ? $shop['name_en'] : $shop['name_ar'])]); ?>
<script>document.querySelector("[data-action=print-preview]").addEventListener("click", function () { window.print(); });</script>
<?php
render_app_end();
