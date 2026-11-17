<?php
/*
 * Shared pieces for the report tabs and the inventory movements report (reports-movements.php,
 * reports-movements-export.php): tabs, period labels, what the report covers, and a column chart
 * for registrations over time.
 *
 * Column chart (dataviz rules): change over time -> columns on one baseline, one series and one
 * colour (burgundy), no legend (the title names the measure), 4 px rounded tops, at most 24 px
 * wide with a 2 px gap, a tooltip on every column, selective date labels (first, last and a few
 * in between), and a table with every number under the chart. Time runs left to right in both
 * languages, like the dates themselves.
 */

require_once __DIR__ . '/components.php';

const REPORT_PERIOD_LABELS = [
    'today'      => ['اليوم', 'Today'],
    'this_week'  => ['هذا الأسبوع', 'This week'],
    'this_month' => ['هذا الشهر', 'This month'],
    'last_month' => ['الشهر الماضي', 'Last month'],
    'this_year'  => ['هذه السنة', 'This year'],
    'custom'     => ['فترة مخصصة', 'Custom range'],
];

/**
 * Movements this report does NOT include, and why. Shown as "Not available" instead of a zero,
 * so a missing record is never mistaken for "nothing happened".
 */
const MOVEMENTS_NOT_AVAILABLE = [
    'sales'       => [['المبيعات', 'Sales'],
                      ['تُضاف عندما تسجّل وحدة البيع كل عملية بيع بوقتها وقيم القطعة وقت البيع.',
                       'Added once the sales module records every sale with its time and the item\'s values at the time of sale.']],
    'transfers'   => [['التحويلات بين الفروع', 'Transfers between branches'],
                      ['تُضاف عندما تسجّل وحدة التحويلات كل نقل بوقت الإرسال والاستلام.',
                       'Added once the transfers module records every move with its dispatch and receipt times.']],
    'returns'     => [['المرتجعات', 'Returns'],
                      ['تُضاف عندما تسجّل وحدة المرتجعات كل استرداد ومتى أُعيدت القطعة للمخزون.',
                       'Added once the returns module records every refund and when the item went back into stock.']],
    'adjustments' => [['تسويات المخزون (فقد، تلف، صهر، جرد)', 'Inventory adjustments (loss, damage, melting, stock count)'],
                      ['لا يوجد في النظام مكان لتسجيلها بعد.', 'The system has no place to record them yet.']],
    'balances'    => [['رصيد أول المدة وآخرها', 'Opening and closing stock balances'],
                      ['لا تُعرض إلا عندما تُسجَّل كل الحركات أعلاه بشكل موثوق، حتى لا يظهر رصيد غير مؤكد.',
                       'Shown only once every movement above is recorded reliably, so an unverified balance is never presented.']],
];

/** The two report tabs: current inventory (snapshot) and inventory movements (period). */
function render_report_tabs(string $current): void
{
    $tabs = [
        ['/reports.php', 'current', 'المخزون الحالي', 'Current inventory', 'صورة حالية', 'Snapshot now'],
        ['/reports-movements.php', 'movements', 'حركة المخزون', 'Inventory movements', 'خلال فترة', 'During a period'],
    ];
    ?>
    <nav class="report-tabs no-print" aria-label="<?= tx('أنواع التقارير', 'Report types') ?>" data-ar-title="أنواع التقارير" data-en-title="Report types">
      <?php foreach ($tabs as [$href, $key, $label_ar, $label_en, $hint_ar, $hint_en]): ?>
        <a class="report-tab<?= $key === $current ? ' is-current' : '' ?>" href="<?= $href ?>"<?= $key === $current ? ' aria-current="page"' : '' ?>>
          <?= bilingual($label_ar, $label_en, 'span', 'report-tab-label') ?>
          <?= bilingual($hint_ar, $hint_en, 'span', 'report-tab-hint') ?>
        </a>
      <?php endforeach; ?>
    </nav>
    <?php
}

/** "2026-03" -> ["مارس 2026", "Mar 2026"]; a day "2026-03-11" stays as the date in both languages. */
function bucket_label_pair(string $bucket): array
{
    if (strlen($bucket) === 10) {
        return [$bucket, $bucket];
    }
    $months_ar = ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'];
    $months_en = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    $month = (int) substr($bucket, 5, 2) - 1;
    return [$months_ar[$month] . ' ' . substr($bucket, 0, 4), $months_en[$month] . ' ' . substr($bucket, 0, 4)];
}

/** The bucket label in the page language (plain text, for tooltips and CSV files). */
function bucket_label(string $bucket): string
{
    [$arabic, $english] = bucket_label_pair($bucket);
    return tx($arabic, $english);
}

/**
 * Columns over time. $timeline: [bucket => ['count' => int, 'weight_mg' => int]].
 * Labels under the chart: the first and last bucket and about five in between.
 */
function render_column_chart(string $id, string $title_ar, string $title_en, array $timeline): void
{
    $buckets = array_keys($timeline);
    $max = max(1, ...array_map(fn ($totals) => $totals['count'], array_values($timeline) ?: [['count' => 0]]));
    $step = max(1, (int) ceil(count($buckets) / 6));
    ?>
    <figure class="column-chart" id="<?= escape_html($id) ?>" style="--columns: <?= max(1, count($buckets)) ?>">
      <?= bilingual($title_ar, $title_en, 'figcaption', 'bar-chart-title') ?>
      <div class="column-chart-scale small-text muted-text">
        <?= bilingual('الأعلى:', 'Highest:') ?> <span class="num"><?= max(array_column($timeline, 'count') ?: [0]) ?></span> <?= bilingual('قطعة', 'items') ?>
      </div>
      <ol class="column-chart-plot" dir="ltr" aria-label="<?= escape_html(tx($title_ar, $title_en)) ?>">
        <?php foreach ($timeline as $bucket => $totals): ?>
          <?php $percent = $totals['count'] <= 0 ? 0 : max(2, (int) round($totals['count'] * 100 / $max)); ?>
          <li class="column-chart-column" style="--column-percent: <?= $percent ?>"
              title="<?= escape_html(bucket_label((string) $bucket) . ': ' . $totals['count'] . ' ' . tx('قطعة', 'items') . ' · '
                  . format_mg_as_grams($totals['weight_mg']) . ' ' . tx('غ', 'g')) ?>">
            <span class="column-chart-bar"></span>
          </li>
        <?php endforeach; ?>
      </ol>
      <div class="column-chart-axis" dir="ltr">
        <?php foreach ($buckets as $index => $bucket): ?>
          <?php $show = $index === 0 || $index === count($buckets) - 1 || ($index % $step === 0 && count($buckets) - 1 - $index >= $step / 2); ?>
          <?php
          $tick = '';
          if ($show) {
              [$tick_ar, $tick_en] = bucket_label_pair((string) $bucket);
              $tick = strlen((string) $bucket) === 10 ? escape_html(substr((string) $bucket, 5)) : bilingual($tick_ar, $tick_en);
          }
          ?>
          <span class="column-chart-tick num"><?= $tick ?></span>
        <?php endforeach; ?>
      </div>
    </figure>
    <?php
}
