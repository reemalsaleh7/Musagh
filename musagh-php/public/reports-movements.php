<?php
/*
 * Shop reports: inventory movements during a period (manager only, capability 'reports').
 *
 * - All recorded movements in the period (Bahrain time): registrations, sales, transfers dispatched,
 *   received and returned to source, and refunds (back in stock / to inspection), by branch, karat,
 *   item type and day or month (src/inventory_movements.php).
 * - Registrations in detail (with cost) below, as before.
 * - Says clearly what it does NOT show (release after inspection, adjustments, opening / closing
 *   balances) and why, instead of showing zeros that look like facts.
 * - Warns when items were edited or moved after registration, because the breakdown uses their
 *   current branch, karat, type and weight.
 * - Periods: today, this week (from Sunday), this month, last month, this year, custom range.
 * - CSV per section (reports-movements-export.php) and a print layout. Read only; own shop only.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/branch_scope.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/views/item_type_views.php';
require_once __DIR__ . '/../src/views/inventory_report_views.php';
require_once __DIR__ . '/../src/views/movement_report_views.php';
require_once __DIR__ . '/../src/inventory_movements.php';
require_once __DIR__ . '/../src/views/report_download.php';

$account = require_capability_page('reports');
$shop_id = (int) $account['shop_id'];
$can_view_cost = account_can($account, 'view_cost');

$choices = get_report_choices($shop_id);
$filters = read_movement_filters($_GET, $choices);
$period = $filters['period'];
$report = build_registration_report($shop_id, $filters, $choices);
$summary = $report['summary'];
$movements = build_movement_report($shop_id, $filters, $choices);

/** The current filters as query parameters (for export links). */
function movement_query(array $filters): array
{
    $query = ['period' => $filters['period']['key']];
    if ($filters['period']['key'] === 'custom') {
        $query['from'] = $filters['period']['from_input'];
        $query['to'] = $filters['period']['to_input'];
    }
    foreach (['branch' => 'branch_id', 'karat' => 'karat', 'type' => 'type'] as $name => $key) {
        if ($filters[$key] !== null) {
            $query[$name] = $filters[$key];
        }
    }
    return $query;
}

function movement_export_button(string $section, array $filters): string
{
    $href = '/reports-movements-export.php?' . http_build_query(['section' => $section] + movement_query($filters));
    return '<a class="button button-ghost button-small no-print" href="' . escape_html($href) . '" download>'
        . icon('arrow-left-right') . bilingual('تصدير CSV', 'Export CSV') . '</a>';
}

function movement_option(string $value, bool $selected, string $label_ar, string $label_en): string
{
    return '<option value="' . escape_html($value) . '"' . ($selected ? ' selected' : '') . ' data-ar="' . escape_html($label_ar)
        . '" data-en="' . escape_html($label_en) . '">' . escape_html(tx($label_ar, $label_en)) . '</option>';
}

/** One table of registrations: a name column, then items, weight, share (and cost). */
function render_registration_table(string $id, array $name_label, array $rows, int $whole_weight, bool $can_view_cost): void
{
    ?>
    <div class="table-wrapper">
      <table class="data-table" id="<?= escape_html($id) ?>">
        <thead>
          <tr>
            <th scope="col"><?= label_html($name_label) ?></th>
            <th scope="col"><?= bilingual('قطع مسجّلة', 'Items registered') ?></th>
            <th scope="col"><?= label_html(REPORT_COLUMNS['weight']) ?></th>
            <th scope="col"><?= label_html(REPORT_COLUMNS['share']) ?></th>
            <?php if ($can_view_cost): ?><th scope="col"><?= label_html(REPORT_COLUMNS['cost']) ?></th><?php endif; ?>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($rows as [$name_html, $totals]): ?>
            <tr>
              <th scope="row"><?= $name_html ?></th>
              <td class="num"><?= $totals['count'] ?></td>
              <td class="num ltr"><?= format_mg_as_grams($totals['weight_mg']) ?></td>
              <td class="num ltr"><?= share_text($totals['weight_mg'], $whole_weight) ?>%</td>
              <?php if ($can_view_cost): ?><td class="num ltr"><?= format_fils_as_bhd_display($totals['cost_fils']) ?></td><?php endif; ?>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php
}

$filters_active = $filters['branch_id'] !== null || $filters['karat'] !== null || $filters['type'] !== null || $period['key'] !== DEFAULT_REPORT_PERIOD;
// Main action: a real PDF file (report-pdf.php). Printing the page stays as a small secondary option.
$header_actions = report_download_button()
    . '<button type="button" class="button button-ghost button-small no-print" data-action="print-report">' . bilingual('طباعة الصفحة', 'Print page') . '</button>';
$shop = get_account_shop($account);

render_app_start($account, '/reports.php', 'Reports');
render_page_header('حركة المخزون', 'Inventory movements',
    'حركات المخزون المسجّلة خلال فترة محددة: التسجيل والبيع والتحويلات والاستردادات، حسب الفرع والعيار والنوع.',
    'Stock movements recorded during a chosen period: registrations, sales, transfers and refunds, by branch, karat and item type.',
    $header_actions);
?>
<h1 class="report-print-title"><?= bilingual('حركة المخزون', 'Inventory movements') ?>
  <?php if ($shop !== null): ?> · <?= bilingual_field($shop, 'name') ?><?php endif; ?></h1>

<?php render_report_tabs('movements'); ?>

<!-- ---------- Filters ---------- -->
<form class="panel filter-bar report-filters no-print" id="movement-filters" method="get" action="/reports-movements.php">
  <label class="visually-hidden" for="movement-period" data-ar="الفترة" data-en="Period"><?= tx('الفترة', 'Period') ?></label>
  <select class="form-input form-input-small" id="movement-period" name="period">
    <?php foreach (REPORT_PERIOD_LABELS as $key => [$label_ar, $label_en]): ?>
      <?= movement_option($key, $period['key'] === $key, $label_ar, $label_en) ?>
    <?php endforeach; ?>
  </select>
  <div class="filter-date" id="movement-custom-dates">
    <label class="small-text muted-text" for="movement-from"><?= translated('common.from') ?></label>
    <input class="form-input form-input-small" id="movement-from" name="from" type="date" value="<?= escape_html($period['from_input']) ?>">
    <label class="small-text muted-text" for="movement-to"><?= translated('common.to') ?></label>
    <input class="form-input form-input-small" id="movement-to" name="to" type="date" value="<?= escape_html($period['to_input']) ?>">
  </div>

  <?= branch_scope_chip($choices['branches'], $filters['branch_id']) ?>
  <label class="visually-hidden" for="movement-karat"><?= label_html(REPORT_COLUMNS['karat']) ?></label>
  <select class="form-input form-input-small" id="movement-karat" name="karat">
    <?= movement_option('', $filters['karat'] === null, 'كل العيارات', 'All karats') ?>
    <?php foreach (KARATS as $karat): ?>
      <?= movement_option((string) $karat, $filters['karat'] === $karat, $karat . 'K', $karat . 'K') ?>
    <?php endforeach; ?>
  </select>
  <label class="visually-hidden" for="movement-type"><?= label_html(REPORT_COLUMNS['type']) ?></label>
  <select class="form-input form-input-small" id="movement-type" name="type">
    <?= movement_option('', $filters['type'] === null, 'كل الأنواع', 'All types') ?>
    <?php foreach ($choices['types'] as $type): ?>
      <?= movement_option($type['key'], $filters['type'] === $type['key'], $type['name_ar'], $type['name_en']) ?>
    <?php endforeach; ?>
  </select>

  <button type="submit" class="button button-primary button-small"><?= translated('common.filter') ?></button>
  <?php if ($filters_active): ?>
    <a class="button button-ghost button-small" href="/reports-movements.php" id="movement-clear"><?= icon('x') ?><?= bilingual('مسح الفلاتر', 'Clear filters') ?></a>
  <?php endif; ?>
</form>

<?php if ($period['custom_invalid']): ?>
  <div class="note note-warning section" id="movement-custom-invalid" role="status">
    <?= icon('info') ?>
    <?= bilingual('للفترة المخصصة اختر تاريخ البداية وتاريخ النهاية. يُعرض "هذا الشهر" بدلًا منها.',
        'For a custom range, choose both a start and an end date. "This month" is shown instead.', 'div') ?>
  </div>
<?php endif; ?>

<!-- The exact period, in Bahrain time (also printed on the paper copy) -->
<p class="report-scope small-text muted-text" id="movement-period-line">
  <strong><?= label_html(REPORT_PERIOD_LABELS[$period['key']]) ?>:</strong>
  <span class="ltr num"><?= $period['start']->format('Y-m-d H:i') ?></span> ←
  <?php if ($period['ends_now']): ?>
    <?= bilingual('الآن', 'now') ?> (<span class="ltr num"><?= $period['end']->format('Y-m-d H:i') ?></span>)
  <?php else: ?>
    <span class="ltr num"><?= $period['end']->modify('-1 second')->format('Y-m-d H:i') ?></span>
  <?php endif; ?>
  <?= bilingual('بتوقيت البحرين', 'Bahrain time') ?>
  · <?= $filters['branch_id'] === null ? bilingual('كل الفروع', 'All branches') : bilingual_field(
      array_values(array_filter($choices['branches'], fn ($b) => (int) $b['id'] === $filters['branch_id']))[0], 'name') ?>
  · <?= $filters['karat'] === null ? bilingual('كل العيارات', 'All karats') : '<span class="num">' . $filters['karat'] . 'K</span>' ?>
  · <?= $filters['type'] === null ? bilingual('كل الأنواع', 'All types') : item_type_label($choices['types'], $filters['type']) ?>
</p>

<!-- What this report is, and what it is not -->
<details class="info-note section" id="movement-scope-note">
  <summary><?= icon('info') ?><?= bilingual('ما الذي يعرضه هذا التقرير؟', 'What does this report show?') ?></summary>
  <?= bilingual(
      'يعرض هذا التقرير الحركات المسجّلة خلال الفترة بوقتها الدقيق، وتُحسب كل حركة مرة واحدة. كل نوع حركة يُعرض منفصلًا ولا تُجمع الأنواع معًا. هذا ليس رصيدًا للمخزون في تاريخ سابق. للمخزون الموجود الآن افتح تبويب "المخزون الحالي".',
      'This report shows the movements recorded during the period with their exact times; each movement is counted once. Each kind is shown separately and kinds are not added together. It is not a stock balance for a past date. For the stock on hand now, open the "Current inventory" tab.',
      'p') ?>
</details>

<?php if ($report['edited_count'] > 0 || $report['moved_count'] > 0): ?>
  <div class="note note-warning section" id="movement-change-warning" role="status">
    <?= icon('info') ?>
    <div>
      <?php if ($report['edited_count'] > 0): ?>
        <div><span class="num"><?= $report['edited_count'] ?></span>
          <?= bilingual('من هذه القطع عُدّلت بعد تسجيلها، وقد يكون تغيّر وزنها أو عيارها أو نوعها. التقرير يعرض القيم الحالية، فقد يختلف التوزيع عن وقت التسجيل.',
              'of these items were edited after registration, so their weight, karat or type may have changed. The report uses the current values, so the breakdown may differ from the time of registration.') ?></div>
      <?php endif; ?>
      <?php if ($report['moved_count'] > 0): ?>
        <div><span class="num"><?= $report['moved_count'] ?></span>
          <?= bilingual('من هذه القطع نُقلت بين الفروع بعد تسجيلها. التوزيع حسب الفرع يعرض فرعها الحالي، وليس الفرع الذي سُجّلت فيه.',
              'of these items were moved between branches after registration. The branch breakdown shows their current branch, not the branch they were registered in.') ?></div>
      <?php endif; ?>
    </div>
  </div>
<?php endif; ?>

<!-- ---------- All recorded movements ---------- -->
<section class="panel dashboard-panel report-section section" id="movement-all-section">
  <div class="section-title-row">
    <?= bilingual('كل الحركات المسجّلة', 'All recorded movements', 'h2', 'section-title') ?>
    <span>
      <?= movement_export_button('movements', $filters) ?>
      <?= movement_export_button('events', $filters) ?>
    </span>
  </div>
  <?php if (!$movements['has_any']): ?>
    <?php render_empty_state('arrow-left-right', 'لا توجد حركات مسجّلة في هذه الفترة', 'No movements were recorded in this period',
        'جرّب فترة أخرى أو امسح الفلاتر.', 'Try another period or clear the filters.'); ?>
  <?php else: ?>
    <div class="table-wrapper">
      <table class="data-table" id="table-movement-kinds">
        <thead>
          <tr>
            <th scope="col"><?= bilingual('الحركة', 'Movement') ?></th>
            <th scope="col"><?= bilingual('العدد', 'Count') ?></th>
            <th scope="col"><?= label_html(REPORT_COLUMNS['weight']) ?></th>
            <th scope="col"><?= bilingual('المصدر', 'Based on') ?></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach (MOVEMENT_KINDS as $kind): ?>
            <?php $totals = $movements['totals'][$kind]; [[$name_ar, $name_en], [$why_ar, $why_en]] = MOVEMENT_KIND_LABELS[$kind]; ?>
            <tr data-kind="<?= $kind ?>">
              <th scope="row"><?= bilingual($name_ar, $name_en) ?>
                <?php if ($kind === 'refunded' && $totals['count'] > 0): ?>
                  <div class="small-text muted-text" id="movement-refund-split">
                    <span class="num"><?= $totals['restocked'] ?></span> <?= bilingual('أُعيدت للمخزون', 'back in stock') ?> ·
                    <span class="num"><?= $totals['inspection'] ?></span> <?= bilingual('للفحص', 'to inspection') ?>
                  </div>
                <?php endif; ?>
              </th>
              <td class="num"><?= $totals['count'] ?></td>
              <td class="num ltr"><?= format_mg_as_grams($totals['weight_mg']) ?></td>
              <td class="small-text muted-text"><?= bilingual($why_ar, $why_en) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <?= bilingual('حسب الفرع', 'By branch', 'h3', 'section-title section') ?>
    <?php render_movement_table('table-movements-branch', ['الفرع', 'Branch'],
        array_map(fn ($row) => [bilingual_field($row['branch'], 'name'), $row['totals']], array_values($movements['by_branch']))); ?>

    <div class="report-stack section">
      <div>
        <?= bilingual('حسب العيار', 'By karat', 'h3', 'section-title') ?>
        <?php
        $rows = [];
        foreach ($movements['by_karat'] as $karat => $totals) {
            $rows[] = ['<span class="num">' . $karat . 'K</span>', $totals];
        }
        render_movement_table('table-movements-karat', ['العيار', 'Karat'], $rows);
        ?>
      </div>
      <div>
        <?= bilingual('حسب النوع', 'By item type', 'h3', 'section-title') ?>
        <?php
        $rows = [];
        foreach ($movements['by_type'] as $key => $totals) {
            $rows[] = [item_type_label($choices['types'], (string) $key), $totals];
        }
        render_movement_table('table-movements-type', ['النوع', 'Item type'], $rows);
        ?>
      </div>
    </div>

    <details class="report-details section">
      <summary><?= $period['granularity'] === 'day' ? bilingual('الحركات حسب اليوم', 'Movements per day') : bilingual('الحركات حسب الشهر', 'Movements per month') ?></summary>
      <?php
      $rows = [];
      foreach ($movements['timeline'] as $bucket => $totals) {
          [$bucket_ar, $bucket_en] = bucket_label_pair((string) $bucket);
          $rows[] = ['<span class="ltr num">' . bilingual($bucket_ar, $bucket_en) . '</span>', $totals];
      }
      render_movement_table('table-movements-timeline', $period['granularity'] === 'day' ? ['التاريخ', 'Date'] : ['الشهر', 'Month'], $rows);
      ?>
    </details>
  <?php endif; ?>
</section>

<?= bilingual('تفاصيل القطع المسجّلة', 'Registrations in detail', 'h2', 'section-title section') ?>

<!-- ---------- Summary ---------- -->
<section class="dashboard-stats section" aria-label="<?= tx('الملخص', 'Summary') ?>" data-ar-title="الملخص" data-en-title="Summary">
  <?php
  render_stat_card('plus', 'قطع مسجّلة في الفترة', 'Items registered in the period', '<span class="ltr">' . $summary['count'] . '</span>',
      bilingual('حسب وقت التسجيل', 'By time of registration'), '', 'movement-items');
  render_stat_card('scale', 'وزن القطع المسجّلة', 'Weight registered',
      '<span class="ltr num">' . format_mg_as_grams($summary['weight_mg']) . '</span>' . bilingual('غ', 'g', 'span', 'stat-card-unit'),
      bilingual('بالوزن الحالي للقطع', 'Using the items\' current weight'), '', 'movement-weight');
  if ($can_view_cost) {
      render_stat_card('receipt-text', 'تكلفة القطع المسجّلة', 'Cost of items registered',
          '<span class="ltr num">' . format_fils_as_bhd_display($summary['cost_fils']) . '</span>' . bilingual('د.ب', 'BHD', 'span', 'stat-card-unit'),
          bilingual('سعر الشراء', 'Purchase cost'), '', 'movement-cost');
  }
  ?>
</section>

<?php if ($summary['count'] === 0): ?>
  <div class="panel section" id="movement-empty">
    <?php render_empty_state('package', 'لم تُسجَّل أي قطعة خلال هذه الفترة', 'No items were registered during this period',
        'جرّب فترة أخرى أو امسح الفلاتر.', 'Try another period or clear the filters.'); ?>
  </div>
<?php else: ?>

<!-- ---------- Over time ---------- -->
<section class="panel dashboard-panel report-section section" id="movement-timeline-section">
  <div class="section-title-row">
    <?= $period['granularity'] === 'day'
        ? bilingual('القطع المسجّلة حسب اليوم', 'Items registered per day', 'h2', 'section-title')
        : bilingual('القطع المسجّلة حسب الشهر', 'Items registered per month', 'h2', 'section-title') ?>
    <?= movement_export_button('timeline', $filters) ?>
  </div>
  <?php
  $period['granularity'] === 'day'
      ? render_column_chart('chart-timeline', 'عدد القطع المسجّلة في كل يوم', 'Items registered each day', $report['timeline'])
      : render_column_chart('chart-timeline', 'عدد القطع المسجّلة في كل شهر', 'Items registered each month', $report['timeline']);
  ?>
  <details class="report-details">
    <summary><?= bilingual('عرض الأرقام', 'Show the numbers') ?></summary>
    <div class="table-wrapper">
      <table class="data-table" id="table-timeline">
        <thead>
          <tr>
            <th scope="col"><?= $period['granularity'] === 'day' ? translated('common.date') : bilingual('الشهر', 'Month') ?></th>
            <th scope="col"><?= bilingual('قطع مسجّلة', 'Items registered') ?></th>
            <th scope="col"><?= label_html(REPORT_COLUMNS['weight']) ?></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($report['timeline'] as $bucket => $totals): ?>
            <?php [$bucket_ar, $bucket_en] = bucket_label_pair((string) $bucket); ?>
            <tr>
              <th scope="row" class="ltr num"><?= bilingual($bucket_ar, $bucket_en) ?></th>
              <td class="num"><?= $totals['count'] ?></td>
              <td class="num ltr"><?= format_mg_as_grams($totals['weight_mg']) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </details>
</section>

<!-- ---------- By branch, karat, type ---------- -->
<section class="panel dashboard-panel report-section section" id="movement-branch-section">
  <div class="section-title-row">
    <?= bilingual('حسب الفرع', 'By branch', 'h2', 'section-title') ?>
    <?= movement_export_button('branch', $filters) ?>
  </div>
  <?php render_registration_table('table-movement-branch', REPORT_COLUMNS['branch'],
      array_map(fn ($totals) => [bilingual_field($totals['branch'], 'name'), $totals], array_values($report['by_branch'])),
      $summary['weight_mg'], $can_view_cost); ?>
</section>

<div class="report-grid section">
  <section class="panel dashboard-panel report-section" id="movement-karat-section">
    <div class="section-title-row">
      <?= bilingual('حسب العيار', 'By karat', 'h2', 'section-title') ?>
      <?= movement_export_button('karat', $filters) ?>
    </div>
    <?php
    $rows = [];
    foreach ($report['by_karat'] as $karat => $totals) {
        $rows[] = ['<span class="num">' . $karat . 'K</span>', $totals];
    }
    render_registration_table('table-movement-karat', REPORT_COLUMNS['karat'], $rows, $summary['weight_mg'], $can_view_cost);
    ?>
  </section>

  <section class="panel dashboard-panel report-section" id="movement-type-section">
    <div class="section-title-row">
      <?= bilingual('حسب النوع', 'By item type', 'h2', 'section-title') ?>
      <?= movement_export_button('type', $filters) ?>
    </div>
    <?php
    $rows = [];
    foreach ($report['by_type'] as $key => $totals) {
        $rows[] = [item_type_label($choices['types'], (string) $key), $totals];
    }
    render_registration_table('table-movement-type', REPORT_COLUMNS['type'], $rows, $summary['weight_mg'], $can_view_cost);
    ?>
  </section>
</div>

<p class="no-print section">
  <?= movement_export_button('items', $filters) ?>
  <span class="small-text muted-text"><?= bilingual('قائمة كل القطع المسجّلة في الفترة، مع وقت التسجيل وهل عُدّلت أو نُقلت.',
      'Every item registered in the period, with its registration time and whether it was edited or moved.') ?></span>
</p>
<?php endif; ?>

<!-- ---------- Not included ---------- -->
<section class="panel dashboard-panel report-section section" id="movement-not-available">
  <?= bilingual('ما يشمله هذا التقرير وما لا يشمله', 'What this report includes and does not include', 'h2', 'section-title') ?>
  <ul class="coverage-list">
    <?php foreach (MOVEMENTS_AVAILABLE as $key => [[$name_ar, $name_en], [$why_ar, $why_en]]): ?>
      <li class="coverage-item" data-movement="<?= $key ?>">
        <span class="badge badge-success"><?= icon('check') ?><?= bilingual('متاح', 'Available') ?></span>
        <div>
          <?= bilingual($name_ar, $name_en, 'strong') ?>
          <?= bilingual($why_ar, $why_en, 'p', 'small-text muted-text') ?>
        </div>
      </li>
    <?php endforeach; ?>
    <?php foreach (MOVEMENTS_NOT_AVAILABLE as $key => [[$name_ar, $name_en], [$why_ar, $why_en]]): ?>
      <li class="coverage-item" data-movement="<?= $key ?>">
        <span class="badge badge-neutral"><?= icon('x') ?><?= bilingual('غير متاح', 'Not available') ?></span>
        <div>
          <?= bilingual($name_ar, $name_en, 'strong') ?>
          <?= bilingual($why_ar, $why_en, 'p', 'small-text muted-text') ?>
        </div>
      </li>
    <?php endforeach; ?>
  </ul>
</section>
<?php
$download_sections = [['summary', tx('ملخص المؤشرات', 'Key figures')], ['charts', tx('الرسوم البيانية', 'Charts')]];
foreach ([['kinds', 'كل الحركات المسجّلة', 'All recorded movements'], ['branch', 'الحركات حسب الفرع', 'Movements by branch'], ['karat', 'الحركات حسب العيار', 'Movements by karat'],
          ['type', 'الحركات حسب النوع', 'Movements by item type'], ['timeline', 'الحركات حسب الفترة', 'Movements over time']] as [$key, $ar, $en]) {
    $download_sections[] = ['table:' . $key, tx($ar, $en)];
}
$download_sections[] = ['details', tx('تفاصيل حركة المخزون', 'Movement details')];
render_report_download_dialog($account, 'movements', ['تقرير حركة المخزون', 'Inventory movements report'], branch_scope_chip($choices['branches'], $filters['branch_id']),
    label_html(REPORT_PERIOD_LABELS[$period['key']]) . ' · <bdi dir="ltr" class="num">' . $period['start']->format('Y-m-d') . ' – '
    . ($period['ends_now'] ? $period['end'] : $period['end']->modify('-1 second'))->format('Y-m-d') . '</bdi>',
    $download_sections, array_diff_key(movement_query($filters), ['branch' => 1]));
render_app_end(['/assets/js/reports.js', '/assets/js/chart-tip.js', '/assets/js/report-download.js']);
