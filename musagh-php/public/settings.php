<?php
/*
 * Shop manager: pricing settings (FR07) and the live gold rate (FR17).
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/views/gold_rate_panel.php';
require_once __DIR__ . '/../src/shop_settings.php';
require_once __DIR__ . '/../src/cash_register.php';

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

require_once __DIR__ . '/../src/views/branding_views.php';
$shop_logo = $account['role'] === 'manager' ? resolve_logo((int) $account['shop_id'], null) : null;
require_once __DIR__ . '/../src/theme.php';
$shop_theme = $account['role'] === 'manager' ? get_shop_theme((int) $account['shop_id']) : null;

render_app_start($account, '/settings.php', 'Settings');
render_page_header('الإعدادات', 'Settings');
?>
<?php if ($account['role'] === 'manager' && (branding_schema_ready() || theme_schema_ready())): ?>
  <?php // Shop identity: the logo (sidebar of the manager and the branches, customer display) and the colour theme ?>
  <section class="panel logo-panel shop-identity" aria-labelledby="shop-identity-title">
    <h2 class="section-title" id="shop-identity-title"><?= bilingual('هوية المحل', 'Shop identity') ?></h2>
    <?php if (branding_schema_ready()): ?><?php render_logo_control('shop', null, $shop_logo, null, 'شعار المحل', 'Shop logo'); ?><?php endif; ?>
    <?php require_once __DIR__ . '/../src/invoice_identity.php'; ?>
    <?php if (invoice_identity_ready()): ?>
      <?php $shop_stamp = shop_stamp((int) $account['shop_id']); ?>
      <?php // The shop's real stamp: uploaded and previewed here, printed on NEW invoices only while switched on ?>
      <div class="stamp-control" id="shop-stamp" data-stamp-control>
        <div class="logo-control-text">
          <h3 class="logo-control-title"><?= bilingual('ختم المحل', 'Shop stamp') ?></h3>
          <p class="logo-control-state" data-stamp-state><?= $shop_stamp === null ? bilingual('لم يُرفع ختم. مكان الختم في الفواتير يبقى فارغًا.', 'No stamp uploaded. The stamp area on invoices stays empty.')
              : ($shop_stamp['enabled'] ? bilingual('يُطبع على الفواتير الجديدة.', 'Printed on new invoices.') : bilingual('مرفوع، لكنه لا يُطبع على الفواتير.', 'Uploaded, but not printed on invoices.')) ?></p>
          <p class="logo-control-hint"><?= bilingual('PNG أو JPEG أو WebP حتى 10 ميغابايت، ويُفضّل بخلفية شفافة. الفواتير الصادرة تحتفظ بنسختها ولا تتغير.', 'PNG, JPEG or WebP up to 10 MB, preferably with a transparent background. Issued invoices keep their own copy and never change.') ?></p>
        </div>
        <div class="stamp-preview" aria-hidden="true">
          <?php if ($shop_stamp !== null): ?><img src="<?= escape_html($shop_stamp['url']) ?>" alt=""><?php else: ?><span class="stamp-empty"><?= bilingual('لا يوجد ختم', 'No stamp') ?></span><?php endif; ?>
        </div>
        <div class="logo-control-actions">
          <label class="button button-outline button-small" for="stamp-file"><?= icon('download') ?><?= $shop_stamp === null ? bilingual('رفع الختم', 'Upload stamp') : bilingual('استبدال الختم', 'Replace stamp') ?></label>
          <input class="visually-hidden" type="file" id="stamp-file" accept="image/png,image/jpeg,image/webp" data-stamp-file>
          <?php if ($shop_stamp !== null): ?>
            <label class="switch-row stamp-switch"><?= bilingual('طباعة الختم على الفواتير الجديدة', 'Print the stamp on new invoices') ?>
              <span class="switch-control"><input type="checkbox" class="switch" data-stamp-enabled<?= $shop_stamp['enabled'] ? ' checked' : '' ?>>
                <?= bilingual('مفعّلة', 'On', 'span', 'switch-on') ?><?= bilingual('مطفأة', 'Off', 'span', 'switch-off') ?></span></label>
            <button type="button" class="button button-ghost button-small danger-text" data-stamp-remove><?= icon('x') ?><?= bilingual('إزالة الختم', 'Remove stamp') ?></button>
          <?php endif; ?>
          <button type="button" class="button button-outline button-small" data-stamp-design-open aria-expanded="false" aria-controls="stamp-designer"><?= icon('sparkles') ?><?= bilingual('تصميم ختم', 'Design a stamp') ?></button>
          <a class="button button-ghost button-small" href="/invoice-preview.php"><?= icon('receipt-text') ?><?= bilingual('معاينة الفاتورة', 'Preview the invoice') ?></a>
        </div>
        <?php
        // Stamp designer (assets/js/stamp.js): a round stamp with a transparent background, drawn from the shop's SAVED
        // Arabic and English names and CR (nothing typed in, nothing invented). Previewed here; "Approve" stores it like
        // an uploaded stamp and switches printing on for new invoices.
        $stamp_shop = get_database_connection()->prepare('SELECT name_ar, name_en, cr_number FROM shops WHERE id = :id');
        $stamp_shop->execute(['id' => (int) $account['shop_id']]);
        $stamp_shop = $stamp_shop->fetch();
        ?>
        <div class="stamp-designer" id="stamp-designer" data-stamp-designer hidden
             data-name-ar="<?= escape_html($stamp_shop['name_ar']) ?>" data-name-en="<?= escape_html($stamp_shop['name_en']) ?>" data-cr="<?= escape_html($stamp_shop['cr_number']) ?>">
          <div class="stamp-designer-preview logo-bg-checker" data-stamp-design-preview aria-label="<?= escape_html(tx('معاينة الختم', 'Stamp preview')) ?>" role="img"></div>
          <div class="stamp-designer-controls">
            <h4 class="logo-bg-title"><?= bilingual('تصميم ختم من بيانات المحل', 'Design a stamp from the shop details') ?></h4>
            <dl class="stamp-designer-data">
              <div><dt><?= bilingual('الاسم بالعربي', 'Arabic name') ?></dt><dd dir="rtl"><?= escape_html($stamp_shop['name_ar']) ?></dd></div>
              <div><dt><?= bilingual('الاسم بالإنجليزي', 'English name') ?></dt><dd><bdi dir="ltr"><?= escape_html($stamp_shop['name_en']) ?></bdi></dd></div>
              <div><dt><?= bilingual('السجل التجاري', 'CR') ?></dt><dd><bdi dir="ltr"><?= escape_html($stamp_shop['cr_number']) ?></bdi></dd></div>
            </dl>
            <p class="logo-control-hint"><?= bilingual('يُرسم من البيانات المحفوظة للمحل. تأكد أنه يناسب الاستخدام الرسمي قبل اعتماده.', 'Drawn from the shop\'s saved details. Make sure it suits official use before approving it.') ?></p>
            <fieldset class="stamp-colors">
              <legend class="form-label"><?= bilingual('لون الختم', 'Stamp colour') ?></legend>
              <?php foreach ([['#1e4fa0', 'أزرق', 'Blue'], ['#7a1f2b', 'عنابي', 'Burgundy'], ['#1f6b45', 'أخضر', 'Green'], ['#1f2328', 'أسود', 'Black']] as $i => [$hex, $ar, $en]): ?>
                <label class="stamp-color"><input type="radio" name="stamp_color" value="<?= $hex ?>"<?= $i === 0 ? ' checked' : '' ?>>
                  <span class="stamp-color-dot" style="background-color: <?= $hex ?>" aria-hidden="true"></span><?= bilingual($ar, $en) ?></label>
              <?php endforeach; ?>
              <label class="stamp-color"><input type="radio" name="stamp_color" value="custom"> <?= bilingual('لون آخر', 'Other') ?>
                <input type="color" value="#5b2a86" data-stamp-custom-color aria-label="<?= escape_html(tx('لون آخر للختم', 'Another stamp colour')) ?>"></label>
            </fieldset>
            <div class="logo-trim-actions">
              <button type="button" class="button button-primary button-small" data-stamp-design-approve><?= icon('check') ?><?= bilingual('اعتماد وتفعيل للفواتير الجديدة', 'Approve and use on new invoices') ?></button>
              <button type="button" class="button button-ghost button-small" data-stamp-design-cancel><?= bilingual('إلغاء', 'Cancel') ?></button>
            </div>
          </div>
        </div>
        <p class="msg" data-stamp-message role="status"></p>
      </div>
    <?php endif; ?>
    <?php if (theme_schema_ready()): ?>
      <div class="theme-control" data-theme-control data-primary="<?= escape_html($shop_theme['primary'] ?? '') ?>" data-accent="<?= escape_html($shop_theme['accent'] ?? '') ?>"
           data-logo-url="<?= escape_html($shop_logo['url'] ?? '') ?>"
           data-logo-palette="<?= escape_html(json_encode($shop_logo ? (read_logo_meta($shop_logo['file'])['palette'] ?? []) : [])) ?>">
        <div class="theme-head">
          <h3 class="logo-control-title"><?= bilingual('ألوان المحل', 'Shop colours') ?></h3>
          <details class="settings-explain"><summary><?= bilingual('أين تظهر الألوان؟', 'Where do the colours show?') ?></summary>
            <p class="logo-control-hint"><?= bilingual('تظهر للمدير وكل الفروع: القائمة والإطار وعناوين الجداول والأزرار. المحتوى يبقى أبيض محايدًا، وألوان الحالات (أخضر، أحمر، كهرماني، أزرق) لا تتغير.',
                'Shown to the manager and every branch: menu, frame, table headers and buttons. Content stays white and neutral; status colours (green, red, amber, blue) never change.') ?></p></details>
        </div>
        <div class="theme-actions">
          <button type="button" class="button button-outline button-small" data-theme-suggest><?= icon('sparkles') ?><?= bilingual('اقتراح من الشعار', 'Suggest from the logo') ?></button>
          <button type="button" class="button button-outline button-small" data-theme-customize aria-expanded="false" aria-controls="theme-fields"><?= bilingual('تخصيص الألوان', 'Customize colors') ?></button>
          <button type="button" class="button button-ghost button-small" data-theme-reset><?= bilingual('إعادة ألوان مُصاغ', 'Reset to Musagh') ?></button>
        </div>
        <?php // The original logo's colours (read at upload, before any background removal), reusable as the shop colour ?>
        <div class="theme-swatches" data-logo-swatches hidden>
          <span class="theme-swatches-label"><?= bilingual('ألوان الشعار الأصلي:', 'Original logo colours:') ?></span>
        </div>
        <div class="theme-options" data-theme-options role="radiogroup" aria-label="<?= escape_html(tx('اقتراحات الألوان', 'Colour suggestions')) ?>" hidden></div>
        <div class="theme-fields" id="theme-fields" data-theme-fields hidden>
          <div class="form-field"><label class="form-label" for="theme-primary-hex"><?= bilingual('لون المحل', 'Shop colour') ?></label>
            <div class="theme-color-row"><input type="color" data-theme-primary aria-label="<?= escape_html(tx('اختيار لون المحل', 'Pick the shop colour')) ?>">
              <input class="form-input" id="theme-primary-hex" data-theme-primary-hex dir="ltr" maxlength="7" autocomplete="off" spellcheck="false"></div></div>
          <div class="form-field"><label class="form-label" for="theme-accent-hex"><?= bilingual('اللون المميز', 'Accent colour') ?></label>
            <div class="theme-color-row"><input type="color" data-theme-accent aria-label="<?= escape_html(tx('اختيار اللون المميز', 'Pick the accent colour')) ?>">
              <input class="form-input" id="theme-accent-hex" data-theme-accent-hex dir="ltr" maxlength="7" autocomplete="off" spellcheck="false"></div>
            <label class="theme-auto"><input type="checkbox" data-theme-accent-auto> <?= bilingual('تلقائي', 'Automatic') ?></label></div>
        </div>
        <p class="theme-readability" data-theme-status></p>
        <details class="theme-contrast">
          <summary><?= bilingual('تفاصيل التباين', 'Contrast details') ?></summary>
          <ul class="theme-checks" data-theme-checks aria-label="<?= escape_html(tx('فحص القراءة', 'Readability check')) ?>"></ul>
        </details>
        <p class="msg" data-theme-note role="status"></p>
        <button type="button" class="button button-outline button-small" data-theme-fix hidden><?= bilingual('استخدم الألوان المقروءة المقترحة', 'Use the suggested readable colours') ?></button>
        <p class="msg" data-theme-message role="status"></p>
        <div class="theme-footer">
          <button type="button" class="button button-ghost button-small" data-theme-cancel hidden><?= bilingual('إلغاء المعاينة', 'Cancel preview') ?></button>
          <button type="button" class="button button-primary button-small" data-theme-apply disabled><?= bilingual('تطبيق الثيم', 'Apply theme') ?></button>
        </div>
      </div>
    <?php endif; ?>
  </section>
<?php endif; ?>
<div class="settings-layout">
  <form class="panel settings-form" id="pricing-form" data-values="<?= escape_html(json_encode($form_values)) ?>" novalidate>
    <?= bilingual('إعدادات التسعير', 'Pricing settings', 'h2', 'section-title') ?>

    <?php // Three numbered steps in one short form, saved together ?>
    <h3 class="form-section-title settings-step"><span class="settings-step-number num" aria-hidden="true">1</span><?= bilingual('المصنعية الافتراضية', 'Default making charges') ?></h3>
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

    <h3 class="form-section-title settings-step"><span class="settings-step-number num" aria-hidden="true">2</span><?= bilingual('الرسوم والضريبة', 'Fees and tax') ?></h3>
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

    <h3 class="form-section-title settings-step"><span class="settings-step-number num" aria-hidden="true">3</span><?= bilingual('سعر الذهب والمرتجعات', 'Gold rate and returns') ?></h3>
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
          <div><dt><?= translated('price.gold') ?></dt><dd class="num ltr"><?= format_fils_as_bhd_display($example['gold_fils']) ?></dd></div>
          <div><dt><?= translated('price.making') ?></dt><dd class="num ltr"><?= format_fils_as_bhd_display($example['making_fils']) ?></dd></div>
          <div><dt><?= translated('price.fees') ?></dt><dd class="num ltr"><?= format_fils_as_bhd_display($example['fees_fils']) ?></dd></div>
          <div><dt><?= translated('price.vat') ?></dt><dd class="num ltr"><?= format_fils_as_bhd_display($example['vat_fils']) ?></dd></div>
          <div class="price-total"><dt><?= translated('price.total') ?></dt><dd class="num ltr"><?= format_fils_as_bhd_display($example['total_fils']) ?> <?= tx('د.ب', 'BHD') ?></dd></div>
        </dl>
        <?= bilingual('تقدير للتوضيح فقط؛ سعر البيع يُحسب عند المسح بأحدث سعر.', 'For illustration only; the sale price is calculated at scan time with the latest rate.', 'p', 'muted-text small-text') ?>
      <?php endif; ?>
    </section>

    <?php if (register_schema_ready()): ?>
    <?php // Cash register: require an open register before a branch can sell or refund (assets/js/register-setting.js) ?>
    <section class="panel register-setting" id="register-setting" data-register-setting>
      <?= bilingual('الصندوق', 'Cash register', 'h2', 'section-title') ?>
      <?php render_switch('require_open_register', 'لا بيع بدون صندوق مفتوح', 'Require an open register to sell', register_required(get_database_connection(), (int) $account['shop_id'])); ?>
      <?= bilingual('عند التفعيل لا يستطيع الفرع البيع أو الاسترداد حتى يفتح صندوقه، فتدخل كل عملية في وردية. عند الإيقاف يُسمح بالبيع وتُسجَّل تلك المبيعات خارج الورديات.',
          'When on, a branch cannot sell or refund until it opens its register, so every sale is in a shift. When off, selling is allowed and those sales are recorded outside any shift.', 'p', 'muted-text small-text') ?>
      <p class="msg" data-register-setting-message role="status"></p>
    </section>
    <?php endif; ?>
  </div>
</div>
<?php
render_app_end(['/assets/js/gold-rate.js', '/assets/js/settings.js', '/assets/js/logo-editor.js', '/assets/js/branding.js', '/assets/js/shop-theme.js', '/assets/js/stamp.js', '/assets/js/register-setting.js']);
