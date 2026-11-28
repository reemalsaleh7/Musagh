<?php
/*
 * Shop manager dashboard (FR24), one calm page:
 *   top      short title, branch scope (from the top bar, src/branch_scope.php), period, active filters + "Clear filters",
 *            a small actions menu (quick entry / import) and one line for the gold price
 *   key row  net sales (period) · invoices (period) · items available (now) · requests waiting (now)
 *   main     sales trend (net / gross / refunds; a day opens its invoices) + "Needs action"
 *   next     branch comparison (a branch applies it to the dashboard) + stock by karat (items / weight; opens inventory)
 *   bottom   latest 5 sales with "View all"; recent activity folded
 * Every number is read from the shop's own rows (manager only, capability 'overview'); nothing is estimated except the
 * raw gold value, which says so. Every chart also has "Show the data as a table". Read only.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/views/gold_rate_panel.php';
require_once __DIR__ . '/../src/views/activity_views.php';
require_once __DIR__ . '/../src/dashboard.php';
require_once __DIR__ . '/../src/activity_log.php';

$account = require_capability_page('overview');
$shop_id = (int) $account['shop_id'];
$can_view_cost = account_can($account, 'view_cost');

$branches = list_shop_branches($shop_id);
$branch_id = read_dashboard_branch_filter($branches, $_GET['branch'] ?? '');   // the scope (src/branch_scope.php)
$period = resolve_report_period($_GET);
$dashboard = build_dashboard($shop_id, $branch_id, $period);
$recent_activity = list_recent_activity($shop_id, $branch_id, DASHBOARD_RECENT_ACTIVITY);
$trend = get_sales_trend($shop_id, $branch_id, $period);
$comparison = $branch_id === null && count($branches) > 1 ? get_branch_sales_comparison($shop_id, $branches, $period) : [];

/* ---------- Small formatting helpers for this page ---------- */

function money_html(int $fils): string
{
    return '<span class="ltr">' . format_fils_as_bhd_display($fils) . '</span>' . bilingual('د.ب', 'BHD', 'span', 'stat-card-unit');
}

function weight_html(int $mg): string
{
    return '<span class="ltr">' . format_mg_as_grams($mg) . '</span>' . bilingual('غ', 'g', 'span', 'stat-card-unit');
}

function dashboard_option(string $value, bool $selected, string $label_ar, string $label_en): string
{
    return '<option value="' . escape_html($value) . '"' . ($selected ? ' selected' : '') . ' data-ar="' . escape_html($label_ar)
        . '" data-en="' . escape_html($label_en) . '">' . escape_html(tx($label_ar, $label_en)) . '</option>';
}

/** The period part of a query (period, and the dates of a custom range). */
function period_query(array $period): array
{
    $query = ['period' => $period['key']];
    if ($period['key'] === 'custom') {
        $query += ['from' => $period['from_input'], 'to' => $period['to_input']];
    }
    return $query;
}

/** Link to the sales reports with the same period and branch. */
function sales_reports_link(array $period, ?int $branch_id): string
{
    $query = period_query($period);
    if ($branch_id !== null) {
        $query['branch'] = $branch_id;
    }
    return '/sales-reports.php?' . http_build_query($query);
}

/** "<number> <words>" for hint lines, e.g. 3 in transit. */
function count_html(int $count, string $words_ar, string $words_en): string
{
    return '<span class="num">' . $count . '</span> ' . bilingual($words_ar, $words_en);
}

/** A compact figure (same value / hint markup as the stat cards, so every figure keeps its id). */
function render_mini_stat(string $id, string $label_ar, string $label_en, string $value_html, string $hint_html = '', string $tone = ''): void
{
    echo '<div class="mini-stat" id="' . escape_html($id) . '">' . bilingual($label_ar, $label_en, 'div', 'mini-stat-label')
        . '<div class="stat-card-value num">' . $value_html . '</div>'
        . ($hint_html === '' ? '' : '<div class="stat-card-hint' . ($tone === '' ? '' : ' stat-card-hint-' . escape_html($tone)) . '">' . $hint_html . '</div>')
        . '</div>';
}

/** A key number: label, a short scope tag (period / now), value, hint; $extra = folded details under it. */
function render_kpi(string $id, string $label_ar, string $label_en, array $tag, string $value_html, string $hint_html, string $tone = '', string $extra = ''): void
{
    echo '<div class="panel kpi-card" id="' . escape_html($id) . '">'
        . '<div class="kpi-head">' . bilingual($label_ar, $label_en, 'div', 'stat-label') . bilingual($tag[0], $tag[1], 'span', 'kpi-tag') . '</div>'
        . '<div class="stat-card-value num">' . $value_html . '</div>'
        . '<div class="stat-card-hint' . ($tone === '' ? '' : ' stat-card-hint-' . escape_html($tone)) . '">' . $hint_html . '</div>'
        . $extra . '</div>';
}

$inventory = $dashboard['inventory'];
$gold_value = $dashboard['gold_value'];
$sales = $dashboard['sales'];
$period_sales = $dashboard['period_sales'];
$pending = $dashboard['pending'];
$counts = $dashboard['counts'];
$selected_branch = null;
foreach ($branches as $branch) {
    if ((int) $branch['id'] === $branch_id) {
        $selected_branch = $branch;
    }
}
$scope_name = $selected_branch === null ? translated('common.allBranches') : bilingual_field($selected_branch, 'name');
$period_label = REPORT_PERIOD_LABELS[$period['key']];
$waiting = $pending['discounts'] + $pending['returns'] + $pending['transfer_issues'] + $pending['inspection'];
$is_default_period = $period['key'] === DEFAULT_REPORT_PERIOD;
$gold_info = describe_gold_rate(get_latest_gold_rate(), get_shop_rate_max_age_hours($shop_id));

/* ---------- Header: period, actions menu ---------- */

ob_start(); ?>
  <form class="dashboard-filter" method="get" action="/overview.php" id="dashboard-filter">
    <label class="visually-hidden" for="dashboard-period" data-ar="الفترة" data-en="Period"><?= tx('الفترة', 'Period') ?></label>
    <select class="form-input form-input-small" id="dashboard-period" name="period">
      <?php foreach (REPORT_PERIOD_LABELS as $key => [$label_ar, $label_en]): ?>
        <?= dashboard_option($key, $period['key'] === $key, $label_ar, $label_en) ?>
      <?php endforeach; ?>
    </select>
    <span class="filter-date" id="dashboard-dates">
      <label class="small-text muted-text" for="dashboard-from"><?= translated('common.from') ?></label>
      <input class="form-input form-input-small" id="dashboard-from" name="from" type="date" value="<?= escape_html($period['from_input']) ?>">
      <label class="small-text muted-text" for="dashboard-to"><?= translated('common.to') ?></label>
      <input class="form-input form-input-small" id="dashboard-to" name="to" type="date" value="<?= escape_html($period['to_input']) ?>">
    </span>
    <button type="submit" class="button button-outline button-small" id="dashboard-filter-submit"><?= bilingual('عرض', 'Show') ?></button>
  </form>
  <details class="actions-menu" id="dashboard-actions">
    <summary class="button button-outline button-small"><?= icon('plus') ?><?= bilingual('إضافة مخزون', 'Add stock') ?></summary>
    <div class="actions-menu-panel panel">
      <a class="actions-menu-item" href="/inventory-new.php"><?= icon('plus') ?><?= bilingual('إدخال سريع', 'Quick entry') ?></a>
      <a class="actions-menu-item" href="/inventory-import.php"><?= icon('arrow-left-right') ?><?= bilingual('استيراد', 'Import') ?></a>
    </div>
  </details>
<?php
$header_actions = (string) ob_get_clean();

render_app_start($account, '/overview.php', 'Overview');
render_page_header('لوحة المدير', 'Manager dashboard', '', '', $header_actions);
?>

<!-- ---------- Scope, active filters, gold price line ---------- -->
<div class="dash-strip section">
  <div class="dash-filters" role="group" aria-label="<?= escape_html(tx('الفلاتر النشطة', 'Active filters')) ?>">
    <span class="dash-scope" id="dashboard-scope"><?= $scope_name ?> · <?= bilingual($period_label[0], $period_label[1]) ?></span>
    <?php if ($branch_id !== null): ?>
      <a class="filter-chip" href="/overview.php?<?= escape_html(http_build_query(['branch' => 'all'] + period_query($period))) ?>"
         aria-label="<?= escape_html(tx('إزالة فلتر الفرع', 'Remove the branch filter')) ?>"><?= bilingual('الفرع: ', 'Branch: ') ?><?= bilingual_field($selected_branch, 'name') ?> <span aria-hidden="true">×</span></a>
    <?php endif; ?>
    <?php if (!$is_default_period): ?>
      <a class="filter-chip" href="/overview.php?period=<?= DEFAULT_REPORT_PERIOD ?>"
         aria-label="<?= escape_html(tx('إزالة فلتر الفترة', 'Remove the period filter')) ?>"><?= bilingual('الفترة: ' . $period_label[0], 'Period: ' . $period_label[1]) ?> <span aria-hidden="true">×</span></a>
    <?php endif; ?>
    <?php if ($branch_id !== null || !$is_default_period): ?>
      <a class="button button-ghost button-small" id="dashboard-clear" href="/overview.php?branch=all&amp;period=<?= DEFAULT_REPORT_PERIOD ?>"><?= icon('x') ?><?= bilingual('مسح الفلاتر', 'Clear filters') ?></a>
    <?php endif; ?>
  </div>
  <p class="gold-line" id="dashboard-gold-strip">
    <?= icon('trending-up') ?>
    <?php if ($gold_info['rate'] === null): ?>
      <span class="msg" data-tone="warning"><?= bilingual('لا يتوفر سعر ذهب حقيقي بعد.', 'No real gold price is available yet.') ?></span>
    <?php else: ?>
      <span><?= bilingual('الذهب', 'Gold') ?>
        <?php foreach ([24, 21] as $karat): ?>
          <?php // One isolated left-to-right unit per karat ("24K 44.124"): without it the Arabic line merges the pairs and puts each price beside the wrong karat ?>
          <bdi dir="ltr" class="nowrap gold-line-pair"><span class="gold-line-karat"><?= $karat ?>K</span> <span class="num"><?= format_fils_as_bhd_display((int) $gold_info['rate']['display_fils_per_gram'][(string) $karat]) ?></span></bdi>
        <?php endforeach; ?>
        <?= bilingual('د.ب/غ', 'BHD/g') ?></span>
      <span class="muted-text"><?= bilingual('آخر تحديث', 'Updated') ?> <?= format_date_time($gold_info['rate']['fetched_at']) ?></span>
      <?php if ($gold_info['status'] !== 'fresh'): ?>
        <span class="msg" data-tone="warning"><?= bilingual('السعر قديم: لا يُستخدم للبيع حتى يتحدّث.', 'Out of date: not used for sales until refreshed.') ?></span>
      <?php endif; ?>
    <?php endif; ?>
    <a href="/gold-prices.php"><?= bilingual('الأسعار', 'Prices') ?></a>
  </p>
</div>

<?php if ($branches === []): ?>
  <div class="panel section">
    <?php render_empty_state('building-2', 'لا توجد فروع بعد', 'No branches yet',
        'أضف أول فرع وحسابه من صفحة الفروع والصلاحيات لتبدأ بتسجيل المخزون.',
        'Add your first branch and its account on the Branches & Access page to start registering inventory.'); ?>
  </div>
<?php endif; ?>

<!-- ---------- Key numbers: period (sales) and now (stock, requests) ---------- -->
<section class="dash-kpis section" aria-label="<?= tx('الأرقام الرئيسية', 'Key numbers') ?>">
  <?php
  ob_start(); ?>
    <button type="button" class="kpi-more" data-open-dialog="kpi-net-dialog" aria-haspopup="dialog"><?= bilingual('التفاصيل', 'Details') ?></button>
  <?php
  $net_button = (string) ob_get_clean();
  ob_start(); ?>
    <dialog class="dialog kpi-dialog" id="kpi-net-dialog" aria-labelledby="kpi-net-title">
      <div class="dialog-header"><h2 id="kpi-net-title"><?= bilingual('تفاصيل صافي المبيعات', 'Net sales details') ?> · <?= bilingual($period_label[0], $period_label[1]) ?></h2></div>
      <div class="dialog-body">
      <div class="kpi-details-grid">
        <?php
        render_mini_stat('stat-gross-sales', 'إجمالي المبيعات', 'Gross sales', money_html($period_sales['gross_fils']), count_html($period_sales['invoices'], 'فاتورة', 'invoices'));
        render_mini_stat('stat-refunds', 'المبالغ المستردة', 'Completed refunds', money_html($period_sales['refund_fils']), count_html($period_sales['refunds'], 'استرداد مكتمل', 'completed refunds'));
        render_mini_stat('stat-sales-today', 'مبيعات اليوم', 'Sales today',
            $sales['today_count'] === 0 ? '<span class="ltr">0</span>' : money_html($sales['today_total_fils']),
            $sales['all_count'] === 0 ? bilingual('لا توجد مبيعات مسجلة بعد', 'No sales recorded yet')
                : count_html($sales['today_count'], 'فاتورة', 'invoices') . ' · ' . weight_html($sales['today_weight_mg']) . ' ' . bilingual('ذهب', 'gold'));
        ?>
      </div>
      <p class="muted-text small-text"><?= bilingual('الصافي = الإجمالي ناقص المبالغ المستردة المكتملة في الفترة (قد تخص فواتير أقدم).', 'Net = gross minus refunds completed in the period (they may belong to older invoices).') ?></p>
      </div>
      <div class="dialog-footer"><button type="button" class="button button-outline" data-close-dialog><?= bilingual('إغلاق', 'Close') ?></button></div>
    </dialog>
  <?php
  $net_dialog = (string) ob_get_clean();
  render_kpi('stat-net-sales', 'صافي مبيعات الفترة', 'Net sales in the period', ['الفترة', 'Period'], money_html($period_sales['net_fils']),
      bilingual($period_label[0], $period_label[1]), $period_sales['net_fils'] < 0 ? 'warning' : '', $net_button);
  render_kpi('stat-invoices', 'عدد الفواتير', 'Invoices', ['الفترة', 'Period'], '<span class="ltr">' . $period_sales['invoices'] . '</span>',
      bilingual($period_label[0], $period_label[1]));
  render_kpi('stat-items', 'القطع المتاحة', 'Items available', ['الآن', 'Now'], '<span class="ltr">' . $inventory['available_count'] . '</span>',
      count_html($inventory['in_transit_count'], 'في الطريق', 'in transit') . ' · ' . count_html($inventory['pending_inspection_count'], 'بانتظار الفحص', 'awaiting inspection'));
  render_kpi('stat-pending', 'الطلبات المنتظرة', 'Waiting requests', ['الآن', 'Now'], '<span class="ltr">' . $waiting . '</span>',
      count_html($pending['discounts'], 'خصم', 'discounts') . ' · ' . count_html($pending['returns'], 'إرجاع', 'returns') . ' · '
      . count_html($pending['transfers'], 'تحويل في الطريق', 'transfers in transit')
      . ($pending['transfer_issues'] > 0 ? ' · ' . count_html($pending['transfer_issues'], 'مشكلة تحويل', 'transfer issues') : '')
      . ($pending['inspection'] > 0 ? ' · ' . count_html($pending['inspection'], 'بانتظار الفحص', 'awaiting inspection') : '')
      . ' · <a class="small-link" href="/approvals.php">' . bilingual('مراجعة', 'Review') . '</a>', $waiting > 0 ? 'warning' : '');
  ?>
</section>
<?= $net_dialog ?>

<?php
// Data for the charts (assets/js/overview.js); the same numbers are in the tables under each chart
$chart_data = [
    'unit' => $trend['unit'],
    'points' => $trend['points'],
    'base' => '/sales-reports.php',
];
$trend_has_data = array_filter($trend['points'], fn ($p) => $p['gross'] !== 0 || $p['refunds'] !== 0) !== [];
?>
<!-- ---------- Needs action (now) ---------- -->
<section class="panel todo-strip section" id="dashboard-todo" aria-labelledby="todo-title">
  <h2 class="todo-strip-title" id="todo-title"><?= bilingual('يحتاج إجراء', 'Needs action') ?> <?= bilingual('الآن', 'Now', 'span', 'kpi-tag') ?></h2>
  <?php
  $todo = [];
  if ($gold_info['rate'] === null || $gold_info['status'] !== 'fresh') {
      $todo[] = ['danger', 'trending-up', ['سعر الذهب غير محدّث', 'Gold price is not up to date'], null, '/gold-prices.php'];
  }
  foreach ([['transfer_issues', 'danger', 'arrow-left-right', ['مشكلات تحويل', 'Transfer issues'], '/approvals.php?type=transfer'],
            ['discounts', 'warning', 'receipt-text', ['طلبات خصم', 'Discount requests'], '/approvals.php?type=discount'],
            ['returns', 'warning', 'undo-2', ['طلبات إرجاع', 'Return requests'], '/approvals.php?type=return'],
            ['inspection', 'warning', 'package', ['قطع بانتظار الفحص', 'Items awaiting inspection'], '/approvals.php?type=inspection'],
            ['transfers', 'info', 'arrow-left-right', ['تحويلات في الطريق', 'Transfers in transit'], '/transfers.php?status=in_transit']] as [$key, $tone, $icon_name, $label, $href]) {
      if ($pending[$key] > 0) {
          $todo[] = [$tone, $icon_name, $label, $pending[$key], $href];
      }
  }
  // Branch registers (src/cash_register_review.php): open past their business day, and closings awaiting review
  require_once __DIR__ . '/../src/cash_register_review.php';
  if (register_schema_ready() && account_can($account, 'register_review')) {
      $register_now = register_monitor_overview($shop_id, $branch_id, register_business_date(), register_business_date())['now'];
      if ($register_now['overnight'] > 0) {
          $todo[] = ['danger', 'wallet', ['صناديق مفتوحة من يوم سابق', 'Registers open past their day'], $register_now['overnight'], '/register-review.php?status=overnight'];
      }
      if ($register_now['pending'] > 0) {
          $todo[] = ['warning', 'wallet', ['إقفالات صناديق بانتظار المراجعة', 'Register closings to review'], $register_now['pending'], '/register-review.php?status=pending'];
      }
  }
  ?>
  <?php if ($todo === []): ?>
    <p class="todo-empty"><?= icon('check') ?><?= bilingual('لا شيء ينتظر قرارك الآن.', 'Nothing is waiting for you now.') ?></p>
  <?php else: ?>
    <ul class="todo-list">
      <?php foreach ($todo as [$tone, $icon_name, $label, $count, $href]): ?>
        <li><a class="todo-item" data-tone="<?= $tone ?>" href="<?= escape_html($href) ?>">
          <span class="todo-icon" aria-hidden="true"><?= icon($icon_name) ?></span>
          <span class="todo-label"><?= bilingual(...$label) ?></span>
          <?php if ($count !== null): ?><span class="todo-count num"><?= (int) $count ?></span><?php endif; ?>
        </a></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>

<!-- ---------- Sales trend (full width) ---------- -->
  <section class="panel dash-panel dash-trend section" id="dashboard-period-sales" aria-labelledby="trend-title">
    <div class="dash-panel-head">
      <?= bilingual('اتجاه المبيعات', 'Sales trend', 'h2', 'section-title') ?>
      <div class="segmented" role="group" aria-label="<?= escape_html(tx('المقياس', 'Measure')) ?>" data-trend-metric>
        <button type="button" data-metric="net" aria-pressed="true"><?= bilingual('الصافي', 'Net') ?></button>
        <button type="button" data-metric="gross" aria-pressed="false"><?= bilingual('الإجمالي', 'Gross') ?></button>
        <button type="button" data-metric="refunds" aria-pressed="false"><?= bilingual('المستردات', 'Refunds') ?></button>
      </div>
    </div>
    <span class="visually-hidden" id="trend-title"><?= tx('اتجاه المبيعات', 'Sales trend') ?></span>
    <?php if ($period['custom_invalid']): ?>
      <div class="note" role="status"><?= icon('info') ?><?= bilingual('للفترة المخصصة اختر تاريخ البداية وتاريخ النهاية. يُعرض "هذا الشهر" بدلًا منها.',
          'For a custom range, choose both a start and an end date. "This month" is shown instead.', 'div') ?></div>
    <?php endif; ?>
    <p class="report-scope small-text muted-text" id="dashboard-period-line">
      <strong><?= bilingual($period_label[0], $period_label[1]) ?>:</strong>
      <span class="ltr num"><?= $period['start']->format('Y-m-d') ?></span> –
      <span class="ltr num"><?= ($period['ends_now'] ? $period['end'] : $period['end']->modify('-1 second'))->format('Y-m-d') ?></span>
      · <?= $scope_name ?> · <?= $trend['unit'] === 'day' ? bilingual('لكل يوم', 'per day') : bilingual('لكل شهر', 'per month') ?>
    </p>
    <?php if (!$trend_has_data): ?>
      <?php render_empty_state('receipt-text', 'لا توجد مبيعات في هذه الفترة', 'No sales in this period', 'جرّب فترة أخرى أو فرعًا آخر.', 'Try another period or branch.'); ?>
    <?php else: ?>
      <div class="trend-chart" data-trend-chart aria-describedby="trend-hint"></div>
      <p class="muted-text small-text" id="trend-hint"><?= bilingual('اضغط على عمود لفتح فواتير ذلك اليوم بنفس الفرع.', 'Select a bar to open that day\'s invoices for the same branch.') ?></p>
      <script type="application/json" id="dashboard-chart-data"><?= json_encode($chart_data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
      <details class="table-view">
        <summary><?= bilingual('عرض البيانات كجدول', 'Show the data as a table') ?></summary>
        <div class="table-wrapper"><table class="data-table">
          <thead><tr><th scope="col"><?= $trend['unit'] === 'day' ? bilingual('اليوم', 'Day') : bilingual('الشهر', 'Month') ?></th><th scope="col"><?= bilingual('الإجمالي', 'Gross') ?></th>
            <th scope="col"><?= bilingual('المستردات', 'Refunds') ?></th><th scope="col"><?= bilingual('الصافي', 'Net') ?></th><th scope="col"><?= bilingual('الفواتير', 'Invoices') ?></th></tr></thead>
          <tbody>
            <?php foreach ($trend['points'] as $p): ?>
              <?php if ($p['gross'] === 0 && $p['refunds'] === 0) continue; ?>
              <tr><th scope="row" class="num ltr"><?= escape_html($p['key']) ?></th><td class="num ltr"><?= format_fils_as_bhd_display($p['gross']) ?></td>
                <td class="num ltr"><?= format_fils_as_bhd_display($p['refunds']) ?></td><td class="num ltr"><?= format_fils_as_bhd_display($p['net']) ?></td><td class="num"><?= $p['invoices'] ?></td></tr>
            <?php endforeach; ?>
          </tbody>
        </table></div>
      </details>
    <?php endif; ?>
    <p class="dash-panel-foot"><a href="<?= escape_html(sales_reports_link($period, $branch_id)) ?>"><?= bilingual('تقارير المبيعات', 'Sales reports') ?></a></p>
  </section>


<div class="dash-pair section">
  <!-- ---------- Branch comparison ---------- -->
  <section class="panel dash-panel" id="dashboard-branches" aria-labelledby="branches-title">
    <div class="dash-panel-head"><h2 class="section-title" id="branches-title"><?= bilingual('مقارنة الفروع', 'Branch comparison') ?></h2><?= bilingual('الفترة', 'Period', 'span', 'kpi-tag') ?></div>
    <?php if ($comparison !== []): ?>
      <?php $max = max(1, ...array_map(fn ($r) => max(0, $r['net_fils']), $comparison)); ?>
      <p class="muted-text small-text"><?= bilingual('صافي المبيعات لكل فرع. اختر فرعًا لعرض اللوحة له.', 'Net sales per branch. Choose a branch to show the dashboard for it.') ?></p>
      <ul class="hbars" data-chart="branches">
        <?php foreach ($comparison as $row): ?>
          <?php $share = $row['net_fils'] > 0 ? round($row['net_fils'] * 100 / $max, 1) : 0; ?>
          <li><a class="hbar" href="/overview.php?<?= escape_html(http_build_query(['branch' => (int) $row['branch']['id']] + period_query($period))) ?>"
                 data-tip="<?= escape_html(tx($row['branch']['name_ar'], $row['branch']['name_en']) . ' — ' . tx('الإجمالي ', 'Gross ') . format_fils_as_bhd_display($row['gross_fils'])
                     . ' · ' . tx('المستردات ', 'Refunds ') . format_fils_as_bhd_display($row['refund_fils']) . ' · ' . $row['invoices'] . ' ' . tx('فاتورة', 'invoices')) ?>">
            <span class="hbar-label"><?= bilingual_field($row['branch'], 'name') ?></span>
            <span class="hbar-track"><span class="hbar-fill" style="--w: <?= $share ?>%"></span></span>
            <span class="hbar-value"><bdi dir="ltr" class="num"><?= format_fils_as_bhd_display($row['net_fils']) ?></bdi> <?= bilingual('د.ب', 'BHD') ?></span>
          </a></li>
        <?php endforeach; ?>
      </ul>
    <?php elseif ($selected_branch !== null): ?>
      <p class="dash-single"><?= bilingual('تعرض اللوحة فرعًا واحدًا: ', 'The dashboard shows one branch: ') ?><strong><?= bilingual_field($selected_branch, 'name') ?></strong>.
        <?= bilingual('المقارنة تظهر مع «جميع الفروع».', 'The comparison appears with "All branches".') ?>
        <a href="/overview.php?<?= escape_html(http_build_query(['branch' => 'all'] + period_query($period))) ?>"><?= bilingual('عرض جميع الفروع', 'Show all branches') ?></a></p>
    <?php else: ?>
      <p class="muted-text"><?= bilingual('المقارنة تحتاج فرعين على الأقل.', 'The comparison needs at least two branches.') ?></p>
    <?php endif; ?>
    <?php // The branch count is shop-wide on purpose: the branch scope does not change it ?>
    <?php render_mini_stat('stat-branches', 'الفروع النشطة (كل المحل)', 'Active branches (whole shop)',
        '<span class="ltr">' . $counts['branches_active'] . ' / ' . $counts['branches_total'] . '</span>',
        count_html($counts['accounts_active'], 'حساب فرع نشط', 'active branch accounts')
        . ($counts['accounts_invited'] > 0 ? ' · ' . count_html($counts['accounts_invited'], 'بانتظار التفعيل', 'awaiting activation') : '')
        . ' · <span id="stat-branches-scope">' . bilingual('لكل المحل، لا يتأثر بفلتر الفرع', 'Shop-wide, not affected by the branch filter') . '</span>'); ?>
    <?php if ($dashboard['branches'] !== []): ?>
      <details class="table-view">
        <summary><?= bilingual('عرض البيانات كجدول', 'Show the data as a table') ?></summary>
        <div class="table-wrapper">
          <table class="data-table">
            <thead>
              <tr>
                <th scope="col"><?= translated('common.branch') ?></th>
                <th scope="col"><?= translated('common.status') ?></th>
                <th scope="col"><?= bilingual('قطع متاحة', 'In stock') ?></th>
                <th scope="col"><?= bilingual('الوزن', 'Weight') ?></th>
                <th scope="col"><?= bilingual('في الطريق', 'In transit') ?></th>
                <th scope="col"><?= bilingual('حسابات نشطة', 'Active accounts') ?></th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($dashboard['branches'] as $branch): ?>
                <tr>
                  <td><?= bilingual_field($branch, 'name', 'span', 'strong-text') ?></td>
                  <td><?= $branch['is_active'] ? bilingual('نشط', 'Active', 'span', 'badge badge-success') : bilingual('موقوف', 'Inactive', 'span', 'badge badge-neutral') ?></td>
                  <td class="num"><?= (int) $branch['available_count'] ?></td>
                  <td class="num ltr"><?= format_mg_as_grams((int) $branch['available_weight_mg']) ?> <?= bilingual('غ', 'g') ?></td>
                  <td class="num"><?= (int) $branch['in_transit_count'] ?></td>
                  <td class="num"><?= (int) $branch['active_accounts'] ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </details>
    <?php endif; ?>
  </section>

  <!-- ---------- Stock by karat (now) ---------- -->
  <section class="panel dash-panel" id="dashboard-karats" aria-labelledby="karats-title">
    <div class="dash-panel-head">
      <h2 class="section-title" id="karats-title"><?= bilingual('توزيع المخزون', 'Stock by karat') ?></h2>
      <div class="segmented" role="group" aria-label="<?= escape_html(tx('المقياس', 'Measure')) ?>" data-karat-metric>
        <button type="button" data-metric="count" aria-pressed="true"><?= bilingual('عدد القطع', 'Items') ?></button>
        <button type="button" data-metric="weight" aria-pressed="false"><?= bilingual('الوزن', 'Weight') ?></button>
      </div>
    </div>
    <?php if ($inventory['available_count'] === 0): ?>
      <?php render_empty_state('package', 'لا توجد قطع متاحة', 'No items in stock'); ?>
    <?php else: ?>
      <?php
      $max_count = max(1, ...array_map(fn ($s) => $s['count'], $inventory['by_karat']));
      $max_weight = max(1, ...array_map(fn ($s) => $s['weight_mg'], $inventory['by_karat']));
      ?>
      <ul class="vbars" data-chart="karats" data-metric="count">
        <?php foreach ($inventory['by_karat'] as $karat => $stock): ?>
          <li><a class="vbar" href="/inventory.php?<?= escape_html(http_build_query(['karat' => $karat, 'status' => 'available'])) ?>"
                 data-tip="<?= escape_html($karat . 'K — ' . $stock['count'] . ' ' . tx('قطعة', 'items') . ' · ' . format_mg_as_grams($stock['weight_mg']) . ' ' . tx('غ', 'g')) ?>"
                 style="--hc: <?= round($stock['count'] * 100 / $max_count, 1) ?>%; --hw: <?= round($stock['weight_mg'] * 100 / $max_weight, 1) ?>%">
            <span class="vbar-value"><span class="vbar-count"><span class="num"><?= $stock['count'] ?></span></span><span class="vbar-weight"><bdi dir="ltr" class="num"><?= format_mg_as_grams($stock['weight_mg']) ?></bdi> <?= bilingual('غ', 'g') ?></span></span>
            <span class="vbar-track"><span class="vbar-fill"></span></span>
            <span class="vbar-label num"><?= $karat ?>K</span>
          </a></li>
        <?php endforeach; ?>
      </ul>
      <p class="muted-text small-text"><?= bilingual('اختر عيارًا لفتح المخزون المتاح منه.', 'Choose a karat to open its available stock.') ?>
        <a href="/reports.php"><?= bilingual('تقارير المخزون', 'Inventory reports') ?></a></p>
      <details class="table-view">
        <summary><?= bilingual('تفاصيل المخزون', 'Stock details') ?></summary>
        <div class="kpi-details-grid">
          <?php
          render_mini_stat('stat-weight', 'إجمالي وزن الذهب', 'Total gold weight', weight_html($inventory['available_weight_mg']), bilingual('للقطع المتاحة', 'Of the items available'));
          if ($can_view_cost) {
              render_mini_stat('stat-cost', 'تكلفة المخزون', 'Inventory cost', money_html($inventory['available_cost_fils']), bilingual('سعر الشراء', 'Purchase cost'));
          }
          if ($gold_value['value_fils'] === null) {
              render_mini_stat('stat-gold-value', 'القيمة التقديرية', 'Estimated value', '—', bilingual('لا يتوفر سعر ذهب بعد', 'No gold rate is available yet'), 'warning');
          } else {
              $is_fresh = $gold_value['rate_status'] === 'fresh';
              render_mini_stat('stat-gold-value', 'القيمة التقديرية', 'Estimated value', money_html($gold_value['value_fils']),
                  $is_fresh ? bilingual('قيمة الذهب الخام بالسعر الحالي', 'Raw gold value at the current rate') : bilingual('بآخر سعر محفوظ، وهو قديم', 'At the last saved rate, which is out of date'),
                  $is_fresh ? '' : 'warning');
          }
          ?>
        </div>
        <div class="table-wrapper"><table class="data-table">
          <thead><tr><th scope="col"><?= bilingual('العيار', 'Karat') ?></th><th scope="col"><?= bilingual('القطع', 'Items') ?></th><th scope="col"><?= bilingual('الوزن', 'Weight') ?></th></tr></thead>
          <tbody>
            <?php foreach ($inventory['by_karat'] as $karat => $stock): ?>
              <tr><th scope="row"><span class="num"><?= $karat ?>K</span></th><td><span class="num"><?= $stock['count'] ?></span></td><td><span class="num ltr"><?= format_mg_as_grams($stock['weight_mg']) ?></span> <?= bilingual('غ', 'g') ?></td></tr>
            <?php endforeach; ?>
          </tbody>
        </table></div>
      </details>
    <?php endif; ?>
  </section>
</div>

<!-- ---------- Latest sales ---------- -->
<section class="panel dash-panel section" id="dashboard-sales" aria-labelledby="sales-title">
  <div class="dash-panel-head">
    <h2 class="section-title" id="sales-title"><?= bilingual('آخر المبيعات', 'Latest sales') ?></h2>
    <a class="button button-ghost button-small" href="<?= escape_html(sales_reports_link($period, $branch_id)) ?>"><?= bilingual('عرض الكل', 'View all') ?></a>
  </div>
  <?php if ($dashboard['recent'] === []): ?>
    <?php render_empty_state('receipt-text', 'لا توجد مبيعات بعد', 'No sales yet',
        'ستظهر المبيعات هنا عندما تُسجَّل من شاشة البيع.', 'Sales appear here once they are recorded from the sales screen.'); ?>
  <?php else: ?>
    <div class="table-wrapper">
      <table class="data-table">
        <thead><tr><th scope="col"><?= bilingual('الفاتورة', 'Invoice') ?></th><th scope="col"><?= translated('common.branch') ?></th><th scope="col"><?= translated('common.date') ?></th><th scope="col" class="num-col"><?= translated('common.total') ?></th></tr></thead>
        <tbody>
          <?php foreach ($dashboard['recent'] as $sale): ?>
            <tr>
              <td><a class="code-text ltr" href="/invoice.php?id=<?= (int) $sale['id'] ?>" data-drawer=".invoice-document" data-drawer-title="<?= escape_html($sale['invoice_no']) ?>"><?= escape_html($sale['invoice_no']) ?></a></td>
              <td><?= bilingual_field($sale, 'branch_name') ?></td>
              <td><?= format_date_time($sale['created_at']) ?></td>
              <td class="num-col"><bdi dir="ltr" class="num"><?= format_fils_as_bhd_display((int) $sale['total_fils']) ?></bdi> <?= bilingual('د.ب', 'BHD') ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <p class="summary-line"><span><?= bilingual('هذا الشهر:', 'This month:') ?> <?= count_html($sales['month_count'], 'فاتورة', 'invoices') ?> ·
      <span class="nowrap"><span class="num ltr"><?= format_fils_as_bhd_display($sales['month_total_fils']) ?></span> <?= bilingual('د.ب', 'BHD') ?></span></span></p>
  <?php endif; ?>
</section>

<!-- ---------- Recent activity (folded) ---------- -->
<section class="panel dash-panel section" id="dashboard-activity">
  <details class="dash-fold">
    <summary><?= bilingual('آخر النشاطات', 'Recent activity') ?></summary>
    <?php if ($recent_activity === []): ?>
      <?php render_empty_state('history', 'لا يوجد نشاط بعد', 'No activity yet'); ?>
    <?php else: ?>
      <ul class="activity-feed">
        <?php foreach ($recent_activity as $entry): ?>
          <li class="activity-feed-item">
            <span class="activity-feed-dot" aria-hidden="true"></span>
            <div class="activity-feed-text">
              <div><strong><?= activity_label($entry['action']) ?></strong>
                <?php if ($entry['details'] !== ''): ?><span class="muted-text"> · <?= activity_details_html($entry['action'], $entry['details'], 90) ?></span><?php endif; ?>
              </div>
              <div class="activity-feed-meta">
                <?= $entry['display_name_en'] === null ? '—' : bilingual_field($entry, 'display_name') ?>
                <?php if ($entry['branch_id'] !== null): ?> · <?= bilingual_field($entry, 'branch_name') ?><?php endif; ?>
                · <?= format_date_time($entry['created_at']) ?>
              </div>
            </div>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <a class="button button-ghost button-small" href="/activity.php"><?= bilingual('سجل النشاط الكامل', 'Full activity log') ?></a>
  </details>
</section>
<?php
render_app_end(['/assets/js/chart-tip.js', '/assets/js/overview.js', '/assets/js/drawer.js']);
