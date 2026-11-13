<?php
/*
 * Shop manager: pricing settings (FR07) and the live gold rate (FR17).
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/views/gold_rate_panel.php';
require_once __DIR__ . '/../src/shop_settings.php';

$account = require_capability_page('settings');
$settings = get_shop_settings((int) $account['shop_id']);

const MAKING_BASIS_LABELS = [
    'per_gram'     => ['لكل غرام (د.ب/غ)', 'Per gram (BHD/g)'],
    'per_item'     => ['مبلغ ثابت للقطعة (د.ب)', 'Fixed per item (BHD)'],
    'percent_gold' => ['نسبة من قيمة الذهب (%)', '% of gold value'],
];

/** Example: 10 g of 21K gold priced with the saved settings, only when a fresh real rate exists. */
function build_price_example(array $settings, int $max_age_hours): ?array
{
    $rate = get_latest_gold_rate();
    if (get_gold_rate_status($rate, $max_age_hours) !== 'fresh') {
        return null;
    }
    $item = [
        'weight_mg'    => 10000,
        'making_basis' => $settings['making_basis'],
        'making_value' => (int) $settings['making_value'],
        'fees_fils'    => (int) $settings['fees_default_fils'],
    ];
    $line = price_item_line($item, karat_rate_from_24k((int) $rate['price_per_unit_fils'], 21));
    return price_quote([$line], 0, get_tax_rule($settings))['totals'];
}

$example = build_price_example($settings, (int) $settings['rate_max_age_hours']);
$form_values = [
    'making_basis'       => $settings['making_basis'],
    'making_value'       => format_making_value_for_input($settings['making_basis'], (int) $settings['making_value']),
    'fees_default'       => format_fils_as_bhd((int) $settings['fees_default_fils']),
    'tax_enabled'        => (bool) $settings['tax_enabled'],
    'tax_rate_percent'   => format_bp_as_percent((int) $settings['tax_rate_bp']),
    'tax_base'           => $settings['tax_base'],
    'rate_max_age_hours' => (string) $settings['rate_max_age_hours'],
];

render_app_start($account, '/settings.php', 'Settings');
render_page_header('الإعدادات', 'Settings',
    'إعدادات التسعير الافتراضية للمحل وسعر الذهب المستخدم.', 'Default pricing settings for the shop and the gold rate used.');
?>
<div class="settings-layout">
  <form class="panel settings-form" id="pricing-form" data-values="<?= escape_html(json_encode($form_values)) ?>" novalidate>
    <?= bilingual('إعدادات التسعير', 'Pricing settings', 'h2', 'section-title') ?>

    <?= bilingual('المصنعية الافتراضية', 'Default making charges', 'h3', 'form-section-title') ?>
    <div class="form-grid">
      <div class="form-field">
        <label class="form-label" for="field-making_basis"><?= bilingual('طريقة الحساب', 'Charged') ?></label>
        <select class="form-input" id="field-making_basis" name="making_basis">
          <?php foreach (MAKING_BASIS_LABELS as $basis => [$label_ar, $label_en]): ?>
            <option value="<?= $basis ?>" data-ar="<?= escape_html($label_ar) ?>" data-en="<?= escape_html($label_en) ?>"><?= escape_html(tx($label_ar, $label_en)) ?></option>
          <?php endforeach; ?>
        </select>
        <p class="field-error" role="alert"></p>
      </div>
      <?php render_form_field('making_value', 'القيمة', 'Value', 'text', 'dir="ltr" inputmode="decimal" maxlength="12"'); ?>
    </div>

    <?= bilingual('الرسوم والضريبة', 'Fees and tax', 'h3', 'form-section-title') ?>
    <div class="form-grid">
      <?php render_form_field('fees_default', 'رسوم إضافية افتراضية للقطعة (د.ب)', 'Default additional fees per item (BHD)', 'text', 'dir="ltr" inputmode="decimal" maxlength="12"'); ?>
      <?php render_form_field('tax_rate_percent', 'نسبة ضريبة القيمة المضافة %', 'VAT rate %', 'text', 'dir="ltr" inputmode="decimal" maxlength="6"'); ?>
      <div class="form-field">
        <label class="form-label" for="field-tax_base"><?= bilingual('تُحسب الضريبة على', 'VAT is charged on') ?></label>
        <select class="form-input" id="field-tax_base" name="tax_base">
          <option value="value_add" data-ar="المصنعية والرسوم فقط (بعد الخصم)" data-en="Making charges and fees only (after discount)"><?= tx('المصنعية والرسوم فقط (بعد الخصم)', 'Making charges and fees only (after discount)') ?></option>
          <option value="full" data-ar="كامل السعر (بعد الخصم)" data-en="The full price (after discount)"><?= tx('كامل السعر (بعد الخصم)', 'The full price (after discount)') ?></option>
        </select>
        <p class="field-error" role="alert"></p>
      </div>
      <div class="form-field form-field-switch">
        <?php render_switch('tax_enabled', 'تطبيق ضريبة القيمة المضافة', 'Apply VAT'); ?>
      </div>
    </div>

    <?= bilingual('سعر الذهب والمرتجعات', 'Gold rate and returns', 'h3', 'form-section-title') ?>
    <div class="form-grid">
      <?php render_form_field('rate_max_age_hours', 'أقصى عمر لسعر الذهب (ساعات)', 'Maximum gold rate age (hours)', 'text', 'dir="ltr" inputmode="numeric" maxlength="3"'); ?>
      <div class="form-field">
        <span class="form-label"><?= bilingual('مدة الإرجاع', 'Return period') ?></span>
        <p class="read-only-value"><?= bilingual('3 أيام (72 ساعة) من تأكيد البيع — سياسة المحل', '3 days (72 hours) from sale confirmation — shop policy') ?></p>
      </div>
    </div>

    <div class="form-actions">
      <button type="submit" class="button button-primary"><?= translated('common.save') ?></button>
    </div>
  </form>

  <div class="settings-side">
    <?php render_gold_rate_panel($account); ?>

    <section class="panel price-example">
      <?= bilingual('مثال بالإعدادات المحفوظة: قطعة 10 غ عيار 21', 'Example with the saved settings: 10 g of 21K', 'h2', 'section-title') ?>
      <?php if ($example === null): ?>
        <?= bilingual('يظهر المثال عندما يتوفر سعر ذهب حقيقي ومحدّث.', 'The example appears when a real, up-to-date gold price is available.', 'p', 'muted-text small-text') ?>
      <?php else: ?>
        <dl class="price-breakdown">
          <div><dt><?= translated('price.gold') ?></dt><dd class="num ltr"><?= format_fils_as_bhd($example['gold_fils']) ?></dd></div>
          <div><dt><?= translated('price.making') ?></dt><dd class="num ltr"><?= format_fils_as_bhd($example['making_fils']) ?></dd></div>
          <div><dt><?= translated('price.fees') ?></dt><dd class="num ltr"><?= format_fils_as_bhd($example['fees_fils']) ?></dd></div>
          <div><dt><?= translated('price.vat') ?></dt><dd class="num ltr"><?= format_fils_as_bhd($example['vat_fils']) ?></dd></div>
          <div class="price-total"><dt><?= translated('price.total') ?></dt><dd class="num ltr"><?= format_fils_as_bhd($example['total_fils']) ?> <?= tx('د.ب', 'BHD') ?></dd></div>
        </dl>
        <?= bilingual('تقدير للتوضيح فقط؛ سعر البيع يُحسب عند المسح بأحدث سعر.', 'For illustration only; the sale price is calculated at scan time with the latest rate.', 'p', 'muted-text small-text') ?>
      <?php endif; ?>
    </section>
  </div>
</div>
<?php
render_app_end(['/assets/js/gold-rate.js', '/assets/js/settings.js']);
