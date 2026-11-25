<?php
/*
 * Shared labels and the bar chart for the inventory reports (reports.php, reports-export.php).
 *
 * Bar chart (dataviz rules): one series per chart, so one colour (burgundy) and no legend: the
 * chart title names the measure. Horizontal bars, 14 px thick, growing from one baseline at the
 * start of the line (right in Arabic, left in English) with a 4 px rounded end. The value is
 * printed at the bar's tip in text colours, every row has a tooltip, and the table under each
 * chart carries every number, so nothing depends on colour or hovering.
 */

require_once __DIR__ . '/components.php';

/** Arabic / English names of the age bands (keys of AGE_BANDS). */
const AGE_BAND_LABELS = [
    '0_30'     => ['حتى 30 يومًا', 'Up to 30 days'],
    '31_90'    => ['31 – 90 يومًا', '31 – 90 days'],
    '91_180'   => ['91 – 180 يومًا', '91 – 180 days'],
    '181_365'  => ['181 – 365 يومًا', '181 – 365 days'],
    'over_365' => ['أكثر من سنة', 'Over a year'],
];

/** Arabic / English names of the status filter choices. */
const REPORT_STATUS_LABELS = [
    'stock'              => ['كل المخزون غير المباع', 'All unsold stock'],
    'available'          => ['متاح', 'Available'],
    'in_transit'         => ['في الطريق', 'In transit'],
    'pending_inspection' => ['بانتظار الفحص', 'Awaiting inspection'],
    'sold'               => ['مباع', 'Sold'],
    'all'                => ['كل الحالات (مع المباع)', 'All statuses (including sold)'],
];

/** Column titles shared by the tables and the CSV files. */
const REPORT_COLUMNS = [
    'branch'      => ['الفرع', 'Branch'],
    'karat'       => ['العيار', 'Karat'],
    'type'        => ['النوع', 'Item type'],
    'age'         => ['عمر المخزون', 'Stock age'],
    'items'       => ['عدد القطع', 'Items'],
    'weight'      => ['الوزن (غ)', 'Weight (g)'],
    'share'       => ['النسبة من الوزن', 'Share of weight'],
    'cost'        => ['التكلفة (د.ب)', 'Cost (BHD)'],
    'value'       => ['القيمة التقديرية للذهب (د.ب)', 'Estimated gold value (BHD)'],
    'rate'        => ['سعر الغرام (د.ب)', 'Rate per gram (BHD)'],
    'avg_age'     => ['متوسط العمر (يوم)', 'Average age (days)'],
    'code'        => ['الرمز', 'Code'],
    'description' => ['الوصف', 'Description'],
    'status'      => ['الحالة', 'Status'],
    'registered'  => ['تاريخ التسجيل', 'Registered'],
    'age_days'    => ['العمر (يوم)', 'Age (days)'],
];

/** A label pair in the page language (plain text, for CSV files). */
function label_text(array $pair): string
{
    return tx($pair[0], $pair[1]);
}

/** A label pair as switchable HTML. */
function label_html(array $pair, string $tag = 'span', string $class = ''): string
{
    return bilingual($pair[0], $pair[1], $tag, $class);
}

/** Percentage with one decimal, or "0" for an empty whole. */
function share_text(int $part, int $whole): string
{
    return $whole > 0 ? rtrim(rtrim(number_format($part * 100 / $whole, 1, '.', ''), '0'), '.') : '0';
}

/**
 * A horizontal bar chart in three fixed columns: the name, a calm bar, the value (always at the same place, so values line
 * up and never touch or overlap the bar, in either language). A zero is written as 0 with no bar. Details on hover and on
 * keyboard focus (data-tip, assets/js/chart-tip.js; "title" kept for the plain tooltip).
 * $rows: list of ['label' => HTML, 'value' => int (the measure), 'value_html' => HTML, 'tooltip' => plain text]
 */
function render_bar_chart(string $id, string $title_ar, string $title_en, array $rows): void
{
    $max = max(1, ...array_map(fn ($row) => (int) $row['value'], $rows ?: [['value' => 0]]));
    ?>
    <figure class="bar-chart" id="<?= escape_html($id) ?>">
      <?= bilingual($title_ar, $title_en, 'figcaption', 'bar-chart-title') ?>
      <ul class="bar-chart-rows" aria-label="<?= escape_html(tx($title_ar, $title_en)) ?>"
          data-ar-title="<?= escape_html($title_ar) ?>" data-en-title="<?= escape_html($title_en) ?>">
        <?php foreach ($rows as $row): ?>
          <?php $percent = (int) $row['value'] <= 0 ? 0 : max(1, (int) round((int) $row['value'] * 100 / $max)); ?>
          <li class="bar-chart-row<?= $percent === 0 ? ' is-zero' : '' ?>" title="<?= escape_html($row['tooltip']) ?>" data-tip="<?= escape_html($row['tooltip']) ?>" tabindex="0">
            <span class="bar-chart-label"><?= $row['label'] ?></span>
            <span class="bar-chart-track"><span class="bar-chart-bar" style="--bar-percent: <?= $percent ?>%"></span></span>
            <span class="bar-chart-value"><?= $row['value_html'] ?></span>
          </li>
        <?php endforeach; ?>
      </ul>
    </figure>
    <?php
}

/**
 * Values over time as columns (one per day or month), with a reserved axis line, the highest value written above the
 * plot (never inside it) and sparse date labels. A zero is an empty slot, not a column.
 * $rows: list of [label (plain, e.g. 2026-11-03), value int, display (plain), tooltip (plain)]
 */
function render_value_columns(string $id, string $title_ar, string $title_en, array $rows, string $unit_ar, string $unit_en): void
{
    $max = max(1, ...array_map(fn ($row) => (int) $row[1], $rows ?: [[0, 0]]));
    $highest = $rows === [] ? null : array_reduce($rows, fn ($carry, $row) => $carry === null || $row[1] > $carry[1] ? $row : $carry);
    $step = max(1, (int) ceil(count($rows) / 7));
    ?>
    <figure class="value-columns" id="<?= escape_html($id) ?>">
      <?= bilingual($title_ar, $title_en, 'figcaption', 'bar-chart-title') ?>
      <p class="value-columns-scale small-text muted-text"><?= bilingual('الأعلى: ', 'Highest: ') ?><bdi dir="ltr" class="num"><?= escape_html($highest[2] ?? '0') ?></bdi> <?= bilingual($unit_ar, $unit_en) ?>
        <?php if ($highest !== null && $highest[1] > 0): ?>· <bdi dir="ltr" class="num"><?= escape_html($highest[0]) ?></bdi><?php endif; ?></p>
      <ol class="value-columns-plot" dir="ltr" style="--columns: <?= max(1, count($rows)) ?>" aria-label="<?= escape_html(tx($title_ar, $title_en)) ?>">
        <?php foreach ($rows as [$label, $value, $display, $tip]): ?>
          <?php $percent = $value <= 0 ? 0 : max(2, round($value * 100 / $max, 1)); ?>
          <li class="value-column" data-tip="<?= escape_html($tip) ?>" tabindex="0" aria-label="<?= escape_html($tip) ?>">
            <?php if ($percent > 0): ?><span class="value-column-bar" style="--column-percent: <?= $percent ?>%"></span><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ol>
      <div class="value-columns-axis" dir="ltr" style="--columns: <?= max(1, count($rows)) ?>">
        <?php foreach ($rows as $index => [$label]): ?>
          <span class="num"><?= $index % $step === 0 ? escape_html(strlen($label) === 10 ? substr($label, 8) . '/' . substr($label, 5, 2) : $label) : '' ?></span>
        <?php endforeach; ?>
      </div>
    </figure>
    <?php
}
