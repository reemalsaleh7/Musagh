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

render_app_start($account, '/gold-prices.php', 'Gold Prices');
render_page_header('أسعار الذهب', 'Gold Prices',
    'أسعار الذهب العالمية المباشرة بالدينار البحريني لكل غرام، تتحدّث تلقائيًا.',
    'Live international gold prices in Bahraini dinars per gram, updated automatically.');
?>
<div class="gold-prices-layout">
  <?php render_gold_rate_panel($account, GOLD_PRICES_AUTO_CHECK_SECONDS); ?>

  <section class="panel gold-calculator">
    <?= bilingual('حاسبة قيمة الذهب', 'Gold value calculator', 'h2', 'section-title') ?>
    <?= bilingual('بنفس طريقة تسعير المحل: سعر العيار = سعر 24K × العيار ÷ 24.',
        'Same method as the shop\'s pricing: karat rate = 24K rate × karat ÷ 24.', 'p', 'muted-text small-text') ?>

    <form class="gold-calculator-form" method="get" action="/gold-prices.php">
      <div class="form-field">
        <label class="form-label" for="field-weight"><?= bilingual('الوزن (غ)', 'Weight (g)') ?></label>
        <input class="form-input" id="field-weight" name="weight" type="text" dir="ltr" inputmode="decimal" maxlength="9"
               value="<?= escape_html($input['weight_text']) ?>" placeholder="10.000">
      </div>
      <div class="form-field">
        <label class="form-label" for="field-karat"><?= bilingual('العيار', 'Karat') ?></label>
        <select class="form-input" id="field-karat" name="karat">
          <?php foreach (KARATS as $karat): ?>
            <option value="<?= $karat ?>" <?= $karat === $input['karat'] ? 'selected' : '' ?>><?= $karat ?>K</option>
          <?php endforeach; ?>
        </select>
      </div>
      <button type="submit" class="button button-primary"><?= bilingual('احسب', 'Calculate') ?></button>
    </form>

    <?php if ($input['submitted'] && $input['weight_mg'] === null): ?>
      <p class="field-error" role="alert"><?= bilingual('أدخل وزنًا صحيحًا بالغرام (حتى 3 أرقام عشرية).', 'Enter a valid weight in grams (up to 3 decimals).') ?></p>
    <?php elseif ($input['submitted'] && $estimate === null): ?>
      <?= bilingual('يظهر الحساب عندما يتوفر سعر ذهب حقيقي ومحدّث.', 'The calculation appears when a real, up-to-date gold price is available.', 'p', 'muted-text small-text') ?>
    <?php elseif ($estimate !== null): ?>
      <?php $totals = $estimate['totals']; ?>
      <dl class="price-breakdown" id="gold-estimate">
        <div><dt><?= bilingual('سعر الغرام المستخدم', 'Rate used per gram') ?> (<?= $input['karat'] ?>K)</dt><dd class="num ltr"><?= format_fils_as_bhd($estimate['karat_rate_fils']) ?></dd></div>
        <div><dt><?= bilingual('قيمة الذهب الخام', 'Raw gold value') ?> (<?= format_mg_as_grams($input['weight_mg']) ?> <?= tx('غ', 'g') ?>)</dt><dd class="num ltr"><?= format_fils_as_bhd($totals['gold_fils']) ?></dd></div>
        <div><dt><?= translated('price.making') ?></dt><dd class="num ltr"><?= format_fils_as_bhd($totals['making_fils']) ?></dd></div>
        <div><dt><?= translated('price.fees') ?></dt><dd class="num ltr"><?= format_fils_as_bhd($totals['fees_fils']) ?></dd></div>
        <div><dt><?= translated('price.vat') ?></dt><dd class="num ltr"><?= format_fils_as_bhd($totals['vat_fils']) ?></dd></div>
        <div class="price-total"><dt><?= translated('price.total') ?></dt><dd class="num ltr"><?= format_fils_as_bhd($totals['total_fils']) ?> <?= tx('د.ب', 'BHD') ?></dd></div>
      </dl>
      <?= bilingual('المصنعية والرسوم والضريبة من إعدادات المحل الافتراضية. هذا تقدير للتوضيح فقط؛ سعر البيع يُحسب عند المسح بأحدث سعر وبإعدادات القطعة.',
          'Making charges, fees and VAT use the shop\'s default settings. For illustration only; the sale price is calculated at scan time with the latest rate and the item\'s own settings.',
          'p', 'muted-text small-text') ?>
    <?php endif; ?>
  </section>
</div>
<?php
render_app_end(['/assets/js/gold-rate.js']);
