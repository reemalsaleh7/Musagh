<?php
/*
 * Platform administrator: one shop's subscription (opened from the Subscriptions overview).
 * Header: Renew (a three-step section: plan & duration -> server preview -> confirm) and a menu with Cancel subscription and
 *         Suspend / Reactivate (confirmation dialogs).
 * Under the header: one summary (plan, subscription status, coverage, outstanding) and the restriction / overdue alerts,
 *       which are never hidden in a collapsed section.
 * Tabs: Overview (four sections that open independently: Subscription & coverage (open), Shop & manager, Plan & usage,
 *       Financial details; each collapsed heading carries a short summary),
 *       Invoices & payments (record payment, reversal / refund, void), History (every period, every event).
 * Every action is checked again on the server (api/admin/subscription-billing.php, api/admin/change-shop-status.php).
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/views/billing_views.php';

$account = require_capability_page('admin');
require_billing_schema(false);
$today = get_today();
$shop_id = ctype_digit((string) ($_GET['shop_id'] ?? '')) ? (int) $_GET['shop_id'] : 0;
$database = get_database_connection();
$details = $shop_id > 0 ? shop_subscription_details($database, $shop_id, $today) : null;
if ($details === null) {
    http_response_code(404);
    require __DIR__ . '/no-access.php';
    exit;
}
$settings = get_billing_settings($database);
$shop = $details['shop'];
$summary = $details['summary'];
$current = $details['current'];
$invoice = $details['current_invoice'];
$plans = list_plans(false);

// Back to the page it was opened from, with its filters (only these local admin pages are accepted)
$return = (string) ($_GET['return'] ?? '');
$back_to = preg_match('#^/admin(-shops|-renewals)?\.php(\?[A-Za-z0-9_%=&.+-]*)?$#', $return, $back) === 1 ? ($back[1] ?? '') : null;
$back_link = $back_to === null ? ['/admin-renewals.php', 'كل الاشتراكات', 'All subscriptions']
    : [$return . ['-shops' => '#shops', '-renewals' => '#subs', '' => '#shops'][$back_to],
       ...['-shops' => ['العودة إلى المحلات', 'Back to shops'], '-renewals' => ['العودة إلى الاشتراكات', 'Back to subscriptions'], '' => ['العودة إلى النظرة العامة', 'Back to the overview']][$back_to]];
$can_change_status = in_array($shop['status'], ['active', 'suspended'], true);
$editable_periods = array_values(array_filter($details['periods'], fn ($p) => !$p['voided'] && $p['cancelled_at'] === null));
$edit_period = $current !== null && $current['cancelled_at'] === null ? $current : null;
foreach ($editable_periods as $p) {
    if ($edit_period === null && $p['end_date'] >= $today) {
        $edit_period = $p;
    }
}
$edit_period ??= $editable_periods === [] ? null : end($editable_periods);

render_app_start($account, '/admin-renewals.php', 'Subscription · ' . $shop['name_en']);

// ---------- What the summary, the alerts and the sections show (presentation only; every value comes from $details) ----------
$billing_access = $details['access']['billing'];
$payment_status = $details['payment_status'];
$legacy_money = $current !== null && $current['agreed_price_fils'] === null;   // An older period: price and payments never recorded
$outstanding_unknown = $payment_status === 'unknown';                       // Never shown as paid or as 0
$plan_name = fn (array $p) => bilingual((string) ($p['name_ar'] ?? $p['plan']), (string) ($p['name_en'] ?? $p['plan']));
$days = fn (int $n) => bilingual($n . ' يوم', $n . ($n === 1 ? ' day' : ' days'));
$dot = ' <span class="sub-dot" aria-hidden="true">·</span> ';

// Coverage timeline: the current period and the scheduled ones, in date order, with the real gaps between them.
// Periods voided before they started stay visible as cancelled (they never cover). Earlier periods are in History.
$timeline = [];
$last_end = null;
foreach ($details['periods'] as $period) {
    if ($period['end_date'] < $today) {
        continue;
    }
    if (!$period['voided'] && $last_end !== null && $period['start_date'] > add_days($last_end, 1)) {
        $timeline[] = ['kind' => 'gap', 'from' => add_days($last_end, 1), 'to' => add_days($period['start_date'], -1),
            'days' => days_between($last_end, $period['start_date']) - 1];
    }
    $timeline[] = ['kind' => 'period', 'period' => $period];
    if (!$period['voided']) {
        $last_end = $last_end === null ? $period['end_date'] : max($last_end, $period['end_date']);
    }
}
$ended = array_values(array_filter($details['periods'], fn ($p) => !$p['voided'] && $p['end_date'] < $today));
$last_ended = $ended === [] ? null : end($ended);
$running = array_filter($timeline, fn ($i) => $i['kind'] === 'period' && !$i['period']['voided'] && $i['period']['start_date'] <= $today);
$later = array_filter($timeline, fn ($i) => !($i['kind'] === 'period' && !$i['period']['voided'] && $i['period']['start_date'] <= $today));
$scheduled_count = count(array_filter($later, fn ($i) => $i['kind'] === 'period' && !$i['period']['voided']));
$gap_days = array_sum(array_map(fn ($i) => $i['kind'] === 'gap' ? $i['days'] : 0, $later));

// Collapsed-header summaries
$coverage_summary = [];
if ($running !== []) {
    $coverage_summary[] = bilingual('فترة جارية', 'Current period');
}
if ($scheduled_count > 0) {
    $coverage_summary[] = bilingual($scheduled_count === 1 ? 'فترة مجدولة' : $scheduled_count . ' فترات مجدولة', $scheduled_count . ' scheduled');
}
if ($gap_days > 0) {
    $coverage_summary[] = bilingual('فجوة ' . $gap_days . ' يوم', $gap_days . '-day gap', 'span', 'text-warning');
}
if ($coverage_summary === []) {
    $coverage_summary[] = bilingual('لا توجد فترة حالية أو مجدولة', 'No current or scheduled period');
}
$manager = $details['manager'];
$shop_summary = [$manager ? bilingual($manager['display_name_ar'], $manager['display_name_en']) : bilingual('بلا مدير', 'No manager')];
if ($manager && $manager['status'] !== 'active') {
    $shop_summary[] = status_badge('acc', $manager['status']);
}
if ($shop['phone'] !== '') {
    $shop_summary[] = ltr_text($shop['phone']);
}
$on_modules = $current && is_array($current['modules']) ? count(array_filter($current['modules'])) : null;
$branch_limit = $current && $current['max_branches'] !== null ? (int) $current['max_branches'] : null;
$plan_summary = $current === null ? [] : [
    bilingual('الفروع', 'Branches') . ' <span class="num ltr">' . $details['usage']['branches'] . ' / ' . ($branch_limit ?? '—') . '</span>',
    $on_modules === null ? bilingual('الوحدات غير مُعدّة', 'Modules not configured')
        : bilingual($on_modules . ' من ' . count(PLAN_MODULES) . ' وحدات مفعّلة', $on_modules . ' of ' . count(PLAN_MODULES) . ' modules on'),
];
$money_summary = [];
if ($legacy_money) {
    $money_summary[] = bilingual('غير معروف — سجل قديم', 'Unknown — older record', 'span', 'sub-legacy');
} elseif ($current && $current['is_complimentary']) {
    $money_summary[] = bilingual('مجانية بقرار إداري', 'Complimentary (admin decision)');
} elseif ($invoice) {
    $money_summary[] = bilingual('الإجمالي', 'Total') . ' ' . money_cell($invoice['total_fils']);
    $money_summary[] = bilingual('المدفوع', 'Paid') . ' ' . money_cell($invoice['paid_fils']);
} elseif ($current) {
    $money_summary[] = bilingual('السعر المتفق عليه', 'Agreed price') . ' ' . money_cell((int) $current['agreed_price_fils']);
}

/** One collapsible Overview section: a heading with a disclosure button (title, short summary, chevron) and its body. */
$section_start = function (string $key, string $ar, string $en, array $summary, bool $open) use ($dot): void {
    ?>
    <section class="sub-section" data-section="<?= $key ?>">
      <h2 class="sub-section-heading">
        <button type="button" class="sub-section-toggle" id="sec-<?= $key ?>-toggle" aria-expanded="<?= $open ? 'true' : 'false' ?>" aria-controls="sec-<?= $key ?>">
          <span class="sub-section-title"><?= bilingual($ar, $en) ?></span>
          <span class="sub-section-summary"><?= implode($dot, $summary) ?></span>
          <?= icon('chevron-down', 'icon sub-section-chevron') ?>
        </button>
      </h2>
      <div class="sub-section-body" id="sec-<?= $key ?>" role="region" aria-labelledby="sec-<?= $key ?>-toggle"<?= $open ? '' : ' hidden' ?>>
    <?php
};
$section_end = function (): void {
    echo "      </div>\n    </section>\n";
};
?>
<div class="admin-page sub-details-page">
<header class="sub-details-header">
  <a class="sub-back" href="<?= escape_html($back_link[0]) ?>"><?= icon('chevron-left', 'icon back-icon') ?><?= bilingual($back_link[1], $back_link[2]) ?></a>
  <div class="sub-details-head-row">
    <div class="sub-details-title">
      <h1 class="page-title"><?= bilingual($shop['name_ar'], $shop['name_en']) ?></h1>
      <p class="sub-details-meta"><?= bilingual('س.ت', 'CR') ?> <?= ltr_text($shop['cr_number']) ?></p>
    </div>
    <div class="page-actions">
      <?php if ($edit_period !== null): ?>
        <button type="button" class="button button-outline button-small" data-action="open-edit-sub"><?= icon('pencil') ?><?= bilingual('تعديل الاشتراك', 'Edit subscription') ?></button>
      <?php endif; ?>
      <button type="button" class="button button-primary button-small" data-action="open-renew"><?= icon('refresh-ccw') ?><?= $summary['status'] === 'none' ? bilingual('إنشاء اشتراك', 'Create subscription') : bilingual('تجديد', 'Renew') ?></button>
      <div class="row-menu">
        <button type="button" class="button button-outline button-small row-menu-toggle" aria-haspopup="menu" aria-expanded="false" aria-controls="sub-actions-menu"
                aria-label="<?= escape_html(tx('إجراءات أخرى', 'More actions')) ?>"><?= icon('ellipsis-vertical') ?></button>
        <div class="row-menu-list" role="menu" id="sub-actions-menu" hidden>
          <button type="button" role="menuitem" tabindex="-1" class="is-danger" data-action="open-cancel"><?= icon('circle-x') ?><?= bilingual('إلغاء الاشتراك…', 'Cancel subscription…') ?></button>
          <?php if ($shop['status'] === 'active'): ?>
            <button type="button" role="menuitem" tabindex="-1" class="is-danger" data-action="open-status"><?= icon('circle-x') ?><?= bilingual('إيقاف المحل…', 'Suspend shop…') ?></button>
          <?php elseif ($shop['status'] === 'suspended'): ?>
            <button type="button" role="menuitem" tabindex="-1" data-action="open-status"><?= icon('refresh-ccw') ?><?= bilingual('إعادة تفعيل المحل…', 'Reactivate shop…') ?></button>
          <?php endif; ?>
          <a role="menuitem" tabindex="-1" href="/admin-renewals.php"><?= icon('layout-dashboard') ?><?= bilingual('كل الاشتراكات', 'All subscriptions') ?></a>
        </div>
      </div>
    </div>
  </div>
</header>
<?php render_billing_setup_notice($settings); ?>

<?php // One summary: plan, subscription status, coverage, money. The shop's own status (an administrative decision) is an alert below, never mixed with payment. ?>
<section class="panel sub-summary" data-shop-id="<?= (int) $shop['id'] ?>" aria-label="<?= escape_html(tx('ملخص الاشتراك', 'Subscription summary')) ?>">
  <dl class="sub-summary-grid">
    <div data-summary="plan"><dt><?= bilingual('الباقة الحالية', 'Current plan') ?></dt>
      <dd><?php if ($current): ?><strong><?= $plan_name($current) ?></strong> <span class="plan-version num">v<?= (int) $current['version'] ?></span>
          <?php else: ?><span class="muted-text"><?= bilingual('لا توجد باقة سارية', 'No plan in effect') ?></span><?php endif; ?></dd></div>
    <div data-summary="status"><dt><?= bilingual('حالة الاشتراك', 'Subscription') ?></dt><dd><?= billing_badge('sub', $summary['status']) ?></dd></div>
    <div data-summary="coverage"><dt><?= bilingual('التغطية', 'Coverage') ?></dt>
      <dd><?php if ($summary['covered_until'] !== null): ?><?= bilingual('حتى', 'Until') ?> <strong><?= format_date($summary['covered_until']) ?></strong><span class="sub-nowrap"><?= $dot ?><?= remaining_days_text($summary['remaining_days'], $summary['status']) ?></span>
          <?php elseif ($summary['status'] === 'expired'): ?><span class="text-danger"><?= bilingual('انتهت في', 'Ended on') ?> <strong><?= format_date($summary['period']['end_date']) ?></strong></span><?= $dot ?><?= remaining_days_text($summary['remaining_days'], 'expired') ?>
          <?php elseif ($summary['status'] === 'upcoming'): ?><span class="text-warning"><?= bilingual('لا تغطية اليوم', 'Not covered today') ?></span><?= $dot ?><?= bilingual('تبدأ في', 'Starts on') ?> <strong><?= format_date($summary['period']['start_date']) ?></strong>
          <?php else: ?><span class="text-danger"><?= bilingual('لا تغطية', 'No coverage') ?></span><?php endif; ?></dd></div>
    <div data-summary="outstanding"><dt><?= bilingual('المستحق', 'Outstanding') ?></dt>
      <dd><?php if ($outstanding_unknown): ?><span class="sub-unknown"><?= bilingual('غير معروف', 'Unknown') ?></span>
            <?php if ($details['outstanding_fils'] > 0): ?><?= $dot ?><?= money_cell($details['outstanding_fils']) ?> <?= bilingual('في الفواتير', 'on invoices', 'span', 'muted-text') ?><?php endif; ?>
          <?php else: ?><strong><?= money_cell($details['outstanding_fils']) ?></strong> <?= billing_badge('pay', $payment_status) ?><?php endif; ?></dd></div>
  </dl>
</section>

<?php // Restrictions and overdue warnings are always visible (never inside a collapsed section) ?>
<?php $alerts = [];
if ($details['access']['kind'] === 'administrative') {
    $alerts[] = ['danger', billing_badge('access', 'restricted') . ' ' . bilingual('قرار إداري', 'Administrative decision', 'strong') . ': ' . billing_text('reason', $details['access']['reason'])
        . ($shop['status_reason'] !== '' ? ' — ' . escape_html($shop['status_reason']) : '')
        . '. ' . bilingual('لا يرفعه الدفع أو التجديد، فقط إعادة التفعيل.', 'Payment or renewal never lifts it, only reactivation.')];
}
if ($billing_access['reason'] !== 'ok') {
    $alerts[] = [$billing_access['state'] === 'restricted' ? 'danger' : 'warning', billing_badge('access', $billing_access['state']) . ' '
        . bilingual('الفوترة', 'Billing', 'strong') . ': ' . billing_text('reason', $billing_access['reason'])
        . (!$billing_access['enforced'] ? $dot . bilingual('السياسة غير مُفعّلة: لا تقييد', 'policy not enforced: no restriction') : '')
        . ($billing_access['until'] ? $dot . bilingual('السماح حتى', 'grace until') . ' ' . format_date($billing_access['until']) : '')];
}
if ($payment_status === 'overdue' && $billing_access['reason'] !== 'overdue') {
    $alerts[] = ['warning', billing_badge('pay', 'overdue') . ' ' . bilingual('فاتورة متأخرة السداد.', 'An invoice is overdue.')];
}
?>
<?php if ($alerts !== []): ?>
  <ul class="sub-alerts">
    <?php foreach ($alerts as [$tone, $html]): ?><li class="sub-alert" data-tone="<?= $tone ?>"><?= $html ?></li><?php endforeach; ?>
  </ul>
<?php endif; ?>

<div class="tabs" role="tablist" aria-label="<?= tx('أقسام الاشتراك', 'Subscription sections') ?>">
  <?php foreach (['overview' => ['نظرة عامة', 'Overview'], 'billing' => ['الفواتير والمدفوعات', 'Invoices & payments'],
                  'history' => ['السجل', 'History']] as $tab => [$ar, $en]): ?>
    <button type="button" role="tab" class="tab" id="tab-<?= $tab ?>" aria-controls="panel-<?= $tab ?>" aria-selected="<?= $tab === 'overview' ? 'true' : 'false' ?>"
            tabindex="<?= $tab === 'overview' ? '0' : '-1' ?>" data-tab="<?= $tab ?>"><?= bilingual($ar, $en) ?></button>
  <?php endforeach; ?>
</div>

<!-- ---------- Overview: four sections that open independently ---------- -->
<section class="tab-panel" id="panel-overview" role="tabpanel" aria-labelledby="tab-overview">
  <div class="sub-sections">
    <?php $section_start('coverage', 'الاشتراك والتغطية', 'Subscription & coverage', $coverage_summary, true); ?>
      <?php if ($timeline === []): ?>
        <p class="sub-empty"><?= bilingual('لا توجد فترة حالية أو مجدولة.', 'No current or scheduled period.') ?>
          <?php if ($last_ended && $summary['status'] !== 'expired'): // An expired subscription already shows its end date in the summary ?><?= bilingual('آخر فترة انتهت في', 'The last period ended on') ?> <?= format_date($last_ended['end_date']) ?>.<?php endif; ?></p>
      <?php else: ?>
        <?php foreach (['running' => $running, 'later' => $later] as $group => $items): ?>
          <?php if ($items === []) continue; ?>
          <?php if ($group === 'later'): ?><h3 class="sub-subheading"><?= bilingual('الفترات المجدولة', 'Scheduled periods') ?></h3><?php endif; ?>
          <ol class="period-rows">
            <?php foreach ($items as $item): ?>
              <?php if ($item['kind'] === 'gap'): ?>
                <li class="period-row is-gap" data-tone="warning">
                  <span class="period-state"><?= bilingual('فجوة بلا تغطية', 'Gap without coverage', 'span', 'badge badge-warning') ?></span>
                  <span class="period-dates"><bdi dir="ltr" class="date-range"><?= format_date($item['from']) ?> → <?= format_date($item['to']) ?></bdi></span>
                  <span class="period-terms"><?= $days($item['days']) ?></span>
                </li>
              <?php else: ?>
                <?php
                $p = $item['period'];
                [$state_ar, $state_en, $tone] = $p['voided'] ? ['ملغاة قبل بدئها', 'Cancelled before it started', 'neutral']
                    : ($p['start_date'] > $today ? ['مجدولة', 'Scheduled', 'info'] : ['جارية', 'Current', 'success']);
                $terms = [];
                if ($p['start_date'] > $today || ($current && $p['plan_version_id'] !== $current['plan_version_id'])) {
                    $terms[] = '<strong>' . $plan_name($p) . '</strong> <span class="plan-version num">v' . (int) $p['version'] . '</span>';
                }
                if ($p['is_complimentary']) {
                    $terms[] = bilingual('مجانية بقرار إداري', 'Complimentary (admin decision)');
                } elseif ($p['agreed_price_fils'] !== null) {   // An older period's unknown price is explained once, in Financial details
                    $terms[] = billing_text('cycle', $p['billing_cycle']) . ' × <span class="num">' . (int) $p['cycles'] . '</span>' . $dot . money_cell((int) $p['agreed_price_fils']);
                }
                if ($p['cancelled_at'] && !$p['voided']) {
                    $terms[] = bilingual('أُنهيت مبكرًا، كانت تنتهي', 'ended early, was ending') . ' ' . format_date((string) $p['original_end_date']);
                }
                if ($current && !$p['voided'] && $p['start_date'] > $today && $p['plan'] !== $current['plan']) {
                    $terms[] = bilingual('تغيير باقة', 'plan change', 'span', 'badge badge-info');
                }
                ?>
                <li class="period-row<?= $p['voided'] ? ' is-voided' : '' ?>" data-tone="<?= $tone ?>">
                  <span class="period-state"><span class="badge badge-<?= $tone ?>"><?= bilingual($state_ar, $state_en) ?></span></span>
                  <span class="period-dates"><bdi dir="ltr" class="date-range"><?= format_date($p['start_date']) ?> → <?= format_date($p['end_date']) ?></bdi></span>
                  <span class="period-terms"><?= $terms === [] ? '' : implode($dot, $terms) ?></span>
                </li>
              <?php endif; ?>
            <?php endforeach; ?>
          </ol>
        <?php endforeach; ?>
      <?php endif; ?>
    <?php $section_end(); ?>

    <?php $section_start('shop', 'المحل والمدير', 'Shop & manager', $shop_summary, false); ?>
      <div class="sub-columns">
        <div>
          <h3 class="sub-subheading"><?= bilingual('المحل', 'Shop') ?></h3>
          <dl class="sub-fields">
            <div><dt><?= bilingual('الحالة', 'Status') ?></dt><dd><?= status_badge('shop', $shop['status']) ?></dd></div>
            <div><dt><?= bilingual('الهاتف', 'Phone') ?></dt><dd><?= $shop['phone'] === '' ? '—' : ltr_text($shop['phone']) ?></dd></div>
            <div><dt><?= bilingual('البريد', 'Email') ?></dt><dd><?= $shop['email'] === '' ? '—' : ltr_text($shop['email']) ?></dd></div>
            <div><dt><?= bilingual('العنوان', 'Address') ?></dt><dd><?= $shop['address_ar'] . $shop['address_en'] === '' ? '—' : bilingual($shop['address_ar'], $shop['address_en']) ?></dd></div>
          </dl>
        </div>
        <div>
          <h3 class="sub-subheading"><?= bilingual('المدير', 'Manager') ?></h3>
          <?php if ($manager): ?>
            <dl class="sub-fields">
              <div><dt><?= bilingual('الاسم', 'Name') ?></dt><dd><?= bilingual($manager['display_name_ar'], $manager['display_name_en']) ?></dd></div>
              <div><dt><?= bilingual('الحساب', 'Account') ?></dt><dd><?= status_badge('acc', $manager['status']) ?></dd></div>
              <div><dt><?= bilingual('البريد', 'Email') ?></dt><dd><?= ltr_text($manager['email']) ?></dd></div>
              <div><dt><?= bilingual('الهاتف', 'Phone') ?></dt><dd><?= (string) $manager['phone'] === '' ? '—' : ltr_text($manager['phone']) ?></dd></div>
            </dl>
          <?php else: ?>
            <p class="sub-empty"><?= bilingual('لا يوجد حساب مدير لهذا المحل.', 'This shop has no manager account.') ?></p>
          <?php endif; ?>
        </div>
      </div>
    <?php $section_end(); ?>

    <?php if ($current !== null): ?>
      <?php $section_start('plan', 'الباقة والاستخدام', 'Plan & usage', $plan_summary, false); ?>
        <div class="sub-columns">
          <dl class="sub-fields">
            <div><dt><?= bilingual('الإصدار', 'Version') ?></dt><dd><span class="num">v<?= (int) $current['version'] ?></span></dd></div>
            <?php foreach (array_filter(['branches' => ['max_branches', 'الفروع النشطة', 'Active branches'], 'users' => ['max_users', 'المستخدمون', 'Users']],
                fn ($row, $kind) => $kind === 'branches' || $current['max_users'] !== null, ARRAY_FILTER_USE_BOTH) as $kind => [$field, $ar, $en]): ?>
              <?php $limit = $current[$field] === null ? null : (int) $current[$field]; $used = $details['usage'][$kind]; ?>
              <div><dt><?= bilingual($ar, $en) ?></dt><dd>
                <span class="num ltr"><?= $used ?> / <?= $limit ?? '—' ?></span>
                <?php if ($limit === null): ?><?= bilingual('حد غير مُعدّ', 'limit not configured', 'span', 'badge badge-warning') ?>
                <?php elseif ($used > $limit): ?><?= bilingual('فوق الحد', 'above the limit', 'span', 'badge badge-danger') ?>
                <?php elseif ($used === $limit): ?><?= bilingual('بلغ الحد', 'limit reached', 'span', 'badge badge-warning') ?><?php endif; ?>
              </dd></div>
            <?php endforeach; ?>
            <div><dt><?= bilingual('الحسابات', 'Accounts') ?></dt><dd><?= plan_accounts_text($current['max_branches'] === null ? null : (int) $current['max_branches']) ?></dd></div>
            <?php if ($current['features'] !== []): ?>
              <div><dt><?= bilingual('المزايا', 'Features') ?></dt><dd><?= implode('، ', array_map(fn ($f) => bilingual($f['ar'], $f['en']), $current['features'])) ?></dd></div>
            <?php endif; ?>
          </dl>
          <div class="sub-modules">
            <h3 class="sub-subheading"><?= bilingual('الوحدات', 'Modules') ?></h3>
            <?= plan_modules_cell($current['modules']) ?>
          </div>
        </div>
      <?php $section_end(); ?>

      <?php $section_start('money', 'التفاصيل المالية', 'Financial details', $money_summary, false); ?>
        <?php if ($legacy_money): ?>
          <p class="sub-legacy-note"><?= bilingual('هذه فترة قديمة سُجلت قبل نظام الفوترة: سعرها ومدفوعاتها لم تُسجَّل، فهي غير معروفة — ليست صفرًا وليست مدفوعة. الفواتير الجديدة تبدأ من أول تجديد.',
              'This is an older period recorded before billing: its price and payments were never recorded, so they are unknown — not zero and not paid. New invoices start with the first renewal.') ?></p>
        <?php else: ?>
          <dl class="sub-fields sub-fields-2">
            <div><dt><?= bilingual('دورة الفوترة', 'Billing cycle') ?></dt><dd><?= billing_text('cycle', $current['billing_cycle']) ?> × <span class="num"><?= (int) $current['cycles'] ?></span></dd></div>
            <div><dt><?= bilingual('سعر القائمة', 'List price') ?></dt><dd><?= money_cell($current['list_price_fils'] === null ? null : (int) $current['list_price_fils']) ?></dd></div>
            <div><dt><?= bilingual('الخصم', 'Discount') ?></dt><dd><?= money_cell((int) $current['discount_fils']) ?><?= $current['discount_reason'] ? $dot . escape_html($current['discount_reason']) : '' ?></dd></div>
            <div><dt><?= bilingual('السعر المتفق عليه', 'Agreed price') ?></dt><dd><?= money_cell((int) $current['agreed_price_fils']) ?></dd></div>
            <?php if ($invoice): ?>
              <div><dt><?= bilingual('الضريبة', 'Tax') ?></dt><dd><?= $invoice['tax_mode'] === 'vat' ? format_percent((int) $invoice['tax_rate_bp']) . $dot . money_cell((int) $invoice['tax_fils']) : bilingual('بدون ضريبة', 'No tax') ?></dd></div>
              <div><dt><?= bilingual('الإجمالي', 'Total') ?></dt><dd><strong><?= money_cell($invoice['total_fils']) ?></strong></dd></div>
              <div><dt><?= bilingual('المدفوع', 'Paid') ?></dt><dd><?= money_cell($invoice['paid_fils']) ?></dd></div>
              <div><dt><?= bilingual('الرصيد المستحق', 'Balance') ?></dt><dd><?= money_cell($invoice['balance_fils']) ?> <?= billing_badge('pay', $invoice['status']) ?></dd></div>
              <div><dt><?= bilingual('تاريخ الاستحقاق', 'Due date') ?></dt><dd><?= format_date($invoice['due_date']) ?></dd></div>
            <?php endif; ?>
          </dl>
        <?php endif; ?>
      <?php $section_end(); ?>
    <?php endif; ?>
  </div>
</section>

<!-- ---------- Billing ---------- -->
<section class="tab-panel" id="panel-billing" role="tabpanel" aria-labelledby="tab-billing" hidden>
  <div class="panel">
    <?= bilingual('فواتير الاشتراك', 'Subscription invoices', 'h2', 'section-title') ?>
    <?php if ($details['billing']['invoices'] === []): ?>
      <?php render_empty_state('receipt-text', 'لا توجد فواتير اشتراك', 'No subscription invoices', 'تُنشأ الفاتورة عند إنشاء اشتراك أو تجديده (زر "تجديد" أعلى الصفحة). الفترات القديمة ليس لها فواتير.',
          'An invoice is created with a new subscription or renewal (the "Renew" button above). Older periods have no invoice.'); ?>
    <?php else: ?>
      <div class="table-wrapper"><table class="data-table">
        <thead><tr><th scope="col"><?= bilingual('الرقم', 'Number') ?></th><th scope="col"><?= bilingual('الفترة', 'Period') ?></th>
          <th scope="col"><?= bilingual('الإجمالي', 'Total') ?></th><th scope="col"><?= bilingual('المدفوع', 'Paid') ?></th>
          <th scope="col"><?= bilingual('الرصيد', 'Balance') ?></th><th scope="col"><?= bilingual('الاستحقاق', 'Due') ?></th>
          <th scope="col"><?= bilingual('الحالة', 'Status') ?></th><th scope="col"><?= translated('common.actions') ?></th></tr></thead>
        <tbody>
          <?php foreach (array_reverse($details['billing']['invoices']) as $row): ?>
            <tr>
              <td><?= ltr_text($row['invoice_number']) ?></td>
              <td><?= format_date($row['description']['start_date']) ?> → <?= format_date($row['description']['end_date']) ?><div class="muted-text"><?= bilingual($row['description']['name_ar'], $row['description']['name_en']) ?></div></td>
              <td><?= money_cell($row['total_fils']) ?></td><td><?= money_cell($row['paid_fils']) ?></td><td><?= money_cell($row['balance_fils']) ?></td>
              <td><?= format_date($row['due_date']) ?></td>
              <td><?= billing_badge('pay', $row['status']) ?><?php if ($row['status'] === 'void'): ?><div class="muted-text"><?= escape_html((string) $row['void_reason']) ?></div><?php endif; ?></td>
              <td class="actions-cell">
                <a class="button button-ghost button-small" href="/subscription-document.php?type=invoice&amp;id=<?= (int) $row['id'] ?>" target="_blank" rel="noopener"><?= icon('printer') ?><?= bilingual('طباعة', 'Print') ?></a>
                <?php if ($row['status'] !== 'void' && $row['balance_fils'] > 0): ?>
                  <button type="button" class="button button-primary button-small" data-action="record-payment" data-invoice="<?= (int) $row['id'] ?>"
                          data-number="<?= escape_html($row['invoice_number']) ?>" data-balance="<?= escape_html(format_fils_as_bhd($row['balance_fils'])) ?>"><?= bilingual('تسجيل دفعة', 'Record payment') ?></button>
                <?php endif; ?>
                <?php if ($row['status'] !== 'void' && $row['paid_fils'] === 0): ?>
                  <button type="button" class="button button-ghost button-small" data-action="void-invoice" data-invoice="<?= (int) $row['id'] ?>" data-number="<?= escape_html($row['invoice_number']) ?>"><?= bilingual('إلغاء الفاتورة', 'Void') ?></button>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </div>

  <div class="panel">
    <?= bilingual('المدفوعات والتصحيحات', 'Payments and corrections', 'h2', 'section-title') ?>
    <p class="muted-text"><?= bilingual('دفعات يدوية سُجلت بعد استلامها خارج النظام. لا تُعدّل الدفعة المسجلة ولا تُحذف: التصحيح والاسترداد قيدان مرتبطان بها.',
        'Manual payments recorded after they were received outside the app. A posted payment is never edited or deleted: corrections and refunds are linked entries.') ?></p>
    <?php if ($details['billing']['payments'] === []): ?>
      <p class="muted-text"><?= bilingual('لا توجد مدفوعات.', 'No payments.') ?></p>
    <?php else: ?>
      <?php $invoice_numbers = array_column($details['billing']['invoices'], 'invoice_number', 'id'); $left = []; ?>
      <?php foreach ($details['billing']['payments'] as $p) { if ($p['kind'] !== 'payment') { $left[(int) $p['related_payment_id']] = ($left[(int) $p['related_payment_id']] ?? 0) + (int) $p['amount_fils']; } } ?>
      <div class="table-wrapper"><table class="data-table">
        <thead><tr><th scope="col"><?= bilingual('المستند', 'Document') ?></th><th scope="col"><?= bilingual('النوع', 'Type') ?></th>
          <th scope="col"><?= bilingual('المبلغ', 'Amount') ?></th><th scope="col"><?= bilingual('التاريخ', 'Date') ?></th>
          <th scope="col"><?= bilingual('الطريقة / المرجع', 'Method / reference') ?></th><th scope="col"><?= bilingual('الفاتورة', 'Invoice') ?></th>
          <th scope="col"><?= bilingual('سجّلها', 'Recorded by') ?></th><th scope="col"><?= translated('common.actions') ?></th></tr></thead>
        <tbody>
          <?php foreach (array_reverse($details['billing']['payments']) as $p): ?>
            <tr>
              <td><?= ltr_text($p['document_number']) ?></td>
              <td><?= billing_badge('kind', $p['kind']) ?><?php if ($p['reason'] !== ''): ?><div class="muted-text"><?= escape_html($p['reason']) ?></div><?php endif; ?></td>
              <td><?= money_cell($p['kind'] === 'payment' ? (int) $p['amount_fils'] : -(int) $p['amount_fils']) ?></td>
              <td><?= format_date($p['entry_date']) ?></td>
              <td><?= billing_text('method', $p['method']) ?><?= $p['reference'] !== '' ? ' · ' . ltr_text($p['reference']) : '' ?></td>
              <td><?= ltr_text($invoice_numbers[$p['invoice_id']] ?? '') ?></td>
              <td><?= bilingual((string) $p['recorded_by_name_ar'], (string) $p['recorded_by_name_en']) ?><div class="muted-text"><?= format_date_time($p['recorded_at']) ?></div></td>
              <td class="actions-cell">
                <a class="button button-ghost button-small" href="/subscription-document.php?type=receipt&amp;id=<?= (int) $p['id'] ?>" target="_blank" rel="noopener"><?= icon('printer') ?><?= bilingual('طباعة', 'Print') ?></a>
                <?php $remaining = $p['kind'] === 'payment' ? (int) $p['amount_fils'] - ($left[(int) $p['id']] ?? 0) : 0; ?>
                <?php if ($remaining > 0): ?>
                  <button type="button" class="button button-ghost button-small" data-action="reverse-payment" data-payment="<?= (int) $p['id'] ?>"
                          data-number="<?= escape_html($p['document_number']) ?>" data-left="<?= escape_html(format_fils_as_bhd($remaining)) ?>"><?= bilingual('تصحيح / استرداد', 'Correct / refund') ?></button>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </div>
</section>

<!-- ---------- History ---------- -->
<section class="tab-panel" id="panel-history" role="tabpanel" aria-labelledby="tab-history" hidden>
  <div class="panel">
    <?= bilingual('كل الفترات', 'All periods', 'h2', 'section-title') ?>
    <div class="table-wrapper"><table class="data-table">
      <thead><tr><th scope="col"><?= bilingual('الفترة', 'Period') ?></th><th scope="col"><?= bilingual('الباقة', 'Plan') ?></th>
        <th scope="col"><?= bilingual('المصدر', 'Source') ?></th><th scope="col"><?= bilingual('السعر المتفق عليه', 'Agreed price') ?></th>
        <th scope="col"><?= bilingual('الحالة', 'State') ?></th></tr></thead>
      <tbody>
        <?php foreach (array_reverse($details['periods']) as $period): ?>
          <tr>
            <td><?= format_date($period['start_date']) ?> → <?= format_date($period['end_date']) ?>
              <?php if ($period['original_end_date']): ?><div class="muted-text"><?= bilingual('كانت تنتهي', 'originally ended') ?> <?= format_date($period['original_end_date']) ?></div><?php endif; ?></td>
            <td><?= bilingual((string) ($period['name_ar'] ?? $period['plan']), (string) ($period['name_en'] ?? $period['plan'])) ?> <span class="muted-text">v<?= (int) $period['version'] ?></span></td>
            <td><?= bilingual(['registration' => 'التسجيل', 'renewal' => 'تجديد', 'new' => 'اشتراك جديد'][$period['source']] ?? $period['source'], ucfirst($period['source'])) ?></td>
            <td><?= money_cell($period['agreed_price_fils'] === null ? null : (int) $period['agreed_price_fils']) ?></td>
            <td><?php if ($period['voided']): ?><?= bilingual('ملغاة قبل بدئها', 'Voided before it started', 'span', 'badge badge-neutral') ?>
                <?php elseif ($period['cancelled_at']): ?><?= bilingual('أُنهيت مبكرًا', 'Ended early', 'span', 'badge badge-warning') ?>
                <?php elseif ($period['end_date'] < $today): ?><?= bilingual('انتهت', 'Ended', 'span', 'badge badge-neutral') ?>
                <?php elseif ($period['start_date'] > $today): ?><?= bilingual('مجدولة', 'Scheduled', 'span', 'badge badge-info') ?>
                <?php else: ?><?= bilingual('جارية', 'Running', 'span', 'badge badge-success') ?><?php endif; ?>
              <?php if ($period['cancel_reason']): ?><div class="muted-text"><?= escape_html($period['cancel_reason']) ?></div><?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table></div>
  </div>
  <div class="panel">
    <?= bilingual('سجل الأحداث', 'Event history', 'h2', 'section-title') ?>
    <?php if ($details['events'] === []): ?>
      <p class="muted-text"><?= bilingual('لا توجد أحداث مسجلة بعد. (الأحداث قبل هذه الميزة موجودة في سجل النشاط العام.)',
          'No events recorded yet. (Events before this feature are in the general activity log.)') ?></p>
    <?php else: ?>
      <ol class="event-list">
        <?php foreach ($details['events'] as $event): ?>
          <li><?= billing_badge('event', $event['event_type']) ?> <span class="muted-text"><?= format_date_time($event['created_at']) ?></span>
            · <?= $event['actor_name_en'] ? bilingual((string) $event['actor_name_ar'], (string) $event['actor_name_en']) : '—' ?>
            <?php if ($event['effective_date']): ?> · <?= bilingual('يسري', 'effective') ?> <?= format_date($event['effective_date']) ?><?php endif; ?>
            <?php if ($event['reason'] !== ''): ?><div><?= bilingual('السبب: ', 'Reason: ') ?><?= escape_html($event['reason']) ?></div><?php endif; ?>
            <?php $d = $event['details']; if (isset($d['amount_fils'])): ?><div class="muted-text"><?= money_cell((int) $d['amount_fils']) ?> <?= ltr_text((string) ($d['receipt'] ?? $d['document'] ?? '')) ?></div><?php endif; ?>
            <?php if (isset($d['old'], $d['new'])): ?><div class="muted-text"><?= bilingual('قبل: ', 'Before: ') ?><bdi><?= escape_html($d['old']['plan_name'] . ' v' . $d['old']['version']) ?></bdi> · <bdi dir="ltr"><?= escape_html($d['old']['start_date'] . ' → ' . $d['old']['end_date']) ?></bdi>
              <br><?= bilingual('بعد: ', 'After: ') ?><bdi><?= escape_html($d['new']['plan_name'] . ' v' . $d['new']['version']) ?></bdi> · <bdi dir="ltr"><?= escape_html($d['new']['start_date'] . ' → ' . $d['new']['end_date']) ?></bdi>
              · <?= bilingual('الفواتير والمدفوعات لم تتغير', 'Invoices and payments unchanged') ?></div><?php endif; ?>
            <?php if (isset($d['start'])): ?><div class="muted-text"><?= escape_html($d['plan'] . ' v' . $d['version']) ?> · <?= format_date($d['start']) ?> → <?= format_date($d['end']) ?> · <?= money_cell((int) $d['total_fils']) ?> · <?= ltr_text((string) $d['invoice']) ?></div><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ol>
    <?php endif; ?>
  </div>
</section>

<!-- ---------- Renewal (or a first subscription), in three steps: plan & duration -> server preview -> confirm ---------- -->
<?php // Opened by "Renew" (or a link ending in #renew). The preview never saves anything; only "Confirm" creates the period and its invoice. ?>
<section class="renew-section" id="panel-actions" aria-labelledby="renew-title" hidden>
  <form class="panel renew-panel" id="period-form" novalidate data-shop-id="<?= (int) $shop['id'] ?>">
    <div class="renew-head">
      <h2 class="section-title" id="renew-title" tabindex="-1"><?= $summary['status'] === 'none' ? bilingual('إنشاء اشتراك', 'Create subscription') : bilingual('تجديد الاشتراك', 'Renew the subscription') ?></h2>
      <button type="button" class="button button-ghost button-small" data-action="close-renew"><?= icon('x') ?><?= bilingual('إغلاق', 'Close') ?></button>
    </div>
    <ol class="wizard-steps renew-steps" aria-label="<?= escape_html(tx('خطوات التجديد', 'Renewal steps')) ?>">
      <?php foreach ([1 => ['الباقة والمدة', 'Plan & duration'], 2 => ['المعاينة', 'Preview'], 3 => ['التأكيد', 'Confirm']] as $n => [$ar, $en]): ?>
        <li data-renew-tab="<?= $n ?>" <?= $n === 1 ? 'aria-current="step"' : '' ?>><span class="wizard-step-number num" aria-hidden="true"><?= $n ?></span><?= bilingual($ar, $en) ?></li>
      <?php endforeach; ?>
    </ol>

    <div class="renew-step" data-renew-step="1">
      <p class="renew-hint"><?= bilingual('يبدأ التجديد بعد نهاية التغطية المتصلة فتبقى الأيام المتبقية؛ الاشتراك المنتهي يبدأ اليوم. لا احتساب جزئي.',
          'A renewal starts after the continuous coverage ends, so remaining days are kept; an ended subscription starts today. No proration.') ?></p>
      <div class="form-grid renew-grid">
        <div class="form-field renew-plan"><label class="form-label" for="pf-plan"><?= bilingual('الباقة', 'Plan') ?></label>
          <select class="form-input" id="pf-plan" name="plan_version_id" required>
            <?php foreach ($plans as $plan): ?>
              <option value="<?= (int) $plan['version_id'] ?>"><?= escape_html(tx($plan['name_ar'], $plan['name_en'])) ?> (v<?= (int) $plan['version'] ?>) ·
                <?= escape_html(tx('شهري', 'monthly')) ?> <?= $plan['monthly_price_fils'] === null ? escape_html(tx('غير مُعدّ', 'not configured')) : format_fils_as_bhd_display($plan['monthly_price_fils']) ?> ·
                <?= escape_html(tx('سنوي', 'annual')) ?> <?= $plan['annual_price_fils'] === null ? escape_html(tx('غير مُعدّ', 'not configured')) : format_fils_as_bhd_display($plan['annual_price_fils']) ?></option>
            <?php endforeach; ?>
          </select><p class="field-error" data-error-for="plan_version_id"></p></div>
        <div class="form-field"><label class="form-label" for="pf-cycle"><?= bilingual('دورة الفوترة', 'Billing cycle') ?></label>
          <select class="form-input" id="pf-cycle" name="billing_cycle"><option value="monthly" data-ar="شهري" data-en="Monthly"><?= tx('شهري', 'Monthly') ?></option><option value="annual" data-ar="سنوي" data-en="Annual"><?= tx('سنوي', 'Annual') ?></option></select>
          <p class="field-error" data-error-for="billing_cycle"></p></div>
        <div class="form-field"><label class="form-label" for="pf-cycles"><?= bilingual('عدد الدورات', 'Cycles') ?></label>
          <input class="form-input" id="pf-cycles" name="cycles" type="number" min="1" max="36" value="1" inputmode="numeric" dir="ltr"><p class="field-error" data-error-for="cycles"></p></div>
        <div class="form-field"><label class="form-label" for="pf-start"><?= bilingual('تاريخ البدء (فارغ = تلقائي)', 'Start date (empty = automatic)') ?></label>
          <input class="form-input" id="pf-start" name="start_date" type="date" dir="ltr"><p class="field-error" data-error-for="start_date"></p></div>
        <div class="form-field"><label class="form-label" for="pf-discount"><?= bilingual('خصم (د.ب)', 'Discount (BHD)') ?></label>
          <input class="form-input" id="pf-discount" name="discount" inputmode="decimal" dir="ltr" placeholder="0.000"><p class="field-error" data-error-for="discount"></p></div>
        <div class="form-field"><label class="form-label" for="pf-reason"><?= bilingual('سبب الخصم (مع الخصم)', 'Discount reason (with a discount)') ?></label>
          <input class="form-input" id="pf-reason" name="discount_reason" maxlength="200"><p class="field-error" data-error-for="discount_reason"></p></div>
      </div>
      <?php render_complimentary_fields('pf'); ?>
    </div>

    <div class="renew-step" data-renew-step="2" hidden>
      <p class="renew-note" data-tone="warning"><?= icon('info') ?><?= bilingual('معاينة محسوبة من الخادم. لم يُحفظ شيء ولم تُصدر فاتورة.', 'Preview calculated by the server. Nothing is saved and no invoice is issued.') ?></p>
      <div id="pf-result" class="preview-box renew-preview" hidden aria-live="polite"></div>
    </div>

    <div class="renew-step" data-renew-step="3" hidden>
      <p class="renew-note" data-tone="danger" id="pf-confirm-text"></p>
    </div>

    <p class="sale-status" id="pf-message" role="status"></p>
    <div class="renew-footer">
      <button type="button" class="button button-outline" id="pf-back" hidden><?= bilingual('السابق', 'Back') ?></button>
      <button type="submit" class="button button-primary" id="pf-preview"><?= bilingual('معاينة السعر والتواريخ', 'Preview price and dates') ?></button>
      <button type="button" class="button button-primary" id="pf-next" hidden><?= bilingual('متابعة إلى التأكيد', 'Continue to confirm') ?></button>
      <button type="button" class="button button-primary" id="pf-confirm" hidden><?= bilingual('تأكيد وإصدار الفاتورة', 'Confirm and issue the invoice') ?></button>
    </div>
  </form>
</section>

<!-- Cancel the subscription (a confirmation dialog) -->
<dialog class="dialog admin-form-dialog admin-confirm-dialog" id="cancel-dialog" aria-labelledby="cancel-title">
  <form id="cancel-form" novalidate>
    <div class="dialog-header"><h2 class="dialog-title" id="cancel-title"><?= bilingual('إلغاء الاشتراك: ' . $shop['name_ar'], 'Cancel the subscription: ' . $shop['name_en']) ?></h2></div>
    <div class="dialog-body">
      <p class="note"><?= icon('info') ?><span><?= bilingual('تاريخ السريان هو آخر يوم مشمول. الفترات التي تبدأ بعده تُلغى وتبقى في السجل. الإلغاء لا يعني استرداد المبلغ: الاسترداد خطوة منفصلة في الفواتير.',
          'The effective date is the last covered day. Periods starting after it are voided and kept in the history. Cancelling is not a refund: a refund is a separate step in Invoices.') ?></span></p>
      <div class="form-field"><label class="form-label" for="cf-date"><?= bilingual('آخر يوم مشمول', 'Last covered day') ?></label>
        <input class="form-input" id="cf-date" name="effective_date" type="date" dir="ltr" value="<?= escape_html($today) ?>" min="<?= escape_html($today) ?>"><p class="field-error" data-error-for="effective_date"></p></div>
      <div class="form-field"><label class="form-label" for="cf-reason"><?= bilingual('السبب', 'Reason') ?></label>
        <input class="form-input" id="cf-reason" name="reason" required maxlength="200"><p class="field-error" data-error-for="reason"></p></div>
      <p class="sale-status" id="cf-message" role="status"></p>
    </div>
    <div class="dialog-footer"><button type="button" class="button button-outline" data-action="close-dialog"><?= bilingual('رجوع', 'Go back') ?></button>
      <button type="submit" class="button button-danger"><?= bilingual('تأكيد إلغاء الاشتراك', 'Confirm cancellation') ?></button></div>
  </form>
</dialog>

<!-- Suspend or reactivate the shop (administrative; separate from the subscription) -->
<dialog class="dialog admin-form-dialog admin-confirm-dialog" id="status-dialog" aria-labelledby="status-title">
  <form id="status-form" novalidate data-status="<?= escape_html($shop['status']) ?>">
    <div class="dialog-header"><h2 class="dialog-title" id="status-title"><?= $shop['status'] === 'suspended'
        ? bilingual('إعادة تفعيل المحل: ' . $shop['name_ar'], 'Reactivate the shop: ' . $shop['name_en'])
        : bilingual('إيقاف المحل: ' . $shop['name_ar'], 'Suspend the shop: ' . $shop['name_en']) ?></h2></div>
    <div class="dialog-body">
      <p class="note"><?= icon('info') ?><span><?= bilingual('الإيقاف فوري (يسري اليوم): لا يستطيع حسابا المدير والفروع الدخول، ولا تُحذف أي بيانات، ولا يرفعه الدفع أو التجديد. إعادة التفعيل تحتاج اشتراكًا يغطي اليوم.',
          'Suspension is immediate (effective today): the manager and branch accounts cannot sign in; no data is deleted; payment or renewal never lifts it. Reactivation needs a subscription covering today.') ?></span></p>
      <div class="form-field"><label class="form-label" for="sf-reason"><?= bilingual('السبب (مطلوب)', 'Reason (required)') ?></label>
        <input class="form-input" id="sf-reason" name="reason" required maxlength="200"><p class="field-error" data-error-for="reason"></p></div>
      <p class="sale-status" id="sf-message" role="status"></p>
    </div>
    <div class="dialog-footer"><button type="button" class="button button-outline" data-action="close-dialog"><?= bilingual('رجوع', 'Go back') ?></button>
      <?php if ($shop['status'] === 'active'): ?><button type="submit" class="button button-danger" data-status-action="suspend"><?= bilingual('تأكيد إيقاف المحل', 'Confirm suspension') ?></button><?php endif; ?>
      <?php if ($shop['status'] === 'suspended'): ?><button type="submit" class="button button-primary" data-status-action="reactivate"><?= bilingual('تأكيد إعادة التفعيل', 'Confirm reactivation') ?></button><?php endif; ?>
    </div>
  </form>
</dialog>

<!-- Record a payment -->
<dialog class="dialog admin-form-dialog admin-confirm-dialog" id="payment-dialog" aria-labelledby="payment-title">
  <form id="payment-form" novalidate>
    <div class="dialog-header"><h2 class="dialog-title" id="payment-title"><?= bilingual('تسجيل دفعة يدوية', 'Record a manual payment') ?></h2>
      <button type="button" class="button button-ghost button-icon" data-action="close-dialog" aria-label="<?= tx('إغلاق', 'Close') ?>"><?= icon('x') ?></button></div>
    <div class="dialog-body">
      <p id="payment-for" class="muted-text"></p>
      <div class="form-field"><label class="form-label" for="pay-amount"><?= bilingual('المبلغ (د.ب، حتى الرصيد)', 'Amount (BHD, up to the balance)') ?></label>
        <input class="form-input" id="pay-amount" name="amount" inputmode="decimal" dir="ltr" required><p class="field-error" data-error-for="amount"></p></div>
      <div class="form-field"><label class="form-label" for="pay-date"><?= bilingual('تاريخ الاستلام', 'Date received') ?></label>
        <input class="form-input" id="pay-date" name="entry_date" type="date" dir="ltr" value="<?= escape_html($today) ?>" max="<?= escape_html($today) ?>"><p class="field-error" data-error-for="entry_date"></p></div>
      <div class="form-field"><label class="form-label" for="pay-method"><?= bilingual('الطريقة', 'Method') ?></label>
        <select class="form-input" id="pay-method" name="method"><?php foreach (PAYMENT_METHODS as $m): [$ar, $en] = billing_label('method', $m); ?><option value="<?= $m ?>"><?= escape_html(tx($ar, $en)) ?></option><?php endforeach; ?></select></div>
      <div class="form-field"><label class="form-label" for="pay-reference"><?= bilingual('المرجع (مطلوب للتحويل والبطاقة والشيك)', 'Reference (required for transfer, card, cheque)') ?></label>
        <input class="form-input" id="pay-reference" name="reference" dir="ltr" maxlength="100"><p class="field-error" data-error-for="reference"></p></div>
      <div class="form-field"><label class="form-label" for="pay-note"><?= bilingual('ملاحظة', 'Note') ?></label><input class="form-input" id="pay-note" name="note" maxlength="200"></div>
      <p class="sale-status" id="payment-message" role="status"></p>
    </div>
    <div class="dialog-footer"><button type="button" class="button button-outline" data-action="close-dialog"><?= translated('common.cancel') ?></button>
      <button type="submit" class="button button-primary"><?= bilingual('تسجيل الدفعة', 'Record payment') ?></button></div>
  </form>
</dialog>

<!-- Reverse or refund a payment -->
<dialog class="dialog admin-form-dialog admin-confirm-dialog" id="reverse-dialog" aria-labelledby="reverse-title">
  <form id="reverse-form" novalidate>
    <div class="dialog-header"><h2 class="dialog-title" id="reverse-title"><?= bilingual('تصحيح أو استرداد دفعة', 'Correct or refund a payment') ?></h2>
      <button type="button" class="button button-ghost button-icon" data-action="close-dialog" aria-label="<?= tx('إغلاق', 'Close') ?>"><?= icon('x') ?></button></div>
    <div class="dialog-body">
      <p id="reverse-for" class="muted-text"></p>
      <fieldset class="form-field"><legend class="form-label"><?= bilingual('النوع', 'Type') ?></legend>
        <label><input type="radio" name="kind" value="reversal" checked> <?= bilingual('تصحيح: الدفعة سُجلت خطأً', 'Reversal: the payment was recorded by mistake') ?></label>
        <label><input type="radio" name="kind" value="refund"> <?= bilingual('استرداد: أُعيد المبلغ للمحل', 'Refund: money was given back to the shop') ?></label></fieldset>
      <div class="form-field"><label class="form-label" for="rev-amount"><?= bilingual('المبلغ (د.ب)', 'Amount (BHD)') ?></label>
        <input class="form-input" id="rev-amount" name="amount" inputmode="decimal" dir="ltr" required><p class="field-error" data-error-for="amount"></p></div>
      <div class="form-field"><label class="form-label" for="rev-reason"><?= bilingual('السبب (مطلوب)', 'Reason (required)') ?></label>
        <input class="form-input" id="rev-reason" name="reason" required maxlength="200"><p class="field-error" data-error-for="reason"></p></div>
      <div class="form-field"><label class="form-label" for="rev-reference"><?= bilingual('المرجع', 'Reference') ?></label><input class="form-input" id="rev-reference" name="reference" dir="ltr" maxlength="100"></div>
      <p class="sale-status" id="reverse-message" role="status"></p>
    </div>
    <div class="dialog-footer"><button type="button" class="button button-outline" data-action="close-dialog"><?= translated('common.cancel') ?></button>
      <button type="submit" class="button button-primary"><?= bilingual('تسجيل', 'Record') ?></button></div>
  </form>
</dialog>

<!-- Void an invoice -->
<dialog class="dialog admin-form-dialog admin-confirm-dialog" id="void-dialog" aria-labelledby="void-title">
  <form id="void-form" novalidate>
    <div class="dialog-header"><h2 class="dialog-title" id="void-title"><?= bilingual('إلغاء فاتورة بدون مدفوعات', 'Void an invoice without payments') ?></h2>
      <button type="button" class="button button-ghost button-icon" data-action="close-dialog" aria-label="<?= tx('إغلاق', 'Close') ?>"><?= icon('x') ?></button></div>
    <div class="dialog-body"><p id="void-for" class="muted-text"></p>
      <div class="form-field"><label class="form-label" for="void-reason"><?= bilingual('السبب (مطلوب)', 'Reason (required)') ?></label>
        <input class="form-input" id="void-reason" name="reason" required maxlength="200"><p class="field-error" data-error-for="reason"></p></div>
      <p class="sale-status" id="void-message" role="status"></p></div>
    <div class="dialog-footer"><button type="button" class="button button-outline" data-action="close-dialog"><?= translated('common.cancel') ?></button>
      <button type="submit" class="button button-danger"><?= bilingual('إلغاء الفاتورة', 'Void invoice') ?></button></div>
  </form>
</dialog>

</div>
<?php if ($edit_period !== null): ?>
<?php
// Edit subscription: the period's own plan version, plus the newest version of every active plan
$edit_version = $edit_period['plan_version_id'] === null ? null : get_plan_version($database, (int) $edit_period['plan_version_id']);
$edit_choices = [];
if ($edit_version !== null) {
    $edit_choices[(int) $edit_version['id']] = $edit_version + ['is_current' => true];
}
foreach ($plans as $plan) {
    $edit_choices[(int) $plan['version_id']] ??= ['id' => (int) $plan['version_id'], 'name_ar' => $plan['name_ar'], 'name_en' => $plan['name_en'],
        'version' => (int) $plan['version'], 'max_branches' => $plan['max_branches'], 'max_users' => $plan['max_users'], 'is_current' => false];
}
$edit_current_name = $edit_version !== null ? tx($edit_version['name_ar'], $edit_version['name_en']) . ' (v' . (int) $edit_version['version'] . ')' : (string) $edit_period['plan'];
?>
<dialog class="dialog admin-form-dialog sub-edit-dialog" id="edit-sub-dialog" aria-labelledby="edit-sub-title"
        data-shop-id="<?= (int) $shop['id'] ?>" data-subscription-id="<?= (int) $edit_period['id'] ?>"
        data-expected-version="<?= (int) $edit_period['plan_version_id'] ?>" data-expected-start="<?= escape_html($edit_period['start_date']) ?>" data-expected-end="<?= escape_html($edit_period['end_date']) ?>"
        data-usage-branches="<?= (int) $details['usage']['branches'] ?>" data-usage-users="<?= (int) $details['usage']['users'] ?>">
  <form class="sub-edit-form" novalidate>
    <div class="dialog-header"><h2 id="edit-sub-title"><?= bilingual('تعديل الاشتراك', 'Edit subscription') ?></h2>
      <button type="button" class="button button-ghost button-icon" data-action="close-dialog" aria-label="<?= tx('إغلاق', 'Close') ?>"><?= icon('x') ?></button></div>
    <div class="dialog-body">
      <!-- Step 1: the current values and the new ones -->
      <div data-edit-step="1">
        <dl class="sub-edit-current">
          <div><dt><?= bilingual('الباقة الحالية', 'Current plan') ?></dt><dd data-current-plan><?= escape_html($edit_current_name) ?></dd></div>
          <div><dt><?= bilingual('البداية الحالية', 'Current start') ?></dt><dd><bdi dir="ltr"><?= escape_html($edit_period['start_date']) ?></bdi></dd></div>
          <div><dt><?= bilingual('النهاية الحالية', 'Current end') ?></dt><dd><bdi dir="ltr"><?= escape_html($edit_period['end_date']) ?></bdi></dd></div>
          <div><dt><?= bilingual('الفروع النشطة الآن', 'Active branches now') ?></dt><dd class="num"><?= (int) $details['usage']['branches'] ?></dd></div>
        </dl>
        <div class="form-field">
          <label class="form-label" for="edit-sub-plan"><?= bilingual('الباقة', 'Plan') ?></label>
          <select class="form-input" id="edit-sub-plan" name="plan_version_id">
            <?php foreach ($edit_choices as $choice): ?>
              <?php $label_ar = $choice['name_ar'] . ' (v' . $choice['version'] . ')' . ($choice['is_current'] ? ' — الحالية' : '') . ($choice['max_branches'] !== null ? ' · حتى ' . match ((int) $choice['max_branches']) { 1 => 'فرع واحد', 2 => 'فرعين', default => $choice['max_branches'] . ' فروع' } : '');
                    $label_en = $choice['name_en'] . ' (v' . $choice['version'] . ')' . ($choice['is_current'] ? ' — current' : '') . ($choice['max_branches'] !== null ? ' · up to ' . $choice['max_branches'] . ((int) $choice['max_branches'] === 1 ? ' branch' : ' branches') : ''); ?>
              <option value="<?= (int) $choice['id'] ?>"<?= $choice['is_current'] ? ' selected' : '' ?> data-name="<?= escape_html(tx($choice['name_ar'], $choice['name_en']) . ' (v' . $choice['version'] . ')') ?>"
                      data-max-branches="<?= $choice['max_branches'] ?? '' ?>" data-max-users="<?= $choice['max_users'] ?? '' ?>"
                      data-ar="<?= escape_html($label_ar) ?>" data-en="<?= escape_html($label_en) ?>"><?= escape_html(tx($label_ar, $label_en)) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="sub-edit-dates">
          <div class="form-field"><label class="form-label" for="edit-sub-start"><?= bilingual('تاريخ البداية', 'Start date') ?></label>
            <input class="form-input" id="edit-sub-start" name="start_date" type="date" value="<?= escape_html($edit_period['start_date']) ?>" required></div>
          <div class="form-field"><label class="form-label" for="edit-sub-end"><?= bilingual('تاريخ النهاية', 'End date') ?></label>
            <input class="form-input" id="edit-sub-end" name="end_date" type="date" value="<?= escape_html($edit_period['end_date']) ?>" required></div>
        </div>
        <div class="form-field">
          <label class="form-label" for="edit-sub-reason"><?= bilingual('سبب التعديل (مطلوب)', 'Reason for the change (required)') ?></label>
          <textarea class="form-input" id="edit-sub-reason" name="reason" rows="2" maxlength="<?= MAX_ADDRESS_LENGTH ?>" required></textarea>
        </div>
        <p class="muted-text small-text"><?= bilingual('يتغير الاشتراك فقط: الفواتير والمدفوعات السابقة تبقى كما هي، وتمديد التاريخ لا يُعد دفعة ولا يصدر فاتورة.',
            'Only the subscription changes: earlier invoices and payments stay as they are; extending the dates is not a payment and issues no invoice.') ?></p>
      </div>
      <!-- Step 2: the summary to confirm -->
      <div data-edit-step="2" hidden>
        <p class="sub-edit-lead"><?= bilingual('راجع التغيير قبل الحفظ:', 'Check the change before saving:') ?></p>
        <table class="data-table sub-edit-summary">
          <thead><tr><th scope="col"></th><th scope="col"><?= bilingual('الآن', 'Now') ?></th><th scope="col"><?= bilingual('بعد التعديل', 'After the change') ?></th></tr></thead>
          <tbody data-edit-summary></tbody>
        </table>
        <p class="sub-edit-reason-line"><?= bilingual('السبب: ', 'Reason: ') ?><span data-edit-reason dir="auto"></span></p>
        <div class="msg" data-tone="warning" data-edit-capacity hidden></div>
        <p class="muted-text small-text"><?= bilingual('لن تُعطَّل أي فروع أو حسابات تلقائيًا. الفواتير والمدفوعات لا تتغير.', 'No branch or account is switched off automatically. Invoices and payments do not change.') ?></p>
      </div>
      <p class="field-error" data-edit-error role="alert"></p>
    </div>
    <div class="dialog-footer">
      <button type="button" class="button button-outline" data-edit-back hidden><?= bilingual('رجوع', 'Back') ?></button>
      <button type="button" class="button button-outline" data-action="close-dialog" data-edit-cancel><?= translated('common.cancel') ?></button>
      <button type="button" class="button button-primary" data-edit-review><?= bilingual('مراجعة التغيير', 'Review the change') ?></button>
      <button type="submit" class="button button-primary" data-edit-save hidden><?= bilingual('حفظ التعديل', 'Save the change') ?></button>
    </div>
  </form>
</dialog>
<?php endif; ?>
<?php render_app_end(['/assets/js/admin-row-menu.js', '/assets/js/admin-subscription.js', '/assets/js/admin-subscription-edit.js']); ?>
