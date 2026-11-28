<?php
/*
 * Sales and invoice monitoring for the shop manager (capability 'reports', manager only). Read only.
 *
 * - Period (Bahrain time: today, this week from Sunday, this month, last month, this year, custom),
 *   branch, payment method, seller and invoice-number filters.
 * - Totals, discounts and VAT exactly as recorded on the invoices; gold sold from the sold lines;
 *   refunds completed in the period; invoices list with pages; CSV per section.
 * - Until the sales module records sales the page explains that, instead of showing zeros.
 * - Gross sales profit (src/sales_profit.php) only for accounts allowed to see purchase costs (the manager),
 *   checked on the server. Nothing here changes data.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/branch_scope.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/views/inventory_report_views.php';
require_once __DIR__ . '/../src/dashboard.php';
require_once __DIR__ . '/../src/sales_reports.php';
require_once __DIR__ . '/../src/views/report_download.php';
require_once __DIR__ . '/../src/sales_profit.php';

$account = require_capability_page('reports');
require_once __DIR__ . '/../src/subscription_billing.php';
$branch_comparison = plan_module_enabled((int) $account['shop_id'], 'branch_comparison');   // Plan module (server-side)
$shop_id = (int) $account['shop_id'];
$branches = list_shop_branches($shop_id);
$sellers = list_shop_sellers($shop_id);
$filters = read_sales_filters($_GET, $branches, $sellers);
$period = $filters['period'];
$report = build_sales_report($shop_id, $filters, $branches);
$summary = $report['summary'];
$invoices = list_sales_invoices($shop_id, $filters);
// Gross sales profit: computed and sent only to accounts allowed to see purchase costs (server-side check)
$can_profit = sales_profit_allowed($account);
$profit = $can_profit ? build_sales_profit($shop_id, $filters) : null;

const SALES_PERIOD_LABELS = [
    'today'      => ['اليوم', 'Today'],
    'this_week'  => ['هذا الأسبوع', 'This week'],
    'this_month' => ['هذا الشهر', 'This month'],
    'last_month' => ['الشهر الماضي', 'Last month'],
    'this_year'  => ['هذه السنة', 'This year'],
    'custom'     => ['فترة مخصصة', 'Custom range'],
];

const TAX_BASE_LABELS = [
    'value_add' => ['على المصنعية والرسوم', 'On making charges and fees'],
    'full'      => ['على كامل السعر', 'On the full price'],
];

function sales_money(int $fils): string
{
    return '<span class="ltr num">' . format_fils_as_bhd_display($fils) . '</span>';
}

function sales_option(string $value, bool $selected, string $label_ar, string $label_en): string
{
    return '<option value="' . escape_html($value) . '"' . ($selected ? ' selected' : '') . ' data-ar="' . escape_html($label_ar)
        . '" data-en="' . escape_html($label_en) . '">' . escape_html(tx($label_ar, $label_en)) . '</option>';
}

function payment_label(string $method): string
{
    return translated('pay.' . $method);
}

/** The current filters as query parameters (for links). */
function sales_query(array $filters, array $extra = []): array
{
    $query = ['period' => $filters['period']['key']];
    if ($filters['period']['key'] === 'custom') {
        $query += ['from' => $filters['period']['from_input'], 'to' => $filters['period']['to_input']];
    }
    foreach (['branch' => 'branch_id', 'payment' => 'payment', 'seller' => 'seller_id'] as $name => $key) {
        if ($filters[$key] !== null) {
            $query[$name] = $filters[$key];
        }
    }
    if ($filters['search'] !== '') {
        $query['q'] = $filters['search'];
    }
    return $query + $extra;
}

function sales_export_button(string $section, array $filters): string
{
    return '<a class="button button-ghost button-small no-print" href="' . escape_html('/sales-reports-export.php?' . http_build_query(sales_query($filters, ['section' => $section])))
        . '" download>' . icon('arrow-left-right') . bilingual('تصدير CSV', 'Export CSV') . '</a>';
}

$filters_active = $filters['branch_id'] !== null || $filters['payment'] !== null || $filters['seller_id'] !== null || $filters['search'] !== ''
    || $period['key'] !== DEFAULT_REPORT_PERIOD;
$money_unit = bilingual('د.ب', 'BHD', 'span', 'stat-card-unit');
// Main action: a real PDF file (report-pdf.php). Printing the page stays as a small secondary option.
$header_actions = report_download_button()
    . '<button type="button" class="button button-ghost button-small no-print" data-action="print-report">' . bilingual('طباعة الصفحة', 'Print page') . '</button>';
$shop = get_account_shop($account);

render_app_start($account, '/sales-reports.php', 'Sales reports');
render_page_header('المبيعات والفواتير', 'Sales & invoices', '', '', $header_actions);
?>
<h1 class="report-print-title"><?= bilingual('تقارير المبيعات والفواتير', 'Sales and invoice reports') ?>
  <?php if ($shop !== null): ?> · <?= bilingual_field($shop, 'name') ?><?php endif; ?></h1>

<form class="panel filter-bar report-filters no-print" id="sales-filters" method="get" action="/sales-reports.php" data-auto-filter>
  <label class="visually-hidden" for="sales-period" data-ar="الفترة" data-en="Period"><?= tx('الفترة', 'Period') ?></label>
  <select class="form-input form-input-small" id="sales-period" name="period" data-period>
    <?php foreach (SALES_PERIOD_LABELS as $key => [$label_ar, $label_en]): ?>
      <?= sales_option($key, $period['key'] === $key, $label_ar, $label_en) ?>
    <?php endforeach; ?>
  </select>
  <div class="filter-date" data-custom-dates>
    <label class="small-text muted-text" for="sales-from"><?= translated('common.from') ?></label>
    <input class="form-input form-input-small" id="sales-from" name="from" type="date" value="<?= escape_html($period['from_input']) ?>">
    <label class="small-text muted-text" for="sales-to"><?= translated('common.to') ?></label>
    <input class="form-input form-input-small" id="sales-to" name="to" type="date" value="<?= escape_html($period['to_input']) ?>">
  </div>
  <?= branch_scope_chip($branches, $filters['branch_id']) ?>
  <label class="visually-hidden" for="sales-payment" data-ar="طريقة الدفع" data-en="Payment method"><?= tx('طريقة الدفع', 'Payment method') ?></label>
  <select class="form-input form-input-small" id="sales-payment" name="payment">
    <?= sales_option('', $filters['payment'] === null, 'كل طرق الدفع', 'All payment methods') ?>
    <?php foreach (SALES_PAYMENT_METHODS as $method): ?>
      <?php $label = get_translations()['pay.' . $method]; ?>
      <?= sales_option($method, $filters['payment'] === $method, $label[0], $label[1]) ?>
    <?php endforeach; ?>
  </select>
  <label class="visually-hidden" for="sales-seller" data-ar="البائع" data-en="Seller"><?= tx('البائع', 'Seller') ?></label>
  <select class="form-input form-input-small" id="sales-seller" name="seller">
    <?= sales_option('', $filters['seller_id'] === null, 'كل البائعين', 'All sellers') ?>
    <?php foreach ($sellers as $seller): ?>
      <?= sales_option((string) $seller['id'], $filters['seller_id'] === (int) $seller['id'], $seller['display_name_ar'], $seller['display_name_en']) ?>
    <?php endforeach; ?>
  </select>
  <label class="visually-hidden" for="sales-q" data-ar="رقم الفاتورة" data-en="Invoice number"><?= tx('رقم الفاتورة', 'Invoice number') ?></label>
  <input class="form-input form-input-small" id="sales-q" name="q" type="search" maxlength="<?= INVOICE_SEARCH_MAX_LENGTH ?>" value="<?= escape_html($filters['search']) ?>"
         data-ar-placeholder="رقم الفاتورة" data-en-placeholder="Invoice number" placeholder="<?= tx('رقم الفاتورة', 'Invoice number') ?>">
  <button type="submit" class="button button-primary button-small" data-filter-submit><?= translated('common.filter') ?></button>
  <?php if ($filters_active): ?>
    <a class="button button-ghost button-small" href="/sales-reports.php" id="sales-clear"><?= icon('x') ?><?= bilingual('مسح الفلاتر', 'Clear filters') ?></a>
  <?php endif; ?>
</form>

<?php if ($period['custom_invalid']): ?>
  <div class="note section" role="status"><?= icon('info') ?><?= bilingual('للفترة المخصصة اختر تاريخ البداية وتاريخ النهاية. يُعرض "هذا الشهر" بدلًا منها.',
      'For a custom range, choose both a start and an end date. "This month" is shown instead.', 'div') ?></div>
<?php endif; ?>

<p class="report-scope small-text muted-text" id="sales-period-line">
  <strong><?= label_html(SALES_PERIOD_LABELS[$period['key']]) ?>:</strong>
  <span class="ltr num"><?= $period['start']->format('Y-m-d H:i') ?></span> –
  <span class="ltr num"><?= ($period['ends_now'] ? $period['end'] : $period['end']->modify('-1 second'))->format('Y-m-d H:i') ?></span>
  <?= bilingual('بتوقيت البحرين', 'Bahrain time') ?>
</p>

<?php if (!$report['has_sales']): ?>
  <div class="panel section" id="sales-not-recorded">
    <?php render_empty_state('receipt-text', 'لا توجد مبيعات مسجّلة في النظام بعد', 'No sales have been recorded yet',
        'تُسجَّل المبيعات والفواتير من شاشة البيع في الفروع. عندما تبدأ، تظهر هنا تلقائيًا كما سُجّلت، دون أي تقدير.',
        'Sales and invoices are recorded from the branches\' sales screen. Once they start, they appear here automatically, exactly as recorded, with no estimates.'); ?>
  </div>
<?php else: ?>

<!-- ---------- Summary (as recorded on the invoices) ---------- -->
<section class="dashboard-stats section" aria-label="<?= tx('الملخص', 'Summary') ?>" data-ar-title="الملخص" data-en-title="Summary">
  <?php
  render_stat_card('receipt-text', 'عدد الفواتير', 'Invoices', '<span class="ltr">' . $summary['invoices'] . '</span>',
      bilingual('متوسط الفاتورة:', 'Average invoice:') . ' ' . sales_money($summary['average_fils']), '', 'sales-invoices');
  render_stat_card('coins', 'إجمالي المبيعات', 'Total sales', sales_money($summary['total_fils']) . $money_unit,
      bilingual('شامل الضريبة وبعد الخصم، كما في الفواتير', 'Including VAT, after discounts, as invoiced'), '', 'sales-total');
  render_stat_card('scan-barcode', 'ضريبة القيمة المضافة', 'VAT', sales_money($summary['vat_fils']) . $money_unit,
      bilingual('كما سُجّلت في الفواتير', 'As recorded on the invoices'), '', 'sales-vat');
  render_stat_card('undo-2', 'الخصومات', 'Discounts given', sales_money($summary['discount_fils']) . $money_unit,
      bilingual('من قيمة البيع قبل الخصم:', 'Of the sale value before discounts:') . ' ' . sales_money($summary['subtotal_fils']), '', 'sales-discounts');
  render_stat_card('history', 'مبالغ مستردة في الفترة', 'Refunded in the period', sales_money($report['refunds']['refund_fils']) . $money_unit,
      '<span class="num">' . $report['refunds']['refunds'] . '</span> ' . bilingual('استرداد مكتمل', 'refunds completed'), '', 'sales-refunds');
  if ($profit !== null) {
      render_stat_card('trending-up', SALES_PROFIT_NAME[0], SALES_PROFIT_NAME[1], sales_money($profit['net']['profit_fils']) . $money_unit,
          bilingual('هامش الربح:', 'Margin:') . ' <span class="ltr num">' . format_profit_margin($profit['net']['margin_bp']) . ($profit['net']['margin_bp'] === null ? '' : '%') . '</span>'
          . ' · ' . bilingual('بدون الضريبة', 'without VAT'), $profit['net']['profit_fils'] < 0 ? 'warning' : '', 'sales-profit');
  }
  ?>
</section>

<details class="info-note section" id="sales-profit-note">
  <summary><?= icon('info') ?><?= bilingual('عن هذه الأرقام', 'About these numbers') ?></summary>
  <?php if ($profit !== null): ?>
    <?= bilingual(SALES_PROFIT_NAME[0] . ' = ' . SALES_PROFIT_DEFINITION[0] . ' ' . SALES_PROFIT_EXCLUDES[0],
        SALES_PROFIT_NAME[1] . ' = ' . SALES_PROFIT_DEFINITION[1] . ' ' . SALES_PROFIT_EXCLUDES[1], 'p') ?>
  <?php endif; ?>
  <?= bilingual(
    'المبالغ المستردة تخص الاستردادات المكتملة خلال الفترة، وقد تكون لفواتير من فترات سابقة.',
    'Refunds are those completed during the period and may belong to invoices from earlier periods.',
    'p') ?>
</details>

<?php if ($profit !== null): ?>
<!-- ---------- Gross sales profit (manager only: purchase costs) ---------- -->
<section class="panel dashboard-panel report-section section" id="sales-profit-section">
  <div class="section-title-row">
    <?= bilingual(SALES_PROFIT_NAME[0], SALES_PROFIT_NAME[1], 'h2', 'section-title') ?>
    <?= sales_export_button('profit', $filters) ?>
  </div>
  <p class="small-text muted-text"><?= bilingual(SALES_PROFIT_DEFINITION[0], SALES_PROFIT_DEFINITION[1]) ?>
    <strong><?= bilingual(SALES_PROFIT_EXCLUDES[0], SALES_PROFIT_EXCLUDES[1]) ?></strong></p>
  <div class="table-wrapper report-table-fit">
    <table class="data-table" id="table-sales-profit">
      <thead><tr>
        <th scope="col"><?= bilingual('البند', 'Item') ?></th><th scope="col"><?= bilingual('القطع', 'Items') ?></th>
        <th scope="col"><?= bilingual('الإيراد بدون الضريبة (د.ب)', 'Revenue without VAT (BHD)') ?></th>
        <th scope="col"><?= bilingual('تكلفة الشراء (د.ب)', 'Purchase cost (BHD)') ?></th>
        <th scope="col"><?= bilingual('الربح (د.ب)', 'Profit (BHD)') ?></th>
      </tr></thead>
      <tbody>
        <tr><th scope="row"><?= bilingual('مبيعات الفترة', 'Sales in the period') ?></th><td class="num"><?= $profit['sales']['lines'] ?></td>
          <td><?= sales_money($profit['sales']['revenue_fils']) ?></td><td><?= sales_money($profit['sales']['cost_fils']) ?></td><td><?= sales_money($profit['sales']['profit_fils']) ?></td></tr>
        <tr><th scope="row"><?= bilingual('عكس المرتجعات المكتملة في الفترة', 'Refunds completed in the period (reversed)') ?></th><td class="num"><?= $profit['refunds']['lines'] ?></td>
          <td><?= sales_money(-$profit['refunds']['revenue_fils']) ?></td><td><?= sales_money(-$profit['refunds']['cost_fils']) ?></td><td><?= sales_money(-$profit['refunds']['profit_fils']) ?></td></tr>
      </tbody>
      <tfoot>
        <tr><th scope="row"><?= bilingual(SALES_PROFIT_NAME[0], SALES_PROFIT_NAME[1]) ?></th><td></td>
          <td><?= sales_money($profit['net']['revenue_fils']) ?></td><td><?= sales_money($profit['net']['cost_fils']) ?></td><td><strong><?= sales_money($profit['net']['profit_fils']) ?></strong></td></tr>
      </tfoot>
    </table>
  </div>
  <?php if (($exclusion = sales_profit_exclusion_text($profit)) !== null): ?>
    <div class="note" id="sales-profit-excluded" role="status"><?= icon('info') ?><?= bilingual($exclusion[0], $exclusion[1], 'div') ?></div>
  <?php endif; ?>
  <?php if ($branch_comparison && $filters['branch_id'] === null && count($branches) > 1): ?>
    <details class="report-details report-table"><summary><?= bilingual('الربح حسب الفرع', 'Profit by branch') ?></summary>
    <div class="table-wrapper">
      <table class="data-table" id="table-sales-profit-branch">
        <thead><tr><th scope="col"><?= translated('common.branch') ?></th>
          <th scope="col"><?= bilingual('الإيراد بدون الضريبة (د.ب)', 'Revenue without VAT (BHD)') ?></th>
          <th scope="col"><?= bilingual('تكلفة الشراء (د.ب)', 'Purchase cost (BHD)') ?></th><th scope="col"><?= bilingual('الربح (د.ب)', 'Profit (BHD)') ?></th></tr></thead>
        <tbody>
          <?php foreach ($branches as $branch): ?>
            <?php $row = $profit['by_branch'][(int) $branch['id']] ?? ['revenue_fils' => 0, 'cost_fils' => 0, 'profit_fils' => 0]; ?>
            <tr><th scope="row"><?= bilingual_field($branch, 'name') ?></th><td><?= sales_money($row['revenue_fils']) ?></td>
              <td><?= sales_money($row['cost_fils']) ?></td><td><?= sales_money($row['profit_fils']) ?></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    </details>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($summary['invoices'] === 0): ?>
  <div class="panel section" id="sales-empty">
    <?php render_empty_state('receipt-text', 'لا توجد فواتير في هذه الفترة', 'No invoices in this period', 'جرّب فترة أخرى أو امسح الفلاتر.', 'Try another period or clear the filters.'); ?>
  </div>
<?php else: ?>

<?php if ($branch_comparison): ?>
<!-- ---------- By branch ---------- -->
<section class="panel dashboard-panel report-section section" id="sales-branch-section">
  <div class="section-title-row">
    <?= bilingual('المبيعات حسب الفرع', 'Sales by branch', 'h2', 'section-title') ?>
    <?= sales_export_button('branch', $filters) ?>
  </div>
  <?php
  render_bar_chart('chart-sales-branch', 'إجمالي المبيعات حسب الفرع (د.ب)', 'Total sales by branch (BHD)', array_map(fn ($row) => [
      'label' => bilingual_field($row['branch'], 'name'), 'value' => $row['total_fils'],
      'value_html' => sales_money($row['total_fils']),
      'tooltip' => tx($row['branch']['name_ar'], $row['branch']['name_en']) . ': ' . $row['invoices'] . ' · ' . format_fils_as_bhd_display($row['total_fils']) . ' ' . tx('د.ب', 'BHD'),
  ], array_values($report['by_branch'])));
  ?>
  <details class="report-details report-table"><summary><?= bilingual('عرض البيانات', 'Show the data') ?></summary>
  <div class="table-wrapper">
    <table class="data-table" id="table-sales-branch">
      <thead><tr>
        <th scope="col"><?= translated('common.branch') ?></th><th scope="col"><?= bilingual('الفواتير', 'Invoices') ?></th>
        <th scope="col"><?= bilingual('الإجمالي (د.ب)', 'Total (BHD)') ?></th><th scope="col"><?= bilingual('الضريبة (د.ب)', 'VAT (BHD)') ?></th>
        <th scope="col"><?= bilingual('الخصومات (د.ب)', 'Discounts (BHD)') ?></th>
      </tr></thead>
      <tbody>
        <?php foreach ($report['by_branch'] as $row): ?>
          <tr><th scope="row"><?= bilingual_field($row['branch'], 'name') ?></th><td class="num"><?= $row['invoices'] ?></td>
            <td><?= sales_money($row['total_fils']) ?></td><td><?= sales_money($row['vat_fils']) ?></td><td><?= sales_money($row['discount_fils']) ?></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  </details>
</section>
<?php endif; ?>

<div class="report-grid section">
  <!-- ---------- Payment methods ---------- -->
  <section class="panel dashboard-panel report-section" id="sales-payment-section">
    <div class="section-title-row"><?= bilingual('طرق الدفع', 'Payment methods', 'h2', 'section-title') ?></div>
    <?php
    render_bar_chart('chart-sales-payment', 'المبيعات حسب طريقة الدفع (د.ب)', 'Sales by payment method (BHD)', array_map(fn ($method, $row) => [
        'label' => payment_label($method), 'value' => $row['total_fils'], 'value_html' => sales_money($row['total_fils']),
        'tooltip' => tx(...(get_translations()['pay.' . $method] ?? [$method, $method])) . ': ' . $row['invoices'] . ' ' . tx('فاتورة', 'invoices') . ' · ' . format_fils_as_bhd_display($row['total_fils']) . ' ' . tx('د.ب', 'BHD'),
    ], array_keys($report['by_payment']), array_values($report['by_payment'])));
    ?>
    <details class="report-details report-table"><summary><?= bilingual('عرض البيانات', 'Show the data') ?></summary>
    <div class="table-wrapper">
      <table class="data-table" id="table-sales-payment">
        <thead><tr><th scope="col"><?= bilingual('الطريقة', 'Method') ?></th><th scope="col"><?= bilingual('الفواتير', 'Invoices') ?></th>
          <th scope="col"><?= bilingual('الإجمالي (د.ب)', 'Total (BHD)') ?></th><th scope="col"><?= label_html(REPORT_COLUMNS['share']) ?></th></tr></thead>
        <tbody>
          <?php foreach ($report['by_payment'] as $method => $row): ?>
            <tr><th scope="row"><?= payment_label($method) ?></th><td class="num"><?= $row['invoices'] ?></td><td><?= sales_money($row['total_fils']) ?></td>
              <td class="num ltr"><?= share_text($row['total_fils'], $summary['total_fils']) ?>%</td></tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    </details>
  </section>

  <!-- ---------- Gold sold ---------- -->
  <section class="panel dashboard-panel report-section" id="sales-karat-section">
    <div class="section-title-row"><?= bilingual('الذهب المباع حسب العيار', 'Gold sold by karat', 'h2', 'section-title') ?></div>
    <?php
    render_bar_chart('chart-sales-karat', 'الوزن المباع حسب العيار (غ)', 'Weight sold by karat (g)', array_map(fn ($karat, $row) => [
        'label' => '<span class="num">' . $karat . 'K</span>', 'value' => $row['weight_mg'],
        'value_html' => '<span class="ltr num">' . format_mg_as_grams($row['weight_mg']) . '</span> ' . bilingual('غ', 'g'),
        'tooltip' => $karat . 'K: ' . $row['lines'] . ' ' . tx('قطعة', 'items') . ' · ' . format_mg_as_grams($row['weight_mg']) . ' ' . tx('غ', 'g') . ' · ' . format_fils_as_bhd_display($row['gold_fils']) . ' ' . tx('د.ب', 'BHD'),
    ], array_keys($report['by_karat']), array_values($report['by_karat'])));
    ?>
    <details class="report-details report-table"><summary><?= bilingual('عرض البيانات', 'Show the data') ?></summary>
    <div class="table-wrapper">
      <table class="data-table" id="table-sales-karat">
        <thead><tr><th scope="col"><?= label_html(REPORT_COLUMNS['karat']) ?></th><th scope="col"><?= bilingual('القطع', 'Items') ?></th>
          <th scope="col"><?= label_html(REPORT_COLUMNS['weight']) ?></th><th scope="col"><?= bilingual('قيمة الذهب (د.ب)', 'Gold value (BHD)') ?></th></tr></thead>
        <tbody>
          <?php foreach ($report['by_karat'] as $karat => $row): ?>
            <tr><th scope="row" class="num"><?= $karat ?>K</th><td class="num"><?= $row['lines'] ?></td>
              <td class="num ltr"><?= format_mg_as_grams($row['weight_mg']) ?></td><td><?= sales_money($row['gold_fils']) ?></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    </details>
  </section>
</div>

<!-- ---------- VAT (full width) ---------- -->
<section class="panel dashboard-panel report-section section" id="sales-vat-section">
  <div class="section-title-row">
    <?= bilingual('ضريبة القيمة المضافة حسب القاعدة', 'VAT by tax rule', 'h2', 'section-title') ?>
    <?= sales_export_button('vat', $filters) ?>
  </div>
  <div class="table-wrapper report-table-fit">
    <table class="data-table" id="table-sales-vat">
      <thead><tr>
        <th scope="col"><?= bilingual('القاعدة', 'Rule') ?></th><th scope="col"><?= bilingual('الفواتير', 'Invoices') ?></th>
        <th scope="col"><?= bilingual('الخاضع للضريبة (د.ب)', 'Taxable (BHD)') ?></th><th scope="col"><?= bilingual('الضريبة (د.ب)', 'VAT (BHD)') ?></th>
      </tr></thead>
      <tbody>
        <?php foreach ($report['vat'] as $row): ?>
          <tr>
            <th scope="row"><?= $row['tax_enabled'] ? format_percent((int) $row['tax_rate_bp']) . ' · ' . label_html(TAX_BASE_LABELS[$row['tax_base']] ?? [$row['tax_base'], $row['tax_base']])
                : bilingual('بدون ضريبة', 'No VAT') ?></th>
            <td class="num"><?= $row['invoices'] ?></td><td><?= sales_money($row['taxable_fils']) ?></td><td><?= sales_money($row['vat_fils']) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>

<!-- ---------- Sellers (full width) ---------- -->
<section class="panel dashboard-panel report-section section" id="sales-seller-section">
  <?= bilingual('المبيعات حسب البائع', 'Sales by seller', 'h2', 'section-title') ?>
  <div class="table-wrapper report-table-fit">
    <table class="data-table" id="table-sales-seller">
      <thead><tr><th scope="col"><?= bilingual('البائع', 'Seller') ?></th><th scope="col"><?= bilingual('الفواتير', 'Invoices') ?></th>
        <th scope="col"><?= bilingual('الإجمالي (د.ب)', 'Total (BHD)') ?></th><th scope="col"><?= bilingual('الخصومات (د.ب)', 'Discounts (BHD)') ?></th></tr></thead>
      <tbody>
        <?php foreach ($report['by_seller'] as $row): ?>
          <tr><th scope="row"><?= bilingual_field($row, 'seller_name') ?></th><td class="num"><?= $row['invoices'] ?></td>
            <td><?= sales_money($row['total_fils']) ?></td><td><?= sales_money($row['discount_fils']) ?></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>

<!-- ---------- Over time ---------- -->
<section class="panel dashboard-panel report-section section" id="sales-timeline-section">
  <div class="section-title-row">
    <?= $period['granularity'] === 'day' ? bilingual('المبيعات حسب اليوم', 'Sales per day', 'h2', 'section-title') : bilingual('المبيعات حسب الشهر', 'Sales per month', 'h2', 'section-title') ?>
    <?= sales_export_button('timeline', $filters) ?>
  </div>
  <?php
  render_value_columns('chart-sales-timeline', 'إجمالي المبيعات (د.ب)', 'Total sales (BHD)', array_map(fn ($bucket, $row) => [
      (string) $bucket, $row['total_fils'], format_fils_as_bhd_display($row['total_fils']),
      $bucket . ': ' . format_fils_as_bhd_display($row['total_fils']) . ' ' . tx('د.ب', 'BHD') . ' · ' . $row['invoices'] . ' ' . tx('فاتورة', 'invoices'),
  ], array_keys($report['timeline']), array_values($report['timeline'])), 'د.ب', 'BHD');
  ?>
  <details class="report-details">
    <summary><?= bilingual('عرض البيانات', 'Show the data') ?></summary>
    <div class="table-wrapper">
      <table class="data-table" id="table-sales-timeline">
        <thead><tr><th scope="col"><?= $period['granularity'] === 'day' ? translated('common.date') : bilingual('الشهر', 'Month') ?></th>
          <th scope="col"><?= bilingual('الفواتير', 'Invoices') ?></th><th scope="col"><?= bilingual('الإجمالي (د.ب)', 'Total (BHD)') ?></th>
          <th scope="col"><?= bilingual('الضريبة (د.ب)', 'VAT (BHD)') ?></th></tr></thead>
        <tbody>
          <?php foreach ($report['timeline'] as $bucket => $row): ?>
            <tr><th scope="row" class="ltr num"><?= escape_html((string) $bucket) ?></th><td class="num"><?= $row['invoices'] ?></td>
              <td><?= sales_money($row['total_fils']) ?></td><td><?= sales_money($row['vat_fils']) ?></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </details>
</section>

<!-- ---------- Invoices ---------- -->
<section class="panel dashboard-panel report-section section" id="sales-invoices-section">
  <div class="section-title-row">
    <?= bilingual('الفواتير', 'Invoices', 'h2', 'section-title') ?>
    <?= sales_export_button('invoices', $filters) ?>
  </div>
  <div class="table-wrapper">
    <table class="data-table" id="table-sales-invoices">
      <thead><tr>
        <th scope="col"><?= bilingual('رقم الفاتورة', 'Invoice no.') ?></th><th scope="col"><?= bilingual('التاريخ والوقت', 'Date and time') ?></th>
        <th scope="col"><?= translated('common.branch') ?></th><th scope="col"><?= bilingual('البائع', 'Seller') ?></th>
        <th scope="col"><?= bilingual('الدفع', 'Payment') ?></th><th scope="col"><?= bilingual('القطع', 'Items') ?></th>
        <th scope="col"><?= bilingual('الخصم', 'Discount') ?></th><th scope="col"><?= bilingual('الضريبة', 'VAT') ?></th>
        <th scope="col"><?= bilingual('الإجمالي (د.ب)', 'Total (BHD)') ?></th>
      </tr></thead>
      <tbody>
        <?php foreach ($invoices['invoices'] as $invoice): ?>
          <tr data-invoice="<?= (int) $invoice['id'] ?>">
            <td><a class="code-text ltr" href="/invoice.php?id=<?= (int) $invoice['id'] ?>" data-drawer=".invoice-document" data-drawer-title="<?= escape_html($invoice['invoice_no']) ?>"><?= escape_html($invoice['invoice_no']) ?></a>
              <?php if ((int) $invoice['refunded_lines'] > 0): ?><span class="badge badge-neutral"><?= bilingual('فيها استرداد', 'Has a refund') ?></span><?php endif; ?></td>
            <td class="ltr num"><?= escape_html($invoice['sold_at']) ?></td>
            <td><?= bilingual_field($invoice, 'branch_name') ?></td><td><?= bilingual_field($invoice, 'seller_name') ?></td>
            <td><?= payment_label($invoice['payment_method']) ?></td><td class="num"><?= (int) $invoice['lines'] ?></td>
            <td><?= sales_money((int) $invoice['discount_fils']) ?></td><td><?= sales_money((int) $invoice['vat_fils']) ?></td>
            <td><?= sales_money((int) $invoice['total_fils']) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <div class="pagination">
    <span class="muted-text small-text"><?= bilingual('عدد الفواتير: ', 'Invoices: ') ?><span class="num" id="sales-invoice-total"><?= $invoices['total'] ?></span></span>
    <?php if ($invoices['page_count'] > 1): ?>
      <span class="pagination-links">
        <?php if ($invoices['page'] > 1): ?><a class="button button-outline button-small" rel="prev" href="<?= escape_html('/sales-reports.php?' . http_build_query(sales_query($filters, ['page' => $invoices['page'] - 1]))) ?>"><?= translated('common.previous') ?></a><?php endif; ?>
        <span class="small-text num" id="sales-invoice-page"><?= $invoices['page'] ?> / <?= $invoices['page_count'] ?></span>
        <?php if ($invoices['page'] < $invoices['page_count']): ?><a class="button button-outline button-small" rel="next" href="<?= escape_html('/sales-reports.php?' . http_build_query(sales_query($filters, ['page' => $invoices['page'] + 1]))) ?>"><?= translated('common.next') ?></a><?php endif; ?>
      </span>
    <?php endif; ?>
  </div>
</section>
<?php endif; ?>
<?php endif; ?>
<?php
$download_sections = [['summary', tx('ملخص المؤشرات', 'Key figures')], ['charts', tx('الرسوم البيانية', 'Charts')]];
if ($branch_comparison) {
    $download_sections[] = ['table:branch', tx('المبيعات حسب الفرع', 'Sales by branch')];
}
foreach ([['vat', 'ضريبة القيمة المضافة حسب القاعدة', 'VAT by tax rule'], ['payment', 'طرق الدفع', 'Payment methods'], ['karat', 'الذهب المباع حسب العيار', 'Gold sold by karat'],
          ['seller', 'المبيعات حسب البائع', 'Sales by seller'], ['timeline', 'المبيعات حسب الفترة', 'Sales over time']] as [$key, $ar, $en]) {
    $download_sections[] = ['table:' . $key, tx($ar, $en)];
}
if ($can_profit) {
    $download_sections[] = ['table:profit', tx(SALES_PROFIT_NAME[0], SALES_PROFIT_NAME[1])];
}
$download_sections[] = ['details', tx('تفاصيل الفواتير', 'Invoice details')];
render_report_download_dialog($account, 'sales', ['تقرير المبيعات والفواتير', 'Sales and invoices report'], branch_scope_chip($branches, $filters['branch_id']),
    label_html(SALES_PERIOD_LABELS[$period['key']]) . ' · <bdi dir="ltr" class="num">' . $period['start']->format('Y-m-d') . ' – '
    . ($period['ends_now'] ? $period['end'] : $period['end']->modify('-1 second'))->format('Y-m-d') . '</bdi>',
    $download_sections, array_diff_key(sales_query($filters), ['branch' => 1]));
render_app_end(['/assets/js/reports.js', '/assets/js/drawer.js', '/assets/js/list-filters.js', '/assets/js/chart-tip.js', '/assets/js/report-download.js']);
