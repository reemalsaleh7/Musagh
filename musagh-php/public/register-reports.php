<?php
/*
 * Register closing reports for the manager (capability 'register_review'; src/cash_register_reports.php). Read only.
 *
 * Period (today, this week, this month, last month, this year, custom) of business days, grouping (per shift, daily,
 * weekly, monthly) and the branch from the top bar (one branch or all). Cash, net sales and gross profit are kept in
 * separate figures; per-shift balances are never added up. CSV per table (register-reports-export.php), a real PDF
 * (report-pdf.php?report=registers) and a print layout.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/branch_scope.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/dashboard.php';
require_once __DIR__ . '/../src/views/report_download.php';
require_once __DIR__ . '/../src/views/inventory_report_views.php';
require_once __DIR__ . '/../src/cash_register_reports.php';

$manager = require_capability_page('register_review');
$shop_id = (int) $manager['shop_id'];
if (!register_schema_ready()) {
    render_app_start($manager, '/register-review.php', 'Register reports');
    render_page_header('تقارير إقفال الصناديق', 'Register closing reports');
    echo '<div class="panel">' . bilingual('الصناديق غير متاحة بعد في هذا النظام.', 'Cash registers are not available on this system yet.', 'p') . '</div>';
    render_app_end();
    exit;
}
$branches = list_shop_branches($shop_id);
$filters = register_report_filters($_GET, $branches);
$period = $filters['period'];
$with_profit = sales_profit_allowed($manager);
$report = register_report_build($shop_id, $filters, $with_profit);
$totals = $report['totals'];
$shop = get_account_shop($manager);
[$from_day, $to_day] = $report['days'];

function rr_money(int $fils): string
{
    return '<span class="ltr num">' . format_fils_as_bhd_display($fils) . '</span>';
}

function rr_option(string $value, bool $selected, array $label): string
{
    return '<option value="' . escape_html($value) . '"' . ($selected ? ' selected' : '') . ' data-ar="' . escape_html($label[0])
        . '" data-en="' . escape_html($label[1]) . '">' . escape_html(tx($label[0], $label[1])) . '</option>';
}

function rr_csv_button(string $section, array $filters): string
{
    return '<a class="button button-ghost button-small no-print" href="' . escape_html('/register-reports-export.php?' . http_build_query(register_report_query($filters, ['section' => $section])))
        . '" download>' . icon('arrow-left-right') . bilingual('تصدير CSV', 'Export CSV') . '</a>';
}

/** A table from the shared column list; per shift, the shift cell links to its statement. */
function rr_table(string $id, array $columns, array $rows, array $totals, bool $link_shift): void
{
    $cell = function (array $column, array $row, bool $foot) use ($link_shift): string {
        $value = register_report_cell($column[0], $row, $foot);
        $html = is_array($value) ? bilingual($value[0], $value[1]) : '<span class="ltr' . ($column[3] === 'num' ? ' num' : '') . '">' . escape_html($value) . '</span>';
        if ($column[0] === 'shift' && $link_shift && !$foot) {
            $html = '<a href="/register-review.php?session=' . (int) $row['shift']['id'] . '">' . $html . '</a>';
        }
        if (!$foot && in_array($column[0], ['difference_fils', 'shortage_fils', 'surplus_fils'], true) && $value !== '0.000') {
            $tone = $column[0] === 'surplus_fils' || ($column[0] === 'difference_fils' && ($row['difference_fils'] ?? 0) > 0) ? 'regm-surplus' : 'regm-shortage';
            $html = '<span class="regm-diff ' . $tone . '">' . $html . '</span>';
        }
        return $html;
    };
    ?>
    <div class="table-wrapper">
      <table class="data-table rr-table" id="<?= escape_html($id) ?>">
        <thead><tr>
          <?php foreach ($columns as $c): ?>
            <th scope="col"<?= $c[3] === 'num' ? ' class="num-col"' : '' ?>><?= bilingual($c[1], $c[2]) ?><?php if (str_ends_with($c[0], '_fils')): ?> <span class="rr-unit"><?= bilingual('د.ب', 'BHD') ?></span><?php endif; ?></th>
          <?php endforeach; ?>
        </tr></thead>
        <tbody>
          <?php foreach ($rows as $row): ?>
            <tr><?php foreach ($columns as $i => $c): ?><<?= $i === 0 ? 'th scope="row"' : 'td' ?><?= $c[3] === 'num' ? ' class="num-col"' : '' ?>><?= $cell($c, $row, false) ?></<?= $i === 0 ? 'th' : 'td' ?>><?php endforeach; ?></tr>
          <?php endforeach; ?>
        </tbody>
        <tfoot>
          <tr><?php foreach ($columns as $i => $c): ?><<?= $i === 0 ? 'th scope="row"' : 'td' ?><?= $c[3] === 'num' ? ' class="num-col"' : '' ?>><?= $cell($c, $totals, true) ?></<?= $i === 0 ? 'th' : 'td' ?>><?php endforeach; ?></tr>
        </tfoot>
      </table>
    </div>
    <?php
}

$scope_name = bilingual('جميع الفروع', 'All branches');
foreach ($branches as $branch) {
    if ((int) $branch['id'] === $filters['branch_id']) {
        $scope_name = bilingual_field($branch, 'name');
    }
}
$period_html = label_html(REPORT_PERIOD_LABELS[$period['key']] ?? [$period['key'], $period['key']]) . ' · <bdi dir="ltr" class="num">' . $from_day . ' – ' . $to_day . '</bdi>';
$actions = '<a class="button button-ghost no-print" href="/register-review.php">' . icon('chevron-left') . bilingual('الصناديق', 'Cash registers') . '</a>'
    . report_download_button()
    . '<button type="button" class="button button-ghost button-small no-print" data-action="print-report">' . icon('printer') . bilingual('طباعة', 'Print') . '</button>';

render_app_start($manager, '/register-review.php', 'Register reports');
render_page_header('تقارير إقفال الصناديق', 'Register closing reports', 'النقد وصافي المبيعات والربح لكل وردية وفترة.', 'Cash, net sales and profit per shift and period.', $actions);
?>
<h1 class="report-print-title"><?= bilingual('تقرير إقفال الصناديق', 'Register closing report') ?><?php if ($shop !== null): ?> · <?= bilingual_field($shop, 'name') ?><?php endif; ?></h1>
<p class="report-print-title small-text"><?= $scope_name ?> · <?= $period_html ?> · <?= bilingual(...REGISTER_REPORT_GROUP_LABELS[$filters['group']]) ?></p>

<form class="panel filter-bar report-filters no-print" id="rr-filters" method="get" action="/register-reports.php" data-auto-filter>
  <label class="visually-hidden" for="rr-group" data-ar="العرض" data-en="View"><?= tx('العرض', 'View') ?></label>
  <select class="form-input form-input-small" id="rr-group" name="group">
    <?php foreach (REGISTER_REPORT_GROUP_LABELS as $key => $label): ?><?= rr_option($key, $filters['group'] === $key, $label) ?><?php endforeach; ?>
  </select>
  <label class="visually-hidden" for="rr-period" data-ar="الفترة" data-en="Period"><?= tx('الفترة', 'Period') ?></label>
  <select class="form-input form-input-small" id="rr-period" name="period" data-period>
    <?php foreach (REPORT_PERIOD_LABELS as $key => $label): ?><?= rr_option($key, $period['key'] === $key, $label) ?><?php endforeach; ?>
  </select>
  <div class="filter-date" data-custom-dates>
    <label class="small-text muted-text" for="rr-from"><?= translated('common.from') ?></label>
    <input class="form-input form-input-small" id="rr-from" name="from" type="date" value="<?= escape_html($period['from_input']) ?>">
    <label class="small-text muted-text" for="rr-to"><?= translated('common.to') ?></label>
    <input class="form-input form-input-small" id="rr-to" name="to" type="date" value="<?= escape_html($period['to_input']) ?>">
  </div>
  <?= branch_scope_chip($branches, $filters['branch_id']) ?>
  <button type="submit" class="button button-primary button-small" data-filter-submit><?= translated('common.filter') ?></button>
</form>

<?php if ($period['custom_invalid']): ?>
  <div class="note section" role="status"><?= icon('info') ?><?= bilingual('للفترة المخصصة اختر تاريخ البداية وتاريخ النهاية. يُعرض "هذا الشهر" بدلًا منها.',
      'For a custom range, choose both a start and an end date. "This month" is shown instead.', 'div') ?></div>
<?php endif; ?>

<p class="report-scope small-text muted-text no-print" id="rr-period-line"><?= $period_html ?> · <?= bilingual('أيام العمل بتوقيت البحرين', 'business days, Bahrain time') ?></p>

<section class="dashboard-stats section" id="rr-summary" aria-label="<?= tx('الملخص', 'Summary') ?>">
  <?php
  render_stat_card('wallet', 'الورديات المقفلة', 'Closed shifts', '<span class="ltr">' . $totals['shifts'] . '</span>',
      '<span class="num">' . $totals['approved'] . '</span> ' . bilingual('معتمدة', 'approved') . ' · <span class="num">' . $totals['pending'] . '</span> ' . bilingual('بانتظار المراجعة', 'awaiting review')
      . ($totals['returned'] > 0 ? ' · <span class="num">' . $totals['returned'] . '</span> ' . bilingual('أُعيدت', 'returned') : ''), '', 'rr-shifts');
  render_stat_card('banknote', 'صافي النقد', 'Net cash', rr_money($totals['net_cash_fils']) . bilingual('د.ب', 'BHD', 'span', 'stat-card-unit'),
      bilingual('حركة النقد في الدرج، بدون أرصدة الافتتاح', 'Cash movement in the drawer, without opening balances'), '', 'rr-net-cash');
  render_stat_card('scale', 'فروق العدّ', 'Counting differences', rr_money($totals['difference_fils']) . bilingual('د.ب', 'BHD', 'span', 'stat-card-unit'),
      bilingual('عجز', 'Shortages') . ' ' . rr_money($totals['shortage_fils']) . ' · ' . bilingual('زيادة', 'Surpluses') . ' ' . rr_money($totals['surplus_fils']),
      $totals['shortage_fils'] > 0 ? 'warning' : '', 'rr-differences');
  render_stat_card('receipt-text', 'صافي المبيعات', 'Net sales', rr_money($totals['net_sales_fils']) . bilingual('د.ب', 'BHD', 'span', 'stat-card-unit'),
      bilingual('كل طرق الدفع بعد المرتجعات · ليس ربحًا', 'All payment methods after refunds · not profit'), '', 'rr-net-sales');
  if ($with_profit) {
      render_stat_card('trending-up', SALES_PROFIT_NAME[0], SALES_PROFIT_NAME[1], rr_money($totals['profit_fils']) . bilingual('د.ب', 'BHD', 'span', 'stat-card-unit'),
          bilingual('بدون الضريبة، بعد تكلفة الشراء', 'Without VAT, after purchase cost'), $totals['profit_fils'] < 0 ? 'warning' : '', 'rr-profit');
  }
  ?>
</section>

<?php if ($totals['shifts'] === 0): ?>
  <div class="panel section" id="rr-empty">
    <?php render_empty_state('wallet', 'لا توجد ورديات مقفلة في هذه الفترة', 'No closed shifts in this period', 'جرّب فترة أخرى أو فرعًا آخر.', 'Try another period or branch.'); ?>
  </div>
<?php else: ?>
<section class="panel dashboard-panel report-section section" id="rr-main">
  <div class="section-title-row">
    <h2 class="section-title"><?= $filters['group'] === 'shift' ? bilingual('الورديات', 'Shifts') : bilingual('حسب ' . ['day' => 'اليوم', 'week' => 'الأسبوع', 'month' => 'الشهر'][$filters['group']],
        'By ' . $filters['group']) ?> <span class="muted-text small-text">(<span class="num"><?= count($report['groups']) ?></span>)</span></h2>
    <?= rr_csv_button('main', $filters) ?>
  </div>
  <?php rr_table('rr-table-main', register_report_columns($filters['group'], $with_profit), $report['groups'], $totals, $filters['group'] === 'shift'); ?>
</section>

<?php if ($filters['branch_id'] === null && count($report['by_branch']) > 1): ?>
<section class="panel dashboard-panel report-section section" id="rr-branches">
  <div class="section-title-row">
    <?= bilingual('حسب الفرع', 'By branch', 'h2', 'section-title') ?>
    <?= rr_csv_button('branch', $filters) ?>
  </div>
  <?php rr_table('rr-table-branch', register_report_branch_columns($with_profit), array_values($report['by_branch']),
      $totals + ['branch_name_ar' => 'الإجمالي', 'branch_name_en' => 'Total'], false); ?>
</section>
<?php endif; ?>
<?php endif; ?>

<?php if ($report['open'] !== []): ?>
<div class="note section" id="rr-open-note" role="status"><?= icon('info') ?><div>
  <?= bilingual('صناديق مفتوحة في هذه الفترة لم تدخل في المجاميع لأنها لم تُقفل بعد:', 'Registers of this period still open, not in the totals because they are not closed yet:') ?>
  <?php foreach ($report['open'] as $i => $row): ?><?= $i > 0 ? '، ' : ' ' ?><a href="/register-review.php?session=<?= (int) $row['id'] ?>"><?= bilingual($row['branch_name_ar'], $row['branch_name_en'] ?: $row['branch_name_ar']) ?> <bdi class="num"><?= escape_html($row['business_date']) ?></bdi></a><?php endforeach; ?>
</div></div>
<?php endif; ?>
<?php if ($report['outside']['invoices'] > 0): ?>
<div class="note section" id="rr-outside-note" role="status"><?= icon('info') ?><div>
  <?= bilingual('فواتير في هذه الفترة سُجّلت خارج أي وردية صندوق ولا تدخل هنا:', 'Invoices of this period recorded outside any register shift, not included here:') ?>
  <span class="num"><?= $report['outside']['invoices'] ?></span> · <?= rr_money($report['outside']['total_fils']) ?> <?= bilingual('د.ب', 'BHD') ?>.
  <a href="/sales-reports.php"><?= bilingual('تقرير المبيعات', 'Sales report') ?></a>
</div></div>
<?php endif; ?>

<details class="info-note section" id="rr-notes" open>
  <summary><?= icon('info') ?><?= bilingual('كيف تُحسب هذه الأرقام', 'How these numbers are calculated') ?></summary>
  <ul class="rr-notes">
    <?php foreach (REGISTER_REPORT_NOTES as [$ar, $en]): ?><li><?= bilingual($ar, $en) ?></li><?php endforeach; ?>
    <?php if ($with_profit): ?><li><?= bilingual(SALES_PROFIT_NAME[0] . ' = ' . SALES_PROFIT_DEFINITION[0] . ' ' . SALES_PROFIT_EXCLUDES[0], SALES_PROFIT_NAME[1] . ' = ' . SALES_PROFIT_DEFINITION[1] . ' ' . SALES_PROFIT_EXCLUDES[1]) ?></li><?php endif; ?>
    <?php if ($with_profit && $totals['excluded_lines'] > 0): ?><li id="rr-excluded"><?= bilingual('سطور بلا تكلفة شراء موثوقة لم تدخل في الربح:', 'Lines without a reliable purchase cost left out of the profit:') ?> <span class="num"><?= $totals['excluded_lines'] ?></span></li><?php endif; ?>
  </ul>
</details>
<p class="reg-print-foot report-print-title small-text"><?= bilingual('طُبع من مَصاغ', 'Printed from Musagh') ?> · <bdi dir="ltr"><?= (new DateTimeImmutable('now', report_timezone()))->format('Y-m-d H:i') ?></bdi></p>
<?php
$download_sections = [['summary', tx('ملخص المؤشرات', 'Key figures')], ['table:main', tx('الجدول الرئيسي', 'Main table')]];
if ($filters['branch_id'] === null && count($branches) > 1) {
    $download_sections[] = ['table:branch', tx('حسب الفرع', 'By branch')];
}
if ($filters['group'] !== 'shift') {
    $download_sections[] = ['details', tx('تفاصيل الورديات', 'Shift details')];
}
render_report_download_dialog($manager, 'registers', ['تقرير إقفال الصناديق', 'Register closing report'], branch_scope_chip($branches, $filters['branch_id']),
    $period_html, $download_sections, register_report_query($filters));
render_app_end(['/assets/js/reports.js', '/assets/js/list-filters.js', '/assets/js/report-download.js']);
