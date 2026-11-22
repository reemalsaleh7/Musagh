<?php
/*
 * Platform administrator: subscription billing settings, as a four-step form
 * (1 Company details, 2 Subscription tax, 3 Payment and access, 4 Review and save).
 *
 * Only the current step is shown; values stay in the one form between steps and nothing is saved before "Save settings"
 * on the last step (one call to the existing settings_save operation, which still validates everything on the server).
 * Nothing is assumed: while the tax was never chosen, neither tax option is selected; the access policy keeps its saved
 * value (including "not decided"). The status notice describes the SAVED settings and whether invoices can be issued;
 * saving incomplete company details stays allowed, exactly as before. Behaviour: admin-billing-settings.js.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/views/billing_views.php';

$account = require_capability_page('admin');
require_billing_schema(false);
$s = get_billing_settings();
$gaps = billing_configuration_gaps($s);
$rate_text = $s['tax_rate_bp'] === null ? '' : rtrim(rtrim(number_format($s['tax_rate_bp'] / 100, 2, '.', ''), '0'), '.');
// The saved values, to mark what changed on the review step
$saved = [
    'company_name_ar' => (string) $s['company_name_ar'], 'company_name_en' => (string) $s['company_name_en'],
    'company_cr_number' => (string) $s['company_cr_number'], 'company_email' => (string) $s['company_email'],
    'company_address_ar' => (string) $s['company_address_ar'], 'company_address_en' => (string) $s['company_address_en'],
    'company_phone' => (string) $s['company_phone'], 'tax_mode' => (string) ($s['tax_mode'] ?? ''), 'tax_rate_percent' => $rate_text,
    'company_vat_number' => (string) $s['company_vat_number'], 'payment_terms_days' => (string) $s['payment_terms_days'],
    'grace_days' => (string) $s['grace_days'], 'access_enforcement' => (string) $s['access_enforcement'],
    'reminder_days' => implode(',', $s['reminder_days']),
];
// Which step fixes each gap of the saved settings
$gap_links = [
    'company_name_missing' => [1, 'اسم الشركة بالعربية والإنجليزية', 'Company name in Arabic and English'],
    'tax_not_configured' => [2, 'ضريبة الاشتراكات', 'Subscription tax'],
    'tax_rate_missing' => [2, 'نسبة الضريبة', 'Tax rate'],
    'access_policy_not_decided' => [3, 'سياسة الوصول', 'Access policy'],
];

/** A labelled input. $required marks it with an asterisk (needed for invoices, or always required by the server). */
$field = function (string $name, string $ar, string $en, string $extra = '', bool $required = false, string $suffix_ar = '', string $suffix_en = '') use ($s) {
    $value = escape_html((string) $s[$name]);
    $star = $required ? ' <span class="required-mark" aria-hidden="true">*</span>' : '';
    $input = '<input class="form-input" id="bs-' . $name . '" name="' . $name . '" value="' . $value . '" ' . $extra
        . ($required ? ' aria-required="true"' : '') . ' aria-describedby="bs-' . $name . '-error">';
    if ($suffix_ar !== '') {
        $input = '<div class="input-suffix">' . $input . '<span class="input-suffix-text" aria-hidden="true">' . bilingual($suffix_ar, $suffix_en) . '</span></div>';
    }
    echo '<div class="form-field"><label class="form-label" for="bs-' . $name . '">' . bilingual($ar, $en) . $star . '</label>' . $input
        . '<p class="field-error" id="bs-' . $name . '-error" data-error-for="' . $name . '" role="alert"></p></div>';
};
$steps = [1 => ['بيانات الشركة', 'Company details'], 2 => ['ضريبة الاشتراكات', 'Subscription tax'], 3 => ['الدفع والوصول', 'Payment and access'], 4 => ['المراجعة والحفظ', 'Review and save']];

render_app_start($account, '/admin-billing-settings.php', 'Billing settings');
?>
<div class="admin-page billing-settings-page">
<div class="page-header">
  <h1 class="page-title"><?= bilingual('إعدادات الفوترة', 'Billing settings') ?></h1>
  <?php if ($s['updated_at']): ?><p class="muted-text last-changed"><?= bilingual('آخر حفظ', 'Last saved') ?> <?= format_date_time($s['updated_at']) ?></p><?php endif; ?>
</div>

<?php // One compact status line for the SAVED settings (replaces the repeated warnings) ?>
<?php if ($gaps === []): ?>
  <p class="admin-msg setup-status" data-tone="success" id="setup-status"><?= icon('circle-check', 'icon admin-msg-icon') ?>
    <span><?= bilingual('الإعدادات المحفوظة مكتملة: يمكن إصدار فواتير الاشتراك.', 'The saved settings are complete: subscription invoices can be issued.') ?></span></p>
<?php else: ?>
  <div class="admin-msg setup-status" data-tone="warning" id="setup-status" role="status"><?= icon('info', 'icon admin-msg-icon') ?>
    <div><strong><?= bilingual('الإعداد غير مكتمل: لا تُصدر فواتير الاشتراك بعد.', 'Setup incomplete: subscription invoices cannot be issued yet.') ?></strong>
      <span class="setup-gaps"><?= bilingual('ناقص:', 'Missing:') ?>
        <?php foreach ($gaps as $i => $gap): ?><?php [$step, $ar, $en] = $gap_links[$gap]; ?><?= $i > 0 ? '<span aria-hidden="true">·</span>' : '' ?>
          <a href="#step-<?= $step ?>" data-goto-step="<?= $step ?>"><?= bilingual($ar, $en) ?></a><?php endforeach; ?></span></div></div>
<?php endif; ?>
<p class="admin-msg" id="settings-message" role="status" hidden></p>

<form class="panel settings-wizard" id="billing-settings-form" novalidate data-saved="<?= escape_html(json_encode($saved, JSON_UNESCAPED_UNICODE)) ?>">
  <ol class="wizard-steps settings-steps" aria-label="<?= escape_html(tx('خطوات الإعداد', 'Setup steps')) ?>">
    <?php foreach ($steps as $n => [$ar, $en]): ?>
      <li data-step-tab="<?= $n ?>" <?= $n === 1 ? 'aria-current="step"' : '' ?>>
        <button type="button" class="step-button" data-goto-step="<?= $n ?>" <?= $n === 1 ? '' : 'disabled' ?>>
          <span class="wizard-step-number num" aria-hidden="true"><?= $n ?></span><?= bilingual($ar, $en, 'span', 'step-label') ?></button>
      </li>
    <?php endforeach; ?>
  </ol>

  <div class="settings-body">
    <!-- 1. Company -->
    <section class="wizard-step" id="step-1" data-step="1" aria-labelledby="step-1-title">
      <div class="step-head"><h2 class="wizard-step-title" id="step-1-title"><?= bilingual('بيانات الشركة', 'Company details') ?></h2>
        <p class="required-legend"><span class="required-mark" aria-hidden="true">*</span> <?= bilingual('مطلوب لإصدار الفواتير', 'Needed to issue invoices') ?></p></div>
      <p class="step-hint"><?= bilingual('تظهر على فواتير الاشتراك وإيصالاته.', 'Shown on subscription invoices and receipts.') ?></p>
      <div class="settings-grid">
        <?php $field('company_name_ar', 'اسم الشركة (عربي)', 'Company name (Arabic)', 'dir="rtl" maxlength="120" autocomplete="organization"', true); ?>
        <?php $field('company_name_en', 'اسم الشركة (EN)', 'Company name (English)', 'dir="ltr" maxlength="120"', true); ?>
        <?php $field('company_cr_number', 'السجل التجاري', 'CR number', 'dir="ltr" maxlength="120"'); ?>
        <?php $field('company_email', 'البريد', 'Email', 'dir="ltr" type="email" maxlength="254" autocomplete="email"'); ?>
        <?php $field('company_address_ar', 'العنوان (عربي)', 'Address (Arabic)', 'dir="rtl" maxlength="250"'); ?>
        <?php $field('company_address_en', 'العنوان (EN)', 'Address (English)', 'dir="ltr" maxlength="250"'); ?>
        <?php $field('company_phone', 'الهاتف', 'Phone', 'dir="ltr" type="tel" maxlength="20" autocomplete="tel"'); ?>
      </div>
    </section>

    <!-- 2. Tax -->
    <section class="wizard-step" id="step-2" data-step="2" aria-labelledby="step-2-title" hidden>
      <div class="step-head"><h2 class="wizard-step-title" id="step-2-title"><?= bilingual('ضريبة الاشتراكات', 'Subscription tax') ?></h2></div>
      <p class="step-hint"><?= bilingual('تخص فواتير اشتراك المحلات في المنصة، لا مبيعات الذهب في المحلات.', 'Applies to the shops\' subscription invoices, not to the shops\' gold sales.') ?></p>
      <fieldset class="choice-group" aria-describedby="bs-tax_mode-error">
        <legend class="form-label"><?= bilingual('الضريبة على فواتير الاشتراك', 'Tax on subscription invoices') ?> <span class="required-mark" aria-hidden="true">*</span></legend>
        <?php if ($s['tax_mode'] === null): ?><p class="choice-unset" id="tax-unset"><?= bilingual('لم تُختر بعد.', 'Not chosen yet.') ?></p><?php endif; ?>
        <div class="choice-cards choice-cards-2">
          <label class="choice-card"><input type="radio" name="tax_mode" value="none" <?= $s['tax_mode'] === 'none' ? 'checked' : '' ?>>
            <span><?= bilingual('بدون ضريبة', 'No tax', 'strong') ?><?= bilingual('لا تُضاف ضريبة على الفاتورة.', 'No tax is added to the invoice.', 'span', 'choice-note') ?></span></label>
          <label class="choice-card"><input type="radio" name="tax_mode" value="vat" <?= $s['tax_mode'] === 'vat' ? 'checked' : '' ?>>
            <span><?= bilingual('ضريبة القيمة المضافة', 'VAT', 'strong') ?><?= bilingual('بنسبة تحددها أنت ورقم تسجيل ضريبي.', 'At a rate you set, with a tax registration number.', 'span', 'choice-note') ?></span></label>
        </div>
        <p class="field-error" id="bs-tax_mode-error" data-error-for="tax_mode" role="alert"></p>
      </fieldset>
      <div class="settings-grid vat-fields" id="vat-fields" <?= $s['tax_mode'] === 'vat' ? '' : 'hidden' ?>>
        <div class="form-field"><label class="form-label" for="bs-rate"><?= bilingual('نسبة الضريبة', 'Tax rate') ?> <span class="required-mark" aria-hidden="true">*</span></label>
          <div class="input-suffix"><input class="form-input" id="bs-rate" name="tax_rate_percent" inputmode="decimal" dir="ltr" maxlength="6" value="<?= escape_html($rate_text) ?>"
                 aria-required="true" aria-describedby="bs-tax_rate_percent-error"><span class="input-suffix-text" aria-hidden="true">%</span></div>
          <p class="field-error" id="bs-tax_rate_percent-error" data-error-for="tax_rate_percent" role="alert"></p></div>
        <?php $field('company_vat_number', 'رقم التسجيل الضريبي', 'Tax registration number', 'dir="ltr" maxlength="120"', true); ?>
      </div>
    </section>

    <!-- 3. Payment and access -->
    <section class="wizard-step" id="step-3" data-step="3" aria-labelledby="step-3-title" hidden>
      <div class="step-head"><h2 class="wizard-step-title" id="step-3-title"><?= bilingual('الدفع والوصول', 'Payment and access') ?></h2></div>
      <div class="settings-grid">
        <?php $field('payment_terms_days', 'مهلة الدفع بعد الفاتورة', 'Payment due after the invoice', 'type="number" min="0" max="120" step="1" inputmode="numeric" dir="ltr"', true, 'يوم', 'days'); ?>
        <?php $field('grace_days', 'أيام السماح', 'Grace days', 'type="number" min="0" max="60" step="1" inputmode="numeric" dir="ltr"', true, 'يوم', 'days'); ?>
      </div>
      <fieldset class="choice-group" aria-describedby="bs-access_enforcement-error">
        <legend class="form-label"><?= bilingual('بعد انتهاء الاشتراك أو تأخر الدفع وانقضاء أيام السماح', 'After a subscription ends or payment is late, once the grace days pass') ?></legend>
        <div class="choice-cards choice-cards-3">
          <label class="choice-card"><input type="radio" name="access_enforcement" value="not_configured" <?= $s['access_enforcement'] === 'not_configured' ? 'checked' : '' ?>>
            <span><?= bilingual('لم يُحدد بعد', 'Not decided', 'strong') ?><?= bilingual('لا تقييد، تنبيهات فقط. لا تُصدر فواتير مدفوعة.', 'No restriction, warnings only. No paid invoices.', 'span', 'choice-note') ?></span></label>
          <label class="choice-card"><input type="radio" name="access_enforcement" value="warn_only" <?= $s['access_enforcement'] === 'warn_only' ? 'checked' : '' ?>>
            <span><?= bilingual('تنبيه فقط', 'Warn only', 'strong') ?><?= bilingual('يبقى المحل يعمل مع تنبيه.', 'The shop keeps working, with a warning.', 'span', 'choice-note') ?></span></label>
          <label class="choice-card"><input type="radio" name="access_enforcement" value="restrict" <?= $s['access_enforcement'] === 'restrict' ? 'checked' : '' ?>>
            <span><?= bilingual('تقييد بعد السماح', 'Restrict after grace', 'strong') ?><?= bilingual('يُقيّد الوصول حتى السداد أو التجديد.', 'Access is limited until payment or renewal.', 'span', 'choice-note') ?></span></label>
        </div>
        <p class="field-error" id="bs-access_enforcement-error" data-error-for="access_enforcement" role="alert"></p>
        <p class="restrict-effect" id="restrict-effect" <?= $s['access_enforcement'] === 'restrict' ? '' : 'hidden' ?>><?= icon('info') ?>
          <span><?= bilingual('عند التقييد: يفتح المدير صفحة الاشتراك وفواتيره وحسابه فقط، وتتوقف حسابات الفروع كليًا. لا تُحذف أي بيانات، ويعود الوصول بعد السداد أو التجديد.',
              'When restricted: the manager can open only the subscription page, its invoices and their account; branch accounts stop completely. No data is deleted, and access returns after payment or renewal.') ?></span></p>
      </fieldset>
      <div class="form-field reminders-field">
        <div class="reminders-head"><span class="form-label" id="reminders-label"><?= bilingual('التذكير قبل نهاية الاشتراك', 'Reminders before the subscription ends') ?></span>
          <?= bilingual('داخل التطبيق فقط', 'In-app only', 'span', 'badge badge-neutral') ?></div>
        <input type="hidden" name="reminder_days" id="bs-reminders" value="<?= escape_html(implode(',', $s['reminder_days'])) ?>">
        <ul class="chip-list" id="reminder-chips" aria-labelledby="reminders-label"></ul>
        <div class="chip-add">
          <label class="visually-hidden" for="reminder-new"><?= bilingual('أيام قبل النهاية', 'Days before the end') ?></label>
          <div class="input-suffix"><input class="form-input" id="reminder-new" type="number" min="1" max="120" step="1" inputmode="numeric" dir="ltr"
                 placeholder="7" aria-describedby="reminder-error"><span class="input-suffix-text" aria-hidden="true"><?= bilingual('يوم', 'days') ?></span></div>
          <button type="button" class="button button-outline button-small" id="reminder-add"><?= icon('plus') ?><?= bilingual('إضافة', 'Add') ?></button>
        </div>
        <p class="field-error" id="reminder-error" data-error-for="reminder_days" role="alert"></p>
      </div>
    </section>

    <!-- 4. Review -->
    <section class="wizard-step" id="step-4" data-step="4" aria-labelledby="step-4-title" hidden>
      <div class="step-head"><h2 class="wizard-step-title" id="step-4-title"><?= bilingual('المراجعة والحفظ', 'Review and save') ?></h2>
        <p class="required-legend"><span class="changed-dot" aria-hidden="true"></span> <?= bilingual('قيمة معدّلة', 'Changed value') ?></p></div>
      <div id="review" class="review"></div>
    </section>
  </div>

  <div class="settings-footer">
    <button type="button" class="button button-outline" id="step-back" hidden><?= bilingual('السابق', 'Back') ?></button>
    <span class="footer-step num" id="step-counter" aria-live="polite"></span>
    <button type="button" class="button button-primary" id="step-next"><?= bilingual('التالي', 'Next') ?></button>
    <button type="submit" class="button button-primary" id="settings-save" hidden><?= bilingual('حفظ الإعدادات', 'Save settings') ?></button>
  </div>
</form>
</div>
<?php render_app_end(['/assets/js/admin-billing-settings.js']); ?>
