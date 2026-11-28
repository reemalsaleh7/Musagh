<?php
/*
 * Small view helpers for subscription billing pages (administrator and shop manager).
 * Every label is bilingual; colours always come with text (never colour alone).
 */

require_once __DIR__ . '/components.php';
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/../subscription_billing.php';

const BILLING_LABELS = [
    'sub' => [
        'valid' => ['ساري', 'Active', 'success'], 'expiring' => ['ينتهي قريبًا', 'Expiring soon', 'warning'],
        'upcoming' => ['مجدول', 'Scheduled', 'info'], 'expired' => ['منتهي', 'Expired', 'danger'],
        'none' => ['بدون اشتراك', 'No subscription', 'neutral'], 'suspended' => ['موقوف', 'Suspended', 'danger'],
        'cancelled' => ['ملغى', 'Cancelled', 'neutral'],
    ],
    'pay' => [
        'paid' => ['مدفوع', 'Paid', 'success'], 'partial' => ['مدفوع جزئيًا', 'Partly paid', 'warning'],
        'unpaid' => ['غير مدفوع', 'Unpaid', 'warning'], 'overdue' => ['متأخر السداد', 'Overdue', 'danger'],
        'complimentary' => ['مجاني (بقرار إداري)', 'Complimentary (admin decision)', 'info'],
        'no_invoice' => ['لا توجد فاتورة', 'No invoice', 'neutral'], 'unknown' => ['غير معروف (سجل قديم)', 'Unknown (older record)', 'neutral'],
        'void' => ['ملغاة', 'Void', 'neutral'],
    ],
    'access' => [
        'full' => ['الوصول كامل', 'Full access', 'success'], 'grace' => ['فترة سماح / تنبيه', 'Grace / warning', 'warning'],
        'restricted' => ['الوصول مقيّد', 'Access restricted', 'danger'],
    ],
    'cycle' => ['monthly' => ['شهري', 'Monthly', 'neutral'], 'annual' => ['سنوي', 'Annual', 'neutral']],
    'method' => [
        'cash' => ['نقدًا', 'Cash', 'neutral'], 'bank_transfer' => ['تحويل بنكي', 'Bank transfer', 'neutral'],
        'card_terminal' => ['جهاز بطاقات', 'Card terminal', 'neutral'], 'cheque' => ['شيك', 'Cheque', 'neutral'], 'other' => ['أخرى', 'Other', 'neutral'],
    ],
    'kind' => ['payment' => ['دفعة', 'Payment', 'success'], 'reversal' => ['تصحيح (عكس)', 'Reversal (correction)', 'warning'],
               'refund' => ['استرداد', 'Refund', 'warning']],
    'event' => [
        'subscription_created' => ['إنشاء اشتراك', 'Subscription created', 'info'], 'subscription_renewed' => ['تجديد', 'Renewed', 'info'],
        'plan_change_scheduled' => ['تغيير باقة عند التجديد', 'Plan change at renewal', 'info'],
        'complimentary_period_granted' => ['فترة مجانية بقرار إداري', 'Complimentary period granted', 'warning'],
        'payment_recorded' => ['دفعة مسجلة', 'Payment recorded', 'success'], 'payment_reversed' => ['عكس دفعة', 'Payment reversed', 'warning'],
        'payment_refunded' => ['استرداد', 'Refund', 'warning'], 'invoice_voided' => ['إلغاء فاتورة', 'Invoice voided', 'neutral'],
        'subscription_cancelled' => ['إلغاء الاشتراك', 'Subscription cancelled', 'danger'], 'subscription_edited' => ['تعديل الاشتراك', 'Subscription edited', 'info'], 'shop_suspended' => ['إيقاف المحل', 'Shop suspended', 'danger'],
        'shop_reactivated' => ['إعادة التفعيل', 'Shop reactivated', 'success'], 'registration_cancelled' => ['إلغاء التسجيل', 'Registration cancelled', 'neutral'],
    ],
    'reason' => [
        'ok' => ['', '', 'neutral'], 'suspended' => ['المحل موقوف', 'The shop is suspended', 'danger'], 'cancelled' => ['التسجيل ملغى', 'Registration cancelled', 'neutral'],
        'no_subscription' => ['لا يوجد اشتراك', 'No subscription', 'danger'], 'expired' => ['انتهى الاشتراك', 'The subscription has ended', 'danger'],
        'not_started' => ['الاشتراك لم يبدأ بعد', 'The subscription has not started', 'warning'], 'overdue' => ['فاتورة متأخرة السداد', 'An invoice is overdue', 'danger'],
    ],
];

/** Plan modules that are ENFORCED on the server (PLAN_MODULES), with what each one controls. */
const PLAN_MODULE_LABELS = [
    'reports' => ['التقارير', 'Reports', 'تقارير المخزون والمبيعات وتصديرها', 'Stock and sales reports and exports'],
    'insights' => ['التحليلات', 'Insights', 'صفحة التحليلات', 'The insights page'],
    'transfers' => ['التحويل بين الفروع', 'Transfers between branches', 'إرسال واستلام القطع بين الفروع', 'Sending and receiving items between branches'],
    'customer_display' => ['شاشة العميل', 'Customer display', 'فتح شاشة العميل وربط جهاز آخر', 'Opening the customer display and linking a device'],
    'branch_comparison' => ['المقارنة بين الفروع', 'Branch comparison', 'أقسام "حسب الفرع" في التقارير وتصديرها', '"By branch" sections of the reports and their exports'],
];

/** Accounts follow branches: "1 manager + 1 account per branch" (shown instead of a number of users). */
function plan_accounts_text(?int $max_branches): string
{
    return $max_branches === null
        ? bilingual('مدير واحد + حساب لكل فرع', '1 manager + 1 account per branch')
        : bilingual('مدير واحد + حتى ' . $max_branches . ' حساب فرع', '1 manager + up to ' . $max_branches . ' branch account' . ($max_branches === 1 ? '' : 's'));
}

/** The enforced modules of a plan version: "not configured" badge, or each module with on / off. */
function plan_modules_cell(?array $modules): string
{
    if ($modules === null) {
        return bilingual('غير مُعدّة: لا يُطفأ شيء', 'Not configured: nothing switched off', 'span', 'badge badge-neutral');
    }
    $items = '';
    foreach (PLAN_MODULE_LABELS as $key => $label) {
        $on = $modules[$key] ?? true;
        $items .= '<li data-module="' . $key . '" data-on="' . ($on ? '1' : '0') . '">' . bilingual($label[0], $label[1]) . ' '
            . ($on ? bilingual('مفعّلة', 'on', 'span', 'badge badge-success') : bilingual('مطفأة', 'off', 'span', 'badge badge-danger')) . '</li>';
    }
    return '<ul class="feature-list compact">' . $items . '</ul>';
}

/**
 * The "complimentary (free) period" choice of the period forms (renewal and shop registration). Off by default: a free
 * period needs the box ticked, a reason and an explicit confirmation; the server checks all three again.
 */
function render_complimentary_fields(string $prefix): void
{
    ?>
    <fieldset class="form-field complimentary-fields">
      <legend class="form-label"><?= bilingual('فترة مجانية (قرار إداري)', 'Complimentary period (administrator decision)') ?></legend>
      <label><input type="checkbox" name="complimentary" id="<?= $prefix ?>-free"> <?= bilingual('فترة مجانية بدون فاتورة', 'Free period without an invoice') ?></label>
      <div class="complimentary-details" hidden>
        <label class="form-label" for="<?= $prefix ?>-free-reason"><?= bilingual('سبب الفترة المجانية (يُحفظ في السجل)', 'Reason for the free period (kept in the history)') ?></label>
        <input class="form-input" id="<?= $prefix ?>-free-reason" name="complimentary_reason" maxlength="200" minlength="5">
        <p class="field-error" data-error-for="complimentary_reason"></p>
        <label><input type="checkbox" name="complimentary_confirm"> <?= bilingual('أؤكد أن هذه الفترة مجانية بقراري كمسؤول للمنصة', 'I confirm this period is free by my decision as platform administrator') ?></label>
        <p class="field-error" data-error-for="complimentary_confirm"></p>
      </div>
    </fieldset>
    <?php
}

function billing_label(string $group, ?string $key): array
{
    return BILLING_LABELS[$group][$key ?? ''] ?? [(string) $key, (string) $key, 'neutral'];
}

function billing_badge(string $group, ?string $key): string
{
    if ($key === null) {
        return '<span class="badge badge-neutral">—</span>';
    }
    [$ar, $en, $tone] = billing_label($group, $key);
    return bilingual($ar, $en, 'span', 'badge badge-' . $tone);
}

function billing_text(string $group, ?string $key): string
{
    if ($key === null) {
        return '—';
    }
    [$ar, $en] = billing_label($group, $key);
    return bilingual($ar, $en);
}

/** An amount in BHD, or a clear "unknown" / "not configured" instead of a made-up 0. */
function money_cell(?int $fils, string $missing = 'unknown'): string
{
    if ($fils === null) {
        return $missing === 'not_configured'
            ? bilingual('غير مُعدّ', 'Not configured', 'span', 'badge badge-warning')
            : bilingual('غير معروف', 'Unknown', 'span', 'muted-text');
    }
    return '<span class="ltr num">' . escape_html(format_fils_as_bhd_display($fils)) . '</span> ' . bilingual('د.ب', 'BHD', 'span', 'muted-text');
}

function remaining_days_text(?int $days, string $status): string
{
    if ($days === null) {
        return '—';
    }
    if ($status === 'expired') {
        return bilingual('منذ ' . abs($days) . ' يوم', abs($days) . ' days ago', 'span', 'text-danger');
    }
    if ($status === 'upcoming') {
        return bilingual('يبدأ بعد ' . $days . ' يوم', 'starts in ' . $days . ' days');
    }
    return bilingual($days . ' يوم', $days . ' days', 'span', $days <= SUBSCRIPTION_EXPIRING_DAYS ? 'text-warning' : '');
}

/** Configuration gaps shown at the top of the administrator's pages. */
function render_billing_configuration_warnings(array $settings): void
{
    $messages = [
        'tax_not_configured' => ['ضريبة الاشتراكات غير مُعدّة: لا يمكن إصدار فواتير حتى تختار "بدون ضريبة" أو تحدد نسبة ضريبة القيمة المضافة.',
                                 'Subscription tax is not configured: invoices cannot be issued until you choose "no tax" or set the VAT rate.'],
        'tax_rate_missing' => ['نسبة ضريبة الاشتراكات غير محددة.', 'The subscription VAT rate is missing.'],
        'company_name_missing' => ['بيانات الشركة (الاسم بالعربية والإنجليزية) ناقصة: تظهر على الفواتير والإيصالات.',
                                   'Company details (Arabic and English name) are missing: they appear on invoices and receipts.'],
    ];
    $messages['access_policy_not_decided'] = ['سياسة الوصول عند الانتهاء أو التأخر في السداد غير محددة: لا يُقيَّد أي محل حاليًا، ولا تُصدر فواتير مدفوعة حتى تختار "تنبيه فقط" أو "تقييد".',
        'The access policy for ended or overdue subscriptions is not decided: no shop is restricted now, and no paid invoice is issued until you choose "warn only" or "restrict".'];
    $gaps = billing_configuration_gaps($settings);
    if ($gaps === []) {
        return;
    }
    echo '<div class="notice-list" role="status">';
    foreach ($gaps as $gap) {
        echo '<p class="billing-flag" data-tone="warning">' . bilingual(...$messages[$gap]) . ' <a href="/admin-billing-settings.php">'
            . bilingual('الإعدادات', 'Settings') . '</a></p>';
    }
    echo '</div>';
}

/**
 * One compact, expandable setup notice (admin pages that list or issue invoices) instead of one banner per gap.
 * The summary says invoices are blocked; the details list each missing requirement with a link to its settings step.
 */
function render_billing_setup_notice(array $settings): void
{
    $gaps = billing_configuration_gaps($settings);
    if ($gaps === []) {
        return;
    }
    $items = [
        'company_name_missing' => [1, 'اسم الشركة بالعربية والإنجليزية (يظهر على الفواتير)', 'Company name in Arabic and English (shown on invoices)'],
        'tax_not_configured' => [2, 'ضريبة الاشتراكات: اختر "بدون ضريبة" أو ضريبة القيمة المضافة', 'Subscription tax: choose "No tax" or VAT'],
        'tax_rate_missing' => [2, 'نسبة ضريبة الاشتراكات', 'Subscription VAT rate'],
        'access_policy_not_decided' => [3, 'سياسة الوصول عند الانتهاء أو التأخر (لا يُقيَّد أي محل حتى تُحدد)', 'Access policy for ended or overdue subscriptions (no shop is restricted until it is decided)'],
    ];
    echo '<details class="setup-notice" data-tone="warning"><summary>' . icon('info', 'icon admin-msg-icon')
        . bilingual('الإعداد غير مكتمل: لا تُصدر فواتير اشتراك حتى يكتمل', 'Setup incomplete: subscription invoices cannot be issued until it is complete')
        . ' <span class="setup-notice-count num">(' . count($gaps) . ')</span></summary><ul>';
    foreach ($gaps as $gap) {
        [$step, $ar, $en] = $items[$gap] ?? [1, $gap, $gap];
        echo '<li><a href="/admin-billing-settings.php#step-' . $step . '">' . bilingual($ar, $en) . '</a></li>';
    }
    echo '</ul><a class="setup-notice-link" href="/admin-billing-settings.php">' . icon('settings') . bilingual('فتح إعدادات الفوترة', 'Open billing settings') . '</a></details>';
}
