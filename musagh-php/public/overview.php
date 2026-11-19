<?php
/*
 * Shop manager dashboard (FR24): inventory, gold weight and value, branches, sales,
 * requests waiting for approval, recent activity and the gold rate.
 *
 * - Manager only (capability 'overview'); every number is for the manager's own shop.
 * - "All branches" or one branch (?branch=ID, only the shop's own branches are accepted).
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
$dashboard = build_dashboard($shop_id, $branch_id);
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

/** "<number> <words>" for hint lines, e.g. 3 in transit. */
function count_html(int $count, string $words_ar, string $words_en): string
{
    return '<span class="num">' . $count . '</span> ' . bilingual($words_ar, $words_en);
}

$inventory = $dashboard['inventory'];
$gold_value = $dashboard['gold_value'];
$sales = $dashboard['sales'];
$pending = $dashboard['pending'];
$counts = $dashboard['counts'];
$selected_branch = null;
foreach ($branches as $branch) {
    if ((int) $branch['id'] === $branch_id) {
        $selected_branch = $branch;
    }
}

/* ---------- Header with the branch filter ---------- */

ob_start();
if (count($branches) > 1): ?>
  <form class="dashboard-filter" method="get" action="/overview.php" id="dashboard-filter">
    <label class="visually-hidden" for="dashboard-branch" data-ar="عرض الفرع" data-en="Show branch"><?= tx('عرض الفرع', 'Show branch') ?></label>
    <select class="form-input form-input-small" id="dashboard-branch" name="branch">
      <option value="" data-i18n="common.allBranches"><?= t('common.allBranches') ?></option>
      <?php foreach ($branches as $branch): ?>
        <option value="<?= (int) $branch['id'] ?>" <?= $branch_id === (int) $branch['id'] ? 'selected' : '' ?>
                data-ar="<?= escape_html($branch['name_ar']) ?>" data-en="<?= escape_html($branch['name_en']) ?>"><?= escape_html(tx($branch['name_ar'], $branch['name_en'])) ?></option>
      <?php endforeach; ?>
    </select>
    <button type="submit" class="button button-outline button-small" id="dashboard-filter-submit"><?= bilingual('عرض', 'Show') ?></button>
  </form>
<?php endif;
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

  render_stat_card('building-2', 'الفروع النشطة', 'Active branches',
      '<span class="ltr">' . $counts['branches_active'] . ' / ' . $counts['branches_total'] . '</span>',
      count_html($counts['accounts_active'], 'حساب فرع نشط', 'active branch accounts')
      . ($counts['accounts_invited'] > 0 ? ' · ' . count_html($counts['accounts_invited'], 'بانتظار التفعيل', 'awaiting activation') : ''),
      '', 'stat-branches');
  ?>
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
                  <?php if ($entry['details'] !== ''): ?><span class="muted-text"> · <?= escape_html(mb_strimwidth($entry['details'], 0, 90, '…')) ?></span><?php endif; ?>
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
