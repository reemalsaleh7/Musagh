<?php
/*
 * Shop manager dashboard (FR24): inventory, gold weight and value, branches, sales,
 * requests waiting for approval, recent activity and the gold rate.
 *
 * - Manager only (capability 'overview'); every number is for the manager's own shop.
 * - "All branches" or one branch (?branch=ID, only the shop's own branches are accepted).
 * - Period (?period=..., custom: ?from=&to=) for gross sales, completed refunds and net sales.
 *   The other cards keep their own fixed times (today / this month). Branch counts are shop-wide.
 * - Sales numbers come from the sales tables; until the Sales module records sales the
 *   page shows empty states instead of numbers that look real.
 * - Read only: nothing on this page changes the database.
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
$branch_id = read_dashboard_branch_filter($branches, $_GET['branch'] ?? '');
$period = resolve_report_period($_GET);
$dashboard = build_dashboard($shop_id, $branch_id, $period);
$recent_activity = list_recent_activity($shop_id, $branch_id, DASHBOARD_RECENT_ACTIVITY);

/* ---------- Small formatting helpers for this page ---------- */

function money_html(int $fils): string
{
    return '<span class="ltr">' . format_fils_as_bhd($fils) . '</span>' . bilingual('د.ب', 'BHD', 'span', 'stat-card-unit');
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

/** Link to the sales reports with the same period and branch. */
function sales_reports_link(array $period, ?int $branch_id): string
{
    $query = ['period' => $period['key']];
    if ($period['key'] === 'custom') {
        $query += ['from' => $period['from_input'], 'to' => $period['to_input']];
    }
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

/* ---------- Header with the branch filter ---------- */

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
    <?php if (count($branches) > 1): ?>
      <label class="visually-hidden" for="dashboard-branch" data-ar="عرض الفرع" data-en="Show branch"><?= tx('عرض الفرع', 'Show branch') ?></label>
      <select class="form-input form-input-small" id="dashboard-branch" name="branch">
        <option value="" data-i18n="common.allBranches"><?= t('common.allBranches') ?></option>
        <?php foreach ($branches as $branch): ?>
          <option value="<?= (int) $branch['id'] ?>" <?= $branch_id === (int) $branch['id'] ? 'selected' : '' ?>
                  data-ar="<?= escape_html($branch['name_ar']) ?>" data-en="<?= escape_html($branch['name_en']) ?>"><?= escape_html(tx($branch['name_ar'], $branch['name_en'])) ?></option>
        <?php endforeach; ?>
      </select>
    <?php endif; ?>
    <button type="submit" class="button button-outline button-small" id="dashboard-filter-submit"><?= bilingual('عرض', 'Show') ?></button>
  </form>
<?php
$header_actions = (string) ob_get_clean();

render_app_start($account, '/overview.php', 'Overview');
render_page_header('لوحة المدير', 'Manager dashboard',
    'نظرة عامة على المخزون والفروع والمبيعات والنشاط في محلك.', 'An overview of your shop\'s inventory, branches, sales and activity.',
    $header_actions);
?>

<p class="muted-text small-text" id="dashboard-scope">
  <?= $selected_branch === null ? translated('common.allBranches') : bilingual_field($selected_branch, 'name') ?>
  · <?= bilingual('اليوم', 'Today') ?> <span class="ltr num"><?= date('Y-m-d') ?></span>
</p>

<?php if ($branches === []): ?>
  <div class="panel section">
    <?php render_empty_state('building-2', 'لا توجد فروع بعد', 'No branches yet',
        'أضف أول فرع وحسابه من صفحة الفروع والصلاحيات لتبدأ بتسجيل المخزون.',
        'Add your first branch and its account on the Branches & Access page to start registering inventory.'); ?>
  </div>
<?php endif; ?>

<!-- ---------- Key numbers ---------- -->
<section class="dashboard-stats section" aria-label="<?= tx('الأرقام الرئيسية', 'Key numbers') ?>" data-ar-title="الأرقام الرئيسية" data-en-title="Key numbers">
  <?php
  render_stat_card('package', 'قطع متاحة في المخزون', 'Items in stock',
      '<span class="ltr">' . $inventory['available_count'] . '</span>',
      count_html($inventory['in_transit_count'], 'في الطريق', 'in transit') . ' · '
      . count_html($inventory['pending_inspection_count'], 'بانتظار الفحص', 'awaiting inspection'),
      '', 'stat-items');

  render_stat_card('scale', 'إجمالي وزن الذهب', 'Total gold weight', weight_html($inventory['available_weight_mg']),
      bilingual('للقطع المتاحة في المخزون', 'Of the items in stock'), '', 'stat-weight');

  if ($gold_value['value_fils'] === null) {
      render_stat_card('coins', 'القيمة التقديرية للذهب', 'Estimated gold value', '—',
          bilingual('لا يتوفر سعر ذهب بعد', 'No gold rate is available yet'), 'danger', 'stat-gold-value');
  } else {
      $is_fresh = $gold_value['rate_status'] === 'fresh';
      render_stat_card('coins', 'القيمة التقديرية للذهب', 'Estimated gold value', money_html($gold_value['value_fils']),
          $is_fresh
              ? bilingual('قيمة الذهب الخام بالسعر الحالي (بدون المصنعية والضريبة)', 'Raw gold value at the current rate (no making charges or VAT)')
              : bilingual('بآخر سعر محفوظ، وهو قديم', 'At the last saved rate, which is out of date'),
          $is_fresh ? '' : 'warning', 'stat-gold-value');
  }

  if ($can_view_cost) {
      render_stat_card('receipt-text', 'تكلفة المخزون', 'Inventory cost', money_html($inventory['available_cost_fils']),
          bilingual('سعر الشراء للقطع المتاحة', 'Purchase cost of the items in stock'), '', 'stat-cost');
  }

  render_stat_card('scan-barcode', 'مبيعات اليوم', 'Sales today',
      $sales['today_count'] === 0 ? '<span class="ltr">0</span>' : money_html($sales['today_total_fils']),
      $sales['all_count'] === 0
          ? bilingual('لا توجد مبيعات مسجلة بعد', 'No sales recorded yet')
          : count_html($sales['today_count'], 'فاتورة', 'invoices') . ' · ' . weight_html($sales['today_weight_mg']) . ' ' . bilingual('ذهب', 'gold'),
      '', 'stat-sales-today');

  $waiting = $pending['discounts'] + $pending['returns'] + $pending['transfer_issues'] + $pending['inspection'];
  render_stat_card('clock', 'بانتظار الموافقة', 'Awaiting approval', '<span class="ltr">' . $waiting . '</span>',
      count_html($pending['discounts'], 'خصم', 'discounts') . ' · ' . count_html($pending['returns'], 'إرجاع', 'returns') . ' · '
      . count_html($pending['transfers'], 'تحويل في الطريق', 'transfers in transit')
      . ($pending['transfer_issues'] > 0 ? ' · ' . count_html($pending['transfer_issues'], 'مشكلة تحويل', 'transfer issues') : '')
      . ($pending['inspection'] > 0 ? ' · ' . count_html($pending['inspection'], 'بانتظار الفحص', 'awaiting inspection') : '')
      . ' · <a class="small-link" href="/approvals.php">' . bilingual('مراجعة الطلبات', 'Review requests') . '</a>',
      $waiting > 0 ? 'warning' : '', 'stat-pending');

  // Shop-wide on purpose: the branch filter does not change this card
  render_stat_card('building-2', 'الفروع النشطة (كل المحل)', 'Active branches (whole shop)',
      '<span class="ltr">' . $counts['branches_active'] . ' / ' . $counts['branches_total'] . '</span>',
      count_html($counts['accounts_active'], 'حساب فرع نشط', 'active branch accounts')
      . ($counts['accounts_invited'] > 0 ? ' · ' . count_html($counts['accounts_invited'], 'بانتظار التفعيل', 'awaiting activation') : '')
      . ' · <span id="stat-branches-scope">' . bilingual('لكل المحل، لا يتأثر بفلتر الفرع', 'Shop-wide, not affected by the branch filter') . '</span>',
      '', 'stat-branches');
  ?>
</section>

<!-- ---------- Gross sales, completed refunds and net sales in the selected period ---------- -->
<section class="section" id="dashboard-period-sales" aria-label="<?= tx('المبيعات في الفترة', 'Sales in the period') ?>">
  <div class="section-title-row">
    <?= bilingual('المبيعات في الفترة', 'Sales in the period', 'h2', 'section-title') ?>
    <a class="button button-ghost button-small" href="<?= escape_html(sales_reports_link($period, $branch_id)) ?>"><?= bilingual('تقارير المبيعات', 'Sales reports') ?></a>
  </div>
  <?php if ($period['custom_invalid']): ?>
    <div class="note" role="status"><?= icon('info') ?><?= bilingual('للفترة المخصصة اختر تاريخ البداية وتاريخ النهاية. يُعرض "هذا الشهر" بدلًا منها.',
        'For a custom range, choose both a start and an end date. "This month" is shown instead.', 'div') ?></div>
  <?php endif; ?>
  <p class="report-scope small-text muted-text" id="dashboard-period-line">
    <strong><?= bilingual(REPORT_PERIOD_LABELS[$period['key']][0], REPORT_PERIOD_LABELS[$period['key']][1]) ?>:</strong>
    <span class="ltr num"><?= $period['start']->format('Y-m-d H:i') ?></span> –
    <span class="ltr num"><?= ($period['ends_now'] ? $period['end'] : $period['end']->modify('-1 second'))->format('Y-m-d H:i') ?></span>
    <?= bilingual('بتوقيت البحرين', 'Bahrain time') ?> ·
    <?= $selected_branch === null ? translated('common.allBranches') : bilingual_field($selected_branch, 'name') ?>
  </p>
  <div class="dashboard-stats">
    <?php
    render_stat_card('coins', 'إجمالي المبيعات', 'Gross sales', money_html($period_sales['gross_fils']),
        count_html($period_sales['invoices'], 'فاتورة', 'invoices') . ' · '
        . bilingual('شامل الضريبة وبعد الخصم، كما في الفواتير', 'Including VAT, after discounts, as invoiced'),
        '', 'stat-gross-sales');
    render_stat_card('undo-2', 'المبالغ المستردة', 'Completed refunds', money_html($period_sales['refund_fils']),
        count_html($period_sales['refunds'], 'استرداد مكتمل في الفترة', 'refunds completed in the period'),
        '', 'stat-refunds');
    render_stat_card('receipt-text', 'صافي المبيعات', 'Net sales', money_html($period_sales['net_fils']),
        bilingual('إجمالي المبيعات ناقص المبالغ المستردة', 'Gross sales minus completed refunds'),
        $period_sales['net_fils'] < 0 ? 'warning' : '', 'stat-net-sales');
    ?>
  </div>
  <p class="muted-text small-text" id="dashboard-period-note"><?= bilingual(
      'المبالغ المستردة هي الاستردادات المكتملة خلال الفترة، وقد تخص فواتير من فترات سابقة.',
      'Refunds are those completed during the period and may belong to invoices from earlier periods.') ?></p>
</section>

<div class="dashboard-grid section">
  <div class="dashboard-column">

    <!-- ---------- Stock per branch ---------- -->
    <section class="panel dashboard-panel" id="dashboard-branches">
      <div class="section-title-row">
        <?= bilingual('المخزون حسب الفرع', 'Stock by branch', 'h2', 'section-title') ?>
        <a class="button button-ghost button-small" href="/branches.php"><?= translated('nav.branches') ?></a>
      </div>
      <?php if ($dashboard['branches'] === []): ?>
        <?php render_empty_state('building-2', 'لا توجد فروع', 'No branches'); ?>
      <?php else: ?>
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
                  <td><?= $branch['is_active']
                      ? bilingual('نشط', 'Active', 'span', 'badge badge-success')
                      : bilingual('موقوف', 'Inactive', 'span', 'badge badge-neutral') ?></td>
                  <td class="num"><?= (int) $branch['available_count'] ?></td>
                  <td class="num ltr"><?= format_mg_as_grams((int) $branch['available_weight_mg']) ?> <?= bilingual('غ', 'g') ?></td>
                  <td class="num"><?= (int) $branch['in_transit_count'] ?></td>
                  <td class="num"><?= (int) $branch['active_accounts'] ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>

    <!-- ---------- Recent sales ---------- -->
    <section class="panel dashboard-panel" id="dashboard-sales">
      <div class="section-title-row">
        <?= bilingual('آخر المبيعات', 'Recent sales', 'h2', 'section-title') ?>
        <span>
          <a class="button button-ghost button-small" href="/sales-reports.php"><?= bilingual('تقارير المبيعات', 'Sales reports') ?></a>
          <a class="button button-ghost button-small" href="/invoices.php"><?= translated('nav.invoices') ?></a>
        </span>
      </div>
      <?php if ($dashboard['recent'] === []): ?>
        <?php render_empty_state('receipt-text', 'لا توجد مبيعات بعد', 'No sales yet',
            'ستظهر المبيعات والفواتير هنا تلقائيًا عندما تُسجَّل من شاشة البيع.',
            'Sales and invoices will appear here automatically once they are recorded from the sales screen.'); ?>
      <?php else: ?>
        <div class="table-wrapper">
          <table class="data-table">
            <thead>
              <tr>
                <th scope="col"><?= bilingual('الفاتورة', 'Invoice') ?></th>
                <th scope="col"><?= translated('common.branch') ?></th>
                <th scope="col"><?= translated('common.date') ?></th>
                <th scope="col"><?= translated('common.total') ?></th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($dashboard['recent'] as $sale): ?>
                <tr>
                  <td><span class="code-text ltr"><?= escape_html($sale['invoice_no']) ?></span></td>
                  <td><?= bilingual_field($sale, 'branch_name') ?></td>
                  <td><?= format_date_time($sale['created_at']) ?></td>
                  <td class="num ltr"><?= format_fils_as_bhd((int) $sale['total_fils']) ?> <?= bilingual('د.ب', 'BHD') ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <div class="summary-line">
          <span><?= bilingual('هذا الشهر:', 'This month:') ?> <?= count_html($sales['month_count'], 'فاتورة', 'invoices') ?> ·
            <span class="num ltr"><?= format_fils_as_bhd($sales['month_total_fils']) ?></span> <?= bilingual('د.ب', 'BHD') ?></span>
          <span><?= bilingual('ضريبة اليوم:', 'VAT today:') ?> <span class="num ltr"><?= format_fils_as_bhd($sales['today_vat_fils']) ?></span> <?= bilingual('د.ب', 'BHD') ?></span>
        </div>
      <?php endif; ?>
    </section>

    <!-- ---------- Recent activity ---------- -->
    <section class="panel dashboard-panel" id="dashboard-activity">
      <div class="section-title-row">
        <?= bilingual('آخر النشاطات', 'Recent activity', 'h2', 'section-title') ?>
        <a class="button button-ghost button-small" href="/activity.php"><?= bilingual('سجل النشاط الكامل', 'Full activity log') ?></a>
      </div>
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
    </section>
  </div>

  <div class="dashboard-column">
    <?php render_gold_rate_panel($account); ?>

    <!-- ---------- Stock per karat ---------- -->
    <section class="panel dashboard-panel" id="dashboard-karats">
      <div class="section-title-row">
        <?= bilingual('المخزون حسب العيار', 'Stock by karat', 'h2', 'section-title') ?>
        <a class="button button-ghost button-small" href="/reports.php"><?= bilingual('تقارير المخزون', 'Inventory reports') ?></a>
      </div>
      <?php if ($inventory['available_count'] === 0): ?>
        <?php render_empty_state('package', 'لا توجد قطع متاحة', 'No items in stock'); ?>
      <?php else: ?>
        <ul class="karat-bars section">
          <?php foreach ($inventory['by_karat'] as $karat => $stock): ?>
            <?php $share = $inventory['available_weight_mg'] > 0 ? (int) round($stock['weight_mg'] * 100 / $inventory['available_weight_mg']) : 0; ?>
            <li class="karat-bar-row">
              <span class="karat-bar-label num"><?= $karat ?>K</span>
              <span class="karat-bar-track" role="img" aria-label="<?= $share ?>%"><span class="karat-bar-fill" style="width: <?= $share ?>%"></span></span>
              <span class="karat-bar-value">
                <span class="num"><?= $stock['count'] ?></span> <?= bilingual('قطعة', 'items') ?> ·
                <span class="num ltr"><?= format_mg_as_grams($stock['weight_mg']) ?></span> <?= bilingual('غ', 'g') ?>
              </span>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>

    <!-- ---------- Quick actions ---------- -->
    <section class="panel dashboard-panel" id="dashboard-actions">
      <?= bilingual('اختصارات سريعة', 'Quick actions', 'h2', 'section-title') ?>
      <div class="quick-actions section">
        <a class="button button-primary button-small" href="/inventory-new.php"><?= icon('plus') ?><?= bilingual('إدخال سريع', 'Quick entry') ?></a>
        <a class="button button-outline button-small" href="/inventory-import.php"><?= icon('arrow-left-right') ?><?= bilingual('استيراد', 'Import') ?></a>
        <a class="button button-outline button-small" href="/inventory.php"><?= icon('package') ?><?= translated('nav.inventory') ?></a>
        <a class="button button-outline button-small" href="/branches.php"><?= icon('building-2') ?><?= translated('nav.branches') ?></a>
        <a class="button button-outline button-small" href="/settings.php"><?= icon('settings') ?><?= translated('nav.settings') ?></a>
        <a class="button button-outline button-small" href="/reports.php"><?= icon('chart-column') ?><?= translated('nav.reports') ?></a>
        <a class="button button-outline button-small" href="/activity.php"><?= icon('history') ?><?= translated('nav.activity') ?></a>
      </div>
    </section>
  </div>
</div>
<?php
render_app_end(['/assets/js/gold-rate.js', '/assets/js/overview.js']);
