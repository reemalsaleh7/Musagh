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
require_once __DIR__ . '/../report_periods.php';   // REPORT_PERIOD_LABELS

/**
 * Recorded movement kinds (src/inventory_movements.php): name, and which time, branch and values are used.
 */
const MOVEMENT_KIND_LABELS = [
    'registered'        => [['تسجيل قطع', 'Registered'],
                            ['وقت التسجيل · الفرع الحالي · القيم الحالية', 'Registration time · current branch · current values']],
    'sold'              => [['مبيعات', 'Sold'],
                            ['وقت الفاتورة · فرع البيع · القيم المحفوظة في الفاتورة', 'Invoice time · selling branch · values saved on the invoice']],
    'dispatched'        => [['تحويلات مُرسلة', 'Transfers dispatched'],
                            ['وقت الإرسال · الفرع المرسِل', 'Dispatch time · sending branch']],
    'received'          => [['تحويلات مستلمة', 'Transfers received'],
                            ['وقت الاستلام (أو حل المشكلة كـ"مستلم") · الفرع المستلِم', 'Receipt time (or issue resolved as received) · receiving branch']],
    'transfer_returned' => [['تحويلات أُعيدت للمصدر', 'Transfers returned to source'],
                            ['وقت حل المشكلة · الفرع المرسِل', 'Issue resolution time · sending branch']],
    'refunded'          => [['استردادات مكتملة', 'Refunds completed'],
                            ['وقت الاسترداد · فرع الإرجاع · القيم المحفوظة في الفاتورة', 'Refund time · returning branch · values saved on the invoice']],
];

/** Movements this report includes, for the coverage list. */
const MOVEMENTS_AVAILABLE = [
    'registrations' => [['تسجيل القطع', 'Item registrations'],
                        ['يُحفظ وقت تسجيل كل قطعة مرة واحدة ولا يتغير.', 'Each item\'s registration time is saved once and never changes.']],
    'sales'         => [['المبيعات', 'Sales'],
                        ['من الفواتير: وقت البيع والعيار والنوع والوزن كما حُفظت في كل سطر.', 'From the invoices: time of sale, and karat, type and weight as saved on each line.']],
    'transfers'     => [['التحويلات بين الفروع', 'Transfers between branches'],
                        ['الإرسال والاستلام والإعادة للمصدر بأوقاتها. العيار والنوع والوزن هي القيم الحالية للقطعة.',
                         'Dispatch, receipt and return to source with their times. Karat, type and weight are the item\'s current values.']],
    'returns'       => [['الاستردادات', 'Refunds'],
                        ['كل استرداد مكتمل بوقته، وهل أُعيدت القطعة للمخزون أو أُرسلت للفحص.', 'Every completed refund with its time, and whether the item went back into stock or to inspection.']],
];

/**
 * Movements this report does NOT include, and why. Shown as "Not available" instead of a zero,
 * so a missing record is never mistaken for "nothing happened".
 */
const MOVEMENTS_NOT_AVAILABLE = [
    'inspection_release' => [['إعادة القطع المفحوصة للمخزون', 'Inspected items released back into stock'],
                      ['لا يُحفظ وقت الإفراج عن القطعة بعد الفحص، فلا يمكن وضعه في فترة بدقة.',
                       'The time an item is released after inspection is not saved, so it cannot be placed in a period reliably.']],
    'adjustments' => [['تسويات المخزون (فقد، تلف، صهر، جرد)', 'Inventory adjustments (loss, damage, melting, stock count)'],
                      ['لا يوجد في النظام مكان لتسجيلها بعد.', 'The system has no place to record them yet.']],
    'balances'    => [['رصيد أول المدة وآخرها', 'Opening and closing stock balances'],
                      ['تحتاج كل الحركات، ومنها الإفراج بعد الفحص والتسويات، فلا يُعرض رصيد غير مؤكد.',
                       'They need every movement, including releases after inspection and adjustments, so an unverified balance is never presented.']],
];

/** One cell: count, and weight in grams under it. */
function movement_cell_html(array $totals): string
{
    return '<span class="num">' . $totals['count'] . '</span> '
        . ($totals['count'] > 0 ? '<div class="small-text muted-text ltr num">' . format_mg_as_grams($totals['weight_mg']) . ' ' . tx('غ', 'g') . '</div>' : '');
}

/** A table with one row per group ($rows: [name_html, totals per kind]) and one column per movement kind. */
function render_movement_table(string $id, array $name_label, array $rows): void
{
    ?>
    <div class="table-wrapper">
      <table class="data-table" id="<?= escape_html($id) ?>">
        <thead>
          <tr>
            <th scope="col"><?= bilingual($name_label[0], $name_label[1]) ?></th>
            <?php foreach (MOVEMENT_KINDS as $kind): ?>
              <th scope="col"><?= bilingual(MOVEMENT_KIND_LABELS[$kind][0][0], MOVEMENT_KIND_LABELS[$kind][0][1]) ?></th>
            <?php endforeach; ?>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($rows as [$name_html, $totals]): ?>
            <tr>
              <th scope="row"><?= $name_html ?></th>
              <?php foreach (MOVEMENT_KINDS as $kind): ?>
                <td><?= movement_cell_html($totals[$kind]) ?></td>
              <?php endforeach; ?>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php
}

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
