<?php
/*
 * Shop reports, phase 2A: inventory reports (manager only, capability 'reports').
 *
 * - By branch, by karat, by item type, stock age, and the 20 oldest unsold items.
 * - Filters (GET): branch, karat, item type, status. Every filtered view has its own link and
 *   can be printed; each section can be downloaded as a CSV file for Excel.
 * - Purchase cost is shown only with the 'view_cost' capability.
 * - Read only. Only the manager's own shop is ever shown.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/branch_scope.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/views/item_type_views.php';
require_once __DIR__ . '/../src/views/inventory_report_views.php';
require_once __DIR__ . '/../src/views/movement_report_views.php';
require_once __DIR__ . '/../src/inventory_reports.php';
require_once __DIR__ . '/../src/views/report_download.php';

$account = require_capability_page('reports');
require_once __DIR__ . '/../src/subscription_billing.php';
$branch_comparison = plan_module_enabled((int) $account['shop_id'], 'branch_comparison');   // Plan module (server-side)
$shop_id = (int) $account['shop_id'];
$can_view_cost = account_can($account, 'view_cost');

$choices = get_report_choices($shop_id);
$filters = read_report_filters($_GET, $choices);
$report = build_inventory_reports($shop_id, $filters, $choices);
$summary = $report['summary'];
$statuses = report_statuses($filters);

/** Link to a CSV file of one section, with the current filters. */
function export_link(string $section, array $filters): string
{
    $query = ['section' => $section, 'status' => $filters['status']];
    foreach (['branch' => 'branch_id', 'karat' => 'karat', 'type' => 'type'] as $name => $key) {
        if ($filters[$key] !== null) {
            $query[$name] = $filters[$key];
        }
    }
    return '/reports-export.php?' . http_build_query($query);
}

function export_button(string $section, array $filters): string
{
    return '<a class="button button-ghost button-small no-print" href="' . escape_html(export_link($section, $filters)) . '" download>'
        . icon('arrow-left-right') . bilingual('تصدير CSV', 'Export CSV') . '</a>';
}

function grams_html(int $mg): string
{
    return '<span class="ltr num">' . format_mg_as_grams($mg) . '</span>';
}

function bhd_html(?int $fils): string
{
    return $fils === null ? '—' : '<span class="ltr num">' . format_fils_as_bhd_display($fils) . '</span>';
}

/** Table cells shared by the branch / karat / type / age tables. */
function render_total_cells(array $totals, int $whole_weight, bool $can_view_cost, bool $unsold_only): void
{
    ?>
    <td class="num"><?= $totals['count'] ?></td>
    <td class="num"><?= grams_html($totals['weight_mg']) ?></td>
    <td class="num ltr"><?= share_text($totals['weight_mg'], $whole_weight) ?>%</td>
    <?php if ($can_view_cost): ?><td class="num"><?= bhd_html($totals['cost_fils']) ?></td><?php endif; ?>
    <?php if ($unsold_only): ?><td class="num"><?= bhd_html($totals['gold_value_fils']) ?></td><?php endif; ?>
    <?php
}

function render_total_headers(bool $can_view_cost, bool $unsold_only): void
{
    foreach (['items', 'weight', 'share'] as $key) {
        echo '<th scope="col">' . label_html(REPORT_COLUMNS[$key]) . '</th>';
    }
    if ($can_view_cost) {
        echo '<th scope="col">' . label_html(REPORT_COLUMNS['cost']) . '</th>';
    }
    if ($unsold_only) {
        echo '<th scope="col">' . label_html(REPORT_COLUMNS['value']) . '</th>';
    }
}

/** "12 items · 34.000 g" for chart tooltips (plain text). */
function tooltip_text(string $name, array $totals): string
{
    return $name . ': ' . $totals['count'] . ' ' . tx('قطعة', 'items') . ' · ' . format_mg_as_grams($totals['weight_mg']) . ' ' . tx('غ', 'g');
}

function option_html(string $value, bool $selected, string $label_ar, string $label_en): string
{
    return '<option value="' . escape_html($value) . '"' . ($selected ? ' selected' : '') . ' data-ar="' . escape_html($label_ar)
        . '" data-en="' . escape_html($label_en) . '">' . escape_html(tx($label_ar, $label_en)) . '</option>';
}

$filters_active = $filters['branch_id'] !== null || $filters['karat'] !== null || $filters['type'] !== null || $filters['status'] !== 'stock';
// Main action: a real PDF file (report-pdf.php). Printing the page stays as a small secondary option.
$header_actions = report_download_button()
    . '<button type="button" class="button button-ghost button-small no-print" data-action="print-report">' . bilingual('طباعة الصفحة', 'Print page') . '</button>';

render_app_start($account, '/reports.php', 'Reports');
render_page_header('تقارير المخزون', 'Inventory reports', '', '', $header_actions);
$shop = get_account_shop($account);
?>

<!-- Title for the paper copy only (the screen header is hidden when printing) -->
<h1 class="report-print-title"><?= bilingual('تقارير المخزون', 'Inventory reports') ?>
  <?php if ($shop !== null): ?> · <?= bilingual_field($shop, 'name') ?><?php endif; ?></h1>

<?php render_report_tabs('current'); ?>

<!-- ---------- Filters ---------- -->
<form class="panel filter-bar report-filters no-print" id="report-filters" method="get" action="/reports.php" data-auto-filter>
  <?= branch_scope_chip($choices['branches'], $filters['branch_id']) ?>

  <label class="visually-hidden" for="report-karat"><?= label_html(REPORT_COLUMNS['karat']) ?></label>
  <select class="form-input form-input-small" id="report-karat" name="karat">
    <?= option_html('', $filters['karat'] === null, 'كل العيارات', 'All karats') ?>
    <?php foreach (KARATS as $karat): ?>
      <?= option_html((string) $karat, $filters['karat'] === $karat, $karat . 'K', $karat . 'K') ?>
    <?php endforeach; ?>
  </select>

  <label class="visually-hidden" for="report-type"><?= label_html(REPORT_COLUMNS['type']) ?></label>
  <select class="form-input form-input-small" id="report-type" name="type">
    <?= option_html('', $filters['type'] === null, 'كل الأنواع', 'All types') ?>
    <?php foreach ($choices['types'] as $type): ?>
      <?= option_html($type['key'], $filters['type'] === $type['key'], $type['name_ar'], $type['name_en']) ?>
    <?php endforeach; ?>
  </select>

  <label class="visually-hidden" for="report-status"><?= label_html(REPORT_COLUMNS['status']) ?></label>
  <select class="form-input form-input-small" id="report-status" name="status">
    <?php foreach (REPORT_STATUS_LABELS as $value => [$label_ar, $label_en]): ?>
      <?= option_html($value, $filters['status'] === $value, $label_ar, $label_en) ?>
    <?php endforeach; ?>
  </select>

  <button type="submit" class="button button-primary button-small" data-filter-submit><?= translated('common.filter') ?></button>
  <?php if ($filters_active): ?>
    <a class="button button-ghost button-small" href="/reports.php" id="report-clear"><?= icon('x') ?><?= bilingual('مسح الفلاتر', 'Clear filters') ?></a>
  <?php endif; ?>
</form>

<!-- What this report covers (also printed at the top of the paper copy) -->
<p class="report-scope small-text muted-text" id="report-scope">
  <?= bilingual('النطاق:', 'Scope:') ?>
  <?php
  $scope = [];
  foreach ($choices['branches'] as $branch) {
      if ($filters['branch_id'] === (int) $branch['id']) {
          $scope[] = bilingual_field($branch, 'name');
      }
  }
  if ($filters['branch_id'] === null) {
      $scope[] = bilingual('كل الفروع', 'All branches');
  }
  $scope[] = $filters['karat'] === null ? bilingual('كل العيارات', 'All karats') : '<span class="num">' . $filters['karat'] . 'K</span>';
  $scope[] = $filters['type'] === null ? bilingual('كل الأنواع', 'All types') : item_type_label($choices['types'], $filters['type']);
  $scope[] = label_html(REPORT_STATUS_LABELS[$filters['status']]);
  echo implode(' · ', $scope);
  ?>
  · <?= bilingual('حتى', 'As of') ?> <?= format_date_time(date('c')) ?>
  <?php if ($report['rate'] !== null): ?>
    · <?= bilingual('سعر 24K:', '24K rate:') ?> <span class="ltr num"><?= format_fils_as_bhd_display((int) $report['rate']['price_per_unit_fils']) ?></span> <?= bilingual('د.ب/غ', 'BHD/g') ?>
    (<?= format_date_time($report['rate']['fetched_at']) ?>)
  <?php endif; ?>
</p>

<?php if ($summary['count'] === 0): ?>
  <div class="panel" id="report-empty">
    <?php render_empty_state('package', 'لا توجد قطع تطابق الفلاتر', 'No items match the filters',
        'غيّر الفلاتر أو امسحها، أو سجّل قطعًا جديدة من صفحة المخزون.', 'Change or clear the filters, or register items on the Inventory page.'); ?>
  </div>
<?php else: ?>

<!-- ---------- Summary ---------- -->
<section class="dashboard-stats section" aria-label="<?= tx('الملخص', 'Summary') ?>" data-ar-title="الملخص" data-en-title="Summary">
  <?php
  $status_hint = [];
  foreach ($statuses as $status) {
      $status_hint[] = '<span class="num">' . $summary['status_' . $status] . '</span> ' . label_html(REPORT_STATUS_LABELS[$status]);
  }
  render_stat_card('package', 'عدد القطع', 'Items', '<span class="ltr">' . $summary['count'] . '</span>', implode(' · ', $status_hint), '', 'report-items');
  render_stat_card('scale', 'إجمالي الوزن', 'Total weight',
      grams_html($summary['weight_mg']) . bilingual('غ', 'g', 'span', 'stat-card-unit'), '', '', 'report-weight');

  if (!$report['unsold_only']) {
      render_stat_card('coins', 'القيمة التقديرية للذهب', 'Estimated gold value', '—',
          bilingual('تُحسب للقطع غير المباعة فقط', 'Given for unsold items only'), '', 'report-value');
  } elseif ($summary['gold_value_fils'] === null) {
      render_stat_card('coins', 'القيمة التقديرية للذهب', 'Estimated gold value', '—',
          bilingual('لا يتوفر سعر ذهب بعد', 'No gold rate is available yet'), 'danger', 'report-value');
  } else {
      $fresh = $report['rate_status'] === 'fresh';
      render_stat_card('coins', 'القيمة التقديرية للذهب', 'Estimated gold value',
          bhd_html($summary['gold_value_fils']) . bilingual('د.ب', 'BHD', 'span', 'stat-card-unit'),
          $fresh ? bilingual('قيمة الذهب الخام فقط (بدون مصنعية أو ضريبة أو هامش)', 'Raw gold value only (no making charges, VAT or margin)')
                 : bilingual('بآخر سعر محفوظ، وهو قديم', 'At the last saved rate, which is out of date'),
          $fresh ? '' : 'warning', 'report-value');
  }

  if ($can_view_cost) {
      render_stat_card('receipt-text', 'تكلفة المخزون', 'Inventory cost',
          bhd_html($summary['cost_fils']) . bilingual('د.ب', 'BHD', 'span', 'stat-card-unit'),
          bilingual('سعر الشراء للقطع في التقرير', 'Purchase cost of the items in this report'), '', 'report-cost');
  }

  $oldest_age = $report['oldest'] === [] ? null : (int) $report['oldest'][0]['age_days'];
  render_stat_card('clock', 'متوسط عمر المخزون', 'Average stock age',
      $summary['average_age_days'] === null ? '—' : '<span class="ltr">' . $summary['average_age_days'] . '</span>' . bilingual('يوم', 'days', 'span', 'stat-card-unit'),
      $oldest_age === null ? bilingual('لا توجد قطع غير مباعة', 'No unsold items')
          : bilingual('أقدم قطعة:', 'Oldest item:') . ' <span class="num">' . $oldest_age . '</span> ' . bilingual('يوم', 'days'),
      '', 'report-age');
  ?>
</section>

<?php if ($branch_comparison): ?>
<!-- ---------- By branch ---------- -->
<section class="panel dashboard-panel report-section section" id="report-branch-section">
  <div class="section-title-row">
    <?= bilingual('المخزون حسب الفرع', 'Stock by branch', 'h2', 'section-title') ?>
    <?= export_button('branch', $filters) ?>
  </div>
  <?php
  $rows = [];
  foreach ($report['by_branch'] as $totals) {
      $name = tx($totals['branch']['name_ar'], $totals['branch']['name_en']);
      $rows[] = ['label' => bilingual_field($totals['branch'], 'name'), 'value' => $totals['weight_mg'],
                 'value_html' => grams_html($totals['weight_mg']) . ' ' . bilingual('غ', 'g'), 'tooltip' => tooltip_text($name, $totals)];
  }
  render_bar_chart('chart-branch', 'الوزن حسب الفرع (غ)', 'Weight by branch (g)', $rows);
  ?>
  <details class="report-details report-table"><summary><?= bilingual('عرض الجدول', 'Show the table') ?></summary>
  <div class="table-wrapper">
    <table class="data-table" id="table-branch">
      <thead>
        <tr>
          <th scope="col"><?= label_html(REPORT_COLUMNS['branch']) ?></th>
          <?php render_total_headers($can_view_cost, $report['unsold_only']); ?>
          <?php foreach ($statuses as $status): ?><th scope="col"><?= label_html(REPORT_STATUS_LABELS[$status]) ?></th><?php endforeach; ?>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($report['by_branch'] as $totals): ?>
          <tr>
            <th scope="row"><?= bilingual_field($totals['branch'], 'name') ?>
              <?php if (!$totals['branch']['is_active']): ?><span class="badge badge-neutral"><?= bilingual('موقوف', 'Inactive') ?></span><?php endif; ?></th>
            <?php render_total_cells($totals, $summary['weight_mg'], $can_view_cost, $report['unsold_only']); ?>
            <?php foreach ($statuses as $status): ?><td class="num"><?= $totals['status_' . $status] ?></td><?php endforeach; ?>
          </tr>
        <?php endforeach; ?>
      </tbody>
      <tfoot>
        <tr>
          <th scope="row"><?= translated('common.total') ?></th>
          <?php render_total_cells($summary, $summary['weight_mg'], $can_view_cost, $report['unsold_only']); ?>
          <?php foreach ($statuses as $status): ?><td class="num"><?= $summary['status_' . $status] ?></td><?php endforeach; ?>
        </tr>
      </tfoot>
    </table>
  </div>
  </details>
</section>
<?php endif; ?>

<div class="report-grid section">
  <!-- ---------- By karat ---------- -->
  <section class="panel dashboard-panel report-section" id="report-karat-section">
    <div class="section-title-row">
      <?= bilingual('المخزون حسب العيار', 'Stock by karat', 'h2', 'section-title') ?>
      <?= export_button('karat', $filters) ?>
    </div>
    <?php
    $rows = [];
    foreach ($report['by_karat'] as $karat => $totals) {
        $rows[] = ['label' => '<span class="num">' . $karat . 'K</span>', 'value' => $totals['weight_mg'],
                   'value_html' => grams_html($totals['weight_mg']) . ' ' . bilingual('غ', 'g'), 'tooltip' => tooltip_text($karat . 'K', $totals)];
    }
    render_bar_chart('chart-karat', 'الوزن حسب العيار (غ)', 'Weight by karat (g)', $rows);
    ?>
    <details class="report-details report-table"><summary><?= bilingual('عرض الجدول', 'Show the table') ?></summary>
    <div class="table-wrapper">
      <table class="data-table" id="table-karat">
        <thead>
          <tr>
            <th scope="col"><?= label_html(REPORT_COLUMNS['karat']) ?></th>
            <?php render_total_headers($can_view_cost, $report['unsold_only']); ?>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($report['by_karat'] as $karat => $totals): ?>
            <tr>
              <th scope="row" class="num"><?= $karat ?>K</th>
              <?php render_total_cells($totals, $summary['weight_mg'], $can_view_cost, $report['unsold_only']); ?>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    </details>
  </section>

  <!-- ---------- Stock age ---------- -->
  <section class="panel dashboard-panel report-section" id="report-age-section">
    <div class="section-title-row">
      <?= bilingual('عمر المخزون (غير المباع)', 'Stock age (unsold)', 'h2', 'section-title') ?>
      <?= export_button('age', $filters) ?>
    </div>
    <?php if (!in_array('available', $statuses, true) && !in_array('in_transit', $statuses, true) && !in_array('pending_inspection', $statuses, true)): ?>
      <?php render_empty_state('clock', 'عمر المخزون للقطع غير المباعة فقط', 'Stock age covers unsold items only',
          'اختر حالة غير "مباع" لرؤية عمر المخزون.', 'Choose a status other than "Sold" to see the stock age.'); ?>
    <?php else: ?>
      <?php
      $unsold_weight = array_sum(array_column($report['by_age'], 'weight_mg'));
      $rows = [];
      foreach ($report['by_age'] as $band => $totals) {
          $rows[] = ['label' => label_html(AGE_BAND_LABELS[$band]), 'value' => $totals['count'],
                     'value_html' => '<span class="num">' . $totals['count'] . '</span> ' . bilingual('قطعة', 'items'),
                     'tooltip' => tooltip_text(label_text(AGE_BAND_LABELS[$band]), $totals)];
      }
      render_bar_chart('chart-age', 'عدد القطع حسب العمر', 'Items by age', $rows);
      ?>
      <details class="report-details report-table"><summary><?= bilingual('عرض الجدول', 'Show the table') ?></summary>
      <div class="table-wrapper">
        <table class="data-table" id="table-age">
          <thead>
            <tr>
              <th scope="col"><?= label_html(REPORT_COLUMNS['age']) ?></th>
              <?php render_total_headers($can_view_cost, $report['unsold_only']); ?>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($report['by_age'] as $band => $totals): ?>
              <tr>
                <th scope="row"><?= label_html(AGE_BAND_LABELS[$band]) ?></th>
                <?php render_total_cells($totals, $unsold_weight, $can_view_cost, $report['unsold_only']); ?>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      </details>
    <?php endif; ?>
  </section>
</div>

<!-- ---------- By item type ---------- -->
<section class="panel dashboard-panel report-section section" id="report-type-section">
  <div class="section-title-row">
    <?= bilingual('المخزون حسب نوع القطعة', 'Stock by item type', 'h2', 'section-title') ?>
    <?= export_button('type', $filters) ?>
  </div>
  <?php
  $rows = [];
  foreach ($report['by_type'] as $key => $totals) {
      [$name_ar, $name_en] = get_item_type_names($choices['types'], (string) $key);
      $rows[] = ['label' => bilingual($name_ar, $name_en), 'value' => $totals['count'],
                 'value_html' => '<span class="num">' . $totals['count'] . '</span> ' . bilingual('قطعة', 'items'),
                 'tooltip' => tooltip_text(tx($name_ar, $name_en), $totals)];
  }
  render_bar_chart('chart-type', 'عدد القطع حسب النوع', 'Items by type', $rows);
  ?>
  <details class="report-details report-table"><summary><?= bilingual('عرض الجدول', 'Show the table') ?></summary>
  <div class="table-wrapper">
    <table class="data-table" id="table-type">
      <thead>
        <tr>
          <th scope="col"><?= label_html(REPORT_COLUMNS['type']) ?></th>
          <?php render_total_headers($can_view_cost, $report['unsold_only']); ?>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($report['by_type'] as $key => $totals): ?>
          <tr>
            <th scope="row"><?= item_type_label($choices['types'], (string) $key) ?></th>
            <?php render_total_cells($totals, $summary['weight_mg'], $can_view_cost, $report['unsold_only']); ?>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  </details>
</section>

<!-- ---------- The oldest unsold items ---------- -->
<section class="panel dashboard-panel report-section section" id="report-oldest-section">
  <div class="section-title-row">
    <?= bilingual('أقدم 20 قطعة غير مباعة', 'The 20 oldest unsold items', 'h2', 'section-title') ?>
    <?= export_button('oldest', $filters) ?>
  </div>
  <?php if ($report['oldest'] === []): ?>
    <?php render_empty_state('package', 'لا توجد قطع غير مباعة', 'No unsold items'); ?>
  <?php else: ?>
    <div class="table-wrapper">
      <table class="data-table" id="table-oldest">
        <thead>
          <tr>
            <?php foreach (['code', 'type', 'description', 'karat', 'weight', 'branch', 'status', 'registered', 'age_days'] as $key): ?>
              <th scope="col"><?= label_html(REPORT_COLUMNS[$key]) ?></th>
            <?php endforeach; ?>
            <?php if ($can_view_cost): ?><th scope="col"><?= label_html(REPORT_COLUMNS['cost']) ?></th><?php endif; ?>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($report['oldest'] as $item): ?>
            <tr>
              <td><a class="code-text ltr" href="/item.php?id=<?= (int) $item['id'] ?>"><?= escape_html($item['code']) ?></a></td>
              <td><?= item_type_label($choices['types'], $item['item_type']) ?></td>
              <td><?= bilingual_field($item, 'description') ?></td>
              <td class="num"><?= (int) $item['karat'] ?>K</td>
              <td class="num"><?= grams_html((int) $item['weight_mg']) ?></td>
              <td><?= bilingual_field($item, 'branch_name') ?></td>
              <td><?= status_badge('status', $item['status']) ?></td>
              <td><?= format_date($item['created_at']) ?></td>
              <td class="num"><?= (int) $item['age_days'] ?></td>
              <?php if ($can_view_cost): ?><td class="num"><?= bhd_html((int) $item['cost_fils']) ?></td><?php endif; ?>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php
$download_sections = [['summary', tx('ملخص المؤشرات', 'Key figures')], ['charts', tx('الرسوم البيانية', 'Charts')]];
if ($branch_comparison) {
    $download_sections[] = ['table:branch', tx('المخزون حسب الفرع', 'Stock by branch')];
}
foreach ([['karat', 'المخزون حسب العيار', 'Stock by karat'], ['age', 'عمر المخزون', 'Stock age'], ['type', 'المخزون حسب النوع', 'Stock by item type']] as [$key, $ar, $en]) {
    $download_sections[] = ['table:' . $key, tx($ar, $en)];
}
$download_sections[] = ['details', tx('قائمة القطع المطابقة', 'Matching items')];
$download_query = ['status' => $filters['status']] + array_filter(['karat' => $filters['karat'], 'type' => $filters['type']], fn ($v) => $v !== null);
render_report_download_dialog($account, 'inventory', ['تقرير المخزون الحالي', 'Current inventory report'], branch_scope_chip($choices['branches'], $filters['branch_id']),
    bilingual('المخزون كما هو الآن', 'Stock as it is now'), $download_sections, $download_query);
render_app_end(['/assets/js/reports.js', '/assets/js/list-filters.js', '/assets/js/chart-tip.js', '/assets/js/report-download.js']);
