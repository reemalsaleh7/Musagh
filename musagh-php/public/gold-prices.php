<?php
/*
 * Gold Prices (FR17): live international gold prices in Bahraini dinars per gram for
 * 24K, 22K, 21K, 18K and 14K, with the last update time, for shop managers and branch accounts.
 *
 * - The panel (src/views/gold_rate_panel.php + assets/js/gold-rate.js) checks /api/gold-rate.php
 *   every 60 seconds; the server calls the provider only when the saved price is 10 minutes old.
 * - The calculator below uses the existing pricing code unchanged (src/pricing.php):
 *   gold rate = 24K rate x karat / 24, then the shop's default making charges, fees and VAT,
 *   each shown on its own line so the raw gold value is never mixed with the other charges.
 *   It works as a plain GET form (no JavaScript needed).
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/views/gold_rate_panel.php';
require_once __DIR__ . '/../src/shop_settings.php';

const GOLD_PRICES_AUTO_CHECK_SECONDS = 60;

$account = require_capability_page('view_gold_prices');
$settings = get_shop_settings((int) $account['shop_id']);

/** Reads the calculator form. Returns ['weight_text', 'karat', 'weight_mg' (null when invalid), 'submitted']. */
function read_calculator_input(): array
{
    $weight_text = mb_substr(trim((string) ($_GET['weight'] ?? '')), 0, 12);
    $karat = (int) ($_GET['karat'] ?? 21);
    $weight_mg = $weight_text === '' ? null : parse_grams_to_mg($weight_text);
    return [
        'weight_text' => $weight_text,
        'karat'       => in_array($karat, KARATS, true) ? $karat : 21,
        'weight_mg'   => $weight_mg !== null && $weight_mg > 0 ? $weight_mg : null,
        'submitted'   => $weight_text !== '',
    ];
}

/**
 * Price breakdown with the existing pricing code, or null when there is no fresh real rate.
 * Returns ['karat_rate_fils', 'totals' => price_quote totals].
 */
function calculate_gold_estimate(array $input, array $settings): ?array
{
    $rate = get_latest_gold_rate();
    if ($input['weight_mg'] === null || get_gold_rate_status($rate, (int) $settings['rate_max_age_hours']) !== 'fresh') {
        return null;
    }
    $karat_rate = karat_rate_from_24k((int) $rate['price_per_unit_fils'], $input['karat']);
    $line = price_item_line([
        'weight_mg'    => $input['weight_mg'],
        'making_basis' => $settings['making_basis'],
        'making_value' => (int) $settings['making_value'],
        'fees_fils'    => (int) $settings['fees_default_fils'],
    ], $karat_rate);
    return ['karat_rate_fils' => $karat_rate, 'totals' => price_quote([$line], 0, get_tax_rule($settings))['totals']];
}

$input = read_calculator_input();
$estimate = calculate_gold_estimate($input, $settings);
$history = list_gold_rate_history(30);
$latest_rate = get_latest_gold_rate();

render_app_start($account, '/gold-prices.php', 'Gold Prices');
?>
<header class="gold-dash-head">
  <?= bilingual('أسعار الذهب', 'Gold prices', 'h1', 'page-title') ?>
  <p class="gold-dash-unit"><?= bilingual('كل الأسعار بالدينار البحريني لكل غرام (د.ب / غرام)', 'All prices in Bahraini dinars per gram (BHD / gram)') ?></p>
</header>

<?php // Current prices: status, last update, Refresh, one row of karat cards (src/views/gold_rate_panel.php + gold-rate.js) ?>
<?php render_gold_rate_panel($account, GOLD_PRICES_AUTO_CHECK_SECONDS); ?>

<div class="gold-dash-grid">
  <?php // Main chart: the recorded history when there is one; otherwise today's prices by karat (never invented history) ?>
  <section class="panel gold-chart-panel" id="gold-chart-panel" aria-labelledby="gold-chart-title"
           data-history="<?= escape_html(json_encode($history)) ?>"
           data-rate24="<?= $latest_rate === null ? '' : (int) $latest_rate['price_per_unit_fils'] ?>">
    <div class="gold-chart-head">
      <h2 class="section-title" id="gold-chart-title"></h2>
      <div class="gold-chart-controls">
        <label class="visually-hidden" for="gold-chart-karat"><?= bilingual('العيار', 'Karat') ?></label>
        <select class="form-input form-input-small" id="gold-chart-karat" hidden>
          <?php foreach (DISPLAY_KARATS as $karat): ?><option value="<?= $karat ?>"<?= $karat === 21 ? ' selected' : '' ?>><?= $karat ?>K</option><?php endforeach; ?>
        </select>
        <div class="gold-chart-periods" role="group" id="gold-chart-periods" hidden aria-label="<?= escape_html(tx('الفترة', 'Period')) ?>">
          <button type="button" class="button button-outline button-small" data-hours="24" aria-pressed="false"><?= bilingual('24 ساعة', '24 h') ?></button>
          <button type="button" class="button button-outline button-small" data-hours="168" aria-pressed="false"><?= bilingual('7 أيام', '7 days') ?></button>
          <button type="button" class="button button-outline button-small" data-hours="720" aria-pressed="false"><?= bilingual('30 يومًا', '30 days') ?></button>
        </div>
      </div>
    </div>
    <p class="gold-chart-note muted-text small-text" id="gold-chart-note"></p>
    <div class="gold-chart" id="gold-chart"></div>
    <details class="gold-chart-table-wrap">
      <summary><?= bilingual('عرض الأرقام', 'Show the numbers') ?></summary>
      <div class="table-wrapper"><table class="data-table compact-table" id="gold-chart-table"><thead><tr><th scope="col"></th><th scope="col"></th></tr></thead><tbody></tbody></table></div>
    </details>
  </section>

  <?php // Calculator: weight + karat -> raw gold value, at once in the browser with the same rule as the server
        // (karat rate = 24K x karat / 24, rounded to the fils; value = weight x rate). Without JavaScript the form still works. ?>
  <section class="panel gold-calculator" aria-labelledby="gold-calc-title">
    <h2 class="section-title" id="gold-calc-title"><?= bilingual('حاسبة قيمة الذهب', 'Gold value calculator') ?></h2>
    <form class="gold-calculator-form" method="get" action="/gold-prices.php" id="gold-calc-form" novalidate>
      <div class="form-field">
        <label class="form-label" for="field-weight"><?= bilingual('الوزن (غ)', 'Weight (g)') ?></label>
        <input class="form-input" id="field-weight" name="weight" type="text" dir="ltr" inputmode="decimal" maxlength="9" autocomplete="off"
               value="<?= escape_html($input['weight_text']) ?>" placeholder="10.000" aria-describedby="gold-calc-error">
      </div>
      <div class="form-field">
        <label class="form-label" for="field-karat"><?= bilingual('العيار', 'Karat') ?></label>
        <select class="form-input" id="field-karat" name="karat">
          <?php foreach (KARATS as $karat): ?>
            <option value="<?= $karat ?>" <?= $karat === $input['karat'] ? 'selected' : '' ?>><?= $karat ?>K</option>
          <?php endforeach; ?>
        </select>
      </div>
      <noscript><button type="submit" class="button button-primary"><?= bilingual('احسب', 'Calculate') ?></button></noscript>
    </form>
    <p class="field-error" id="gold-calc-error" role="alert"><?= $input['submitted'] && $input['weight_mg'] === null ? escape_html(tx('أدخل وزنًا صحيحًا بالغرام (حتى 3 أرقام عشرية).', 'Enter a valid weight in grams (up to 3 decimals).')) : '' ?></p>
    <div class="gold-calc-result" id="gold-calc-result" aria-live="polite">
      <span class="gold-calc-label"><?= bilingual('قيمة الذهب الخام', 'Raw gold value') ?></span>
      <span class="gold-calc-value"><bdi dir="ltr" class="num" id="gold-calc-value"><?= $estimate !== null ? format_fils_as_bhd_display($estimate['totals']['gold_fils']) : '—' ?></bdi> <?= bilingual('د.ب', 'BHD', 'span', 'gold-calc-unit') ?></span>
      <span class="gold-calc-detail muted-text small-text" id="gold-calc-detail"><?= $estimate !== null ? escape_html(tx('سعر الغرام ', 'Rate per gram ') . $input['karat'] . 'K: ' . format_fils_as_bhd_display($estimate['karat_rate_fils'])) : '' ?></span>
    </div>
    <p class="muted-text small-text" id="gold-calc-unavailable"<?= $input['submitted'] && $input['weight_mg'] !== null && $estimate === null ? '' : ' hidden' ?>><?= bilingual('يظهر الحساب عندما يتوفر سعر ذهب حقيقي ومحدّث.', 'The calculation appears when a real, up-to-date gold price is available.') ?></p>
    <?php if ($estimate !== null): ?>
      <?php $totals = $estimate['totals']; ?>
      <?php // The fuller estimate with the shop's default charges, as before, on demand ?>
      <details class="gold-calc-more">
        <summary><?= bilingual('تقدير السعر مع المصنعية والرسوم والضريبة', 'Estimate with making charges, fees and VAT') ?></summary>
        <dl class="price-breakdown" id="gold-estimate">
          <div><dt><?= bilingual('سعر الغرام المستخدم', 'Rate used per gram') ?> (<?= $input['karat'] ?>K)</dt><dd class="num ltr"><?= format_fils_as_bhd_display($estimate['karat_rate_fils']) ?></dd></div>
          <div><dt><?= bilingual('قيمة الذهب الخام', 'Raw gold value') ?> (<?= format_mg_as_grams($input['weight_mg']) ?> <?= tx('غ', 'g') ?>)</dt><dd class="num ltr"><?= format_fils_as_bhd_display($totals['gold_fils']) ?></dd></div>
          <div><dt><?= translated('price.making') ?></dt><dd class="num ltr"><?= format_fils_as_bhd_display($totals['making_fils']) ?></dd></div>
          <div><dt><?= translated('price.fees') ?></dt><dd class="num ltr"><?= format_fils_as_bhd_display($totals['fees_fils']) ?></dd></div>
          <div><dt><?= translated('price.vat') ?></dt><dd class="num ltr"><?= format_fils_as_bhd_display($totals['vat_fils']) ?></dd></div>
          <div class="price-total"><dt><?= translated('price.total') ?></dt><dd class="num ltr"><?= format_fils_as_bhd_display($totals['total_fils']) ?> <?= tx('د.ب', 'BHD') ?></dd></div>
        </dl>
        <?= bilingual('من إعدادات المحل الافتراضية، للتوضيح فقط؛ سعر البيع يُحسب عند المسح بأحدث سعر وبإعدادات القطعة.',
            'From the shop\'s default settings, for illustration only; the sale price is calculated at scan time with the latest rate and the item\'s own settings.',
            'p', 'muted-text small-text') ?>
      </details>
    <?php endif; ?>
  </section>
</div>
<?php
render_app_end(['/assets/js/gold-rate.js', '/assets/js/gold-prices.js']);
