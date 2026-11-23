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
render_page_header('لوحة المدير', 'Manager dashboard', '', '', $header_actions);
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

<?php
/** A compact figure inside a section (same value / hint markup as the stat cards, so every figure keeps its id). */
function render_mini_stat(string $id, string $label_ar, string $label_en, string $value_html, string $hint_html = '', string $tone = ''): void
{
    echo '<div class="mini-stat" id="' . escape_html($id) . '">' . bilingual($label_ar, $label_en, 'div', 'mini-stat-label')
        . '<div class="stat-card-value num">' . $value_html . '</div>'
        . ($hint_html === '' ? '' : '<div class="stat-card-hint' . ($tone === '' ? '' : ' stat-card-hint-' . escape_html($tone)) . '">' . $hint_html . '</div>')
        . '</div>';
}
$waiting = $pending['discounts'] + $pending['returns'] + $pending['transfer_issues'] + $pending['inspection'];
$period_label = REPORT_PERIOD_LABELS[$period['key']];
?>
<!-- ---------- The four key numbers ---------- -->
<section class="dashboard-stats dashboard-stats-4 dashboard-key section" aria-label="<?= tx('الأرقام الرئيسية', 'Key numbers') ?>" data-ar-title="الأرقام الرئيسية" data-en-title="Key numbers">
  <?php
  render_stat_card('package', 'القطع المتاحة', 'Items available',
      '<span class="ltr">' . $inventory['available_count'] . '</span>',
      count_html($inventory['in_transit_count'], 'في الطريق', 'in transit') . ' · '
      . count_html($inventory['pending_inspection_count'], 'بانتظار الفحص', 'awaiting inspection'),
      '', 'stat-items');
  // Today only: the period filter never changes this card
  render_stat_card('scan-barcode', 'مبيعات اليوم', 'Sales today',
      $sales['today_count'] === 0 ? '<span class="ltr">0</span>' : money_html($sales['today_total_fils']),
      $sales['all_count'] === 0
          ? bilingual('لا توجد مبيعات مسجلة بعد', 'No sales recorded yet')
          : count_html($sales['today_count'], 'فاتورة', 'invoices') . ' · ' . weight_html($sales['today_weight_mg']) . ' ' . bilingual('ذهب', 'gold')
            . ' · ' . bilingual('اليوم فقط', 'today only'),
      '', 'stat-sales-today');
  render_stat_card('receipt-text', 'صافي مبيعات الفترة', 'Net sales in the period', money_html($period_sales['net_fils']),
      bilingual($period_label[0] . ' · حسب الفلتر', $period_label[1] . ' · follows the filter'),
      $period_sales['net_fils'] < 0 ? 'warning' : '', 'stat-net-sales');
  render_stat_card('clock', 'الطلبات المنتظرة', 'Waiting requests', '<span class="ltr">' . $waiting . '</span>',
      count_html($pending['discounts'], 'خصم', 'discounts') . ' · ' . count_html($pending['returns'], 'إرجاع', 'returns') . ' · '
      . count_html($pending['transfers'], 'تحويل في الطريق', 'transfers in transit')
      . ($pending['transfer_issues'] > 0 ? ' · ' . count_html($pending['transfer_issues'], 'مشكلة تحويل', 'transfer issues') : '')
      . ($pending['inspection'] > 0 ? ' · ' . count_html($pending['inspection'], 'بانتظار الفحص', 'awaiting inspection') : '')
      . ' · <a class="small-link" href="/approvals.php">' . bilingual('مراجعة الطلبات', 'Review requests') . '</a>',
      $waiting > 0 ? 'warning' : '', 'stat-pending');
  ?>
</section>

<div class="dashboard-pair section">
  <!-- ---------- The period's money: how the net sales above are made (gross - refunds), shown once ---------- -->
  <section class="panel dashboard-panel dashboard-finance" id="dashboard-period-sales" aria-label="<?= tx('المبيعات في الفترة', 'Sales in the period') ?>">
    <div class="section-title-row">
      <?= bilingual('المبيعات في الفترة', 'Sales in the period', 'h2', 'section-title') ?>
      <a class="button button-ghost button-small" href="<?= escape_html(sales_reports_link($period, $branch_id)) ?>"><?= bilingual('تقارير المبيعات', 'Sales reports') ?></a>
    </div>
    <?php if ($period['custom_invalid']): ?>
      <div class="note" role="status"><?= icon('info') ?><?= bilingual('للفترة المخصصة اختر تاريخ البداية وتاريخ النهاية. يُعرض "هذا الشهر" بدلًا منها.',
          'For a custom range, choose both a start and an end date. "This month" is shown instead.', 'div') ?></div>
    <?php endif; ?>
    <p class="report-scope small-text muted-text" id="dashboard-period-line">
      <strong><?= bilingual($period_label[0], $period_label[1]) ?>:</strong>
      <span class="ltr num"><?= $period['start']->format('Y-m-d H:i') ?></span> –
      <span class="ltr num"><?= ($period['ends_now'] ? $period['end'] : $period['end']->modify('-1 second'))->format('Y-m-d H:i') ?></span>
      <?= bilingual('بتوقيت البحرين', 'Bahrain time') ?> ·
      <?= $selected_branch === null ? translated('common.allBranches') : bilingual_field($selected_branch, 'name') ?>
    </p>
    <div class="mini-stats">
      <?php
      render_mini_stat('stat-gross-sales', 'إجمالي المبيعات', 'Gross sales', money_html($period_sales['gross_fils']),
          count_html($period_sales['invoices'], 'فاتورة', 'invoices'));
      render_mini_stat('stat-refunds', 'المبالغ المستردة', 'Completed refunds', money_html($period_sales['refund_fils']),
          count_html($period_sales['refunds'], 'استرداد مكتمل', 'completed refunds'));
      ?>
    </div>
    <details class="dashboard-details">
      <summary><?= bilingual('التفاصيل', 'Details') ?></summary>
      <p class="muted-text small-text" id="dashboard-period-note"><?= bilingual(
          'صافي المبيعات (في الأعلى) = إجمالي المبيعات ناقص المبالغ المستردة. الإجمالي شامل الضريبة وبعد الخصم كما في الفواتير. المبالغ المستردة هي الاستردادات المكتملة خلال الفترة، وقد تخص فواتير من فترات سابقة.',
          'Net sales (above) = gross sales minus completed refunds. Gross includes VAT, after discounts, as invoiced. Refunds are those completed during the period and may belong to invoices from earlier periods.') ?></p>
    </details>
  </section>

  <!-- ---------- Stock summary (secondary) ---------- -->
  <section class="panel dashboard-panel dashboard-stock-summary" aria-label="<?= tx('ملخص المخزون', 'Stock summary') ?>">
    <div class="section-title-row">
      <?= bilingual('ملخص المخزون', 'Stock summary', 'h2', 'section-title') ?>
      <a class="button button-ghost button-small" href="/reports.php"><?= bilingual('تقارير المخزون', 'Inventory reports') ?></a>
    </div>
    <div class="mini-stats">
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
    <details class="dashboard-details">
      <summary><?= bilingual('التفاصيل', 'Details') ?></summary>
      <p class="muted-text small-text"><?= bilingual('القيمة التقديرية = وزن كل قطعة × سعر عيارها (سعر 24K × العيار ÷ 24)، للذهب الخام فقط بدون المصنعية والرسوم والضريبة.',
          'Estimated value = each item\'s weight × its karat rate (24K rate × karat ÷ 24), raw gold only, without making charges, fees or VAT.') ?></p>
    </details>
  </section>
</div>

<?php
// Gold prices as one strip, with the last update and a link to the full page; a stale or missing price stays visible
$gold_info = describe_gold_rate(get_latest_gold_rate(), get_shop_rate_max_age_hours($shop_id));
?>
<section class="panel gold-strip section" id="dashboard-gold-strip" aria-label="<?= tx('أسعار الذهب', 'Gold prices') ?>">
  <span class="gold-strip-title"><?= icon('trending-up') ?><?= bilingual('سعر الذهب (د.ب / غ)', 'Gold (BHD / g)') ?></span>
  <?php if ($gold_info['rate'] === null): ?>
    <span class="msg" data-tone="warning"><?= bilingual('لا يتوفر سعر ذهب حقيقي بعد.', 'No real gold price is available yet.') ?></span>
  <?php else: ?>
    <span class="gold-strip-prices">
      <?php foreach ([24, 22, 21, 18] as $karat): ?>
        <span class="gold-strip-price"><span class="gold-strip-karat"><?= $karat ?>K</span> <bdi dir="ltr" class="num"><?= format_fils_as_bhd((int) $gold_info['rate']['display_fils_per_gram'][(string) $karat]) ?></bdi></span>
      <?php endforeach; ?>
    </span>
    <span class="gold-strip-time"><?= bilingual('آخر تحديث', 'Updated') ?> <?= format_date_time($gold_info['rate']['fetched_at']) ?></span>
    <?php if ($gold_info['status'] !== 'fresh'): ?>
      <span class="msg" data-tone="warning"><?= bilingual('السعر أقدم من الحد المسموح: لا يُستخدم للبيع حتى يتحدّث.', 'The price is older than allowed: it is not used for sales until it is refreshed.') ?></span>
    <?php endif; ?>
  <?php endif; ?>
  <a class="button button-outline button-small gold-strip-link" href="/gold-prices.php"><?= bilingual('عرض الأسعار', 'View prices') ?></a>
</section>

<div class="dashboard-grid section">
  <div class="dashboard-column">

    <!-- ---------- Stock per branch ---------- -->
    <section class="panel dashboard-panel" id="dashboard-branches">
      <div class="section-title-row">
        <?= bilingual('المخزون حسب الفرع', 'Stock by branch', 'h2', 'section-title') ?>
        <a class="button button-ghost button-small" href="/branches.php"><?= translated('nav.branches') ?></a>
      </div>
      <?php // The branch count lives with the branch table (shop-wide on purpose: the branch filter does not change it) ?>
      <?php render_mini_stat('stat-branches', 'الفروع النشطة (كل المحل)', 'Active branches (whole shop)',
          '<span class="ltr">' . $counts['branches_active'] . ' / ' . $counts['branches_total'] . '</span>',
          count_html($counts['accounts_active'], 'حساب فرع نشط', 'active branch accounts')
          . ($counts['accounts_invited'] > 0 ? ' · ' . count_html($counts['accounts_invited'], 'بانتظار التفعيل', 'awaiting activation') : '')
          . ' · <span id="stat-branches-scope">' . bilingual('لكل المحل، لا يتأثر بفلتر الفرع', 'Shop-wide, not affected by the branch filter') . '</span>'); ?>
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
      <?= bilingual('إضافة مخزون', 'Add stock', 'h2', 'section-title') ?>
      <div class="quick-actions section">
        <a class="button button-primary button-small" href="/inventory-new.php"><?= icon('plus') ?><?= bilingual('إدخال سريع', 'Quick entry') ?></a>
        <a class="button button-outline button-small" href="/inventory-import.php"><?= icon('arrow-left-right') ?><?= bilingual('استيراد', 'Import') ?></a>
      </div>
    </section>
  </div>
</div>
<?php
render_app_end(['/assets/js/gold-rate.js', '/assets/js/overview.js']);
