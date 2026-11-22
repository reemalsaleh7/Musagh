<?php
/*
 * Platform administrator overview.
 *   1. Title, one line, "Add shop" (opens the existing registration form on the Shops page).
 *   2. Four key numbers, each linking to the matching filtered list.
 *   3. "Needs your attention": the pending items with a link each (or a clear empty state).
 *   4. Platform-wide summaries: shop statuses and current plans (real counts only; bars, columns or doughnut).
 *   5. All shops: search (name / CR), shop status, plan, sort, count, reset and pages. Filters apply to this table only;
 *      with JavaScript they apply at once (?partial=shops answers only the table as JSON, admin-overview.js).
 * Read only: nothing on this page changes data. Shop status (administrative) and subscription status stay separate.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/views/billing_views.php';
require_once __DIR__ . '/../src/shops.php';
require_once __DIR__ . '/../src/subscriptions.php';
require_once __DIR__ . '/../src/support.php';

$account = require_capability_page('admin');
$today = get_today();
$counts = get_admin_overview_counts();
$open_tickets = count_open_tickets();
$ticket_counts = count_tickets_by_status();
$shops = list_shops_for_admin();
$billing_ready = billing_schema_ready();
$settings = $billing_ready ? get_billing_settings() : null;
$plans = $billing_ready ? array_column(list_plans(true), null, 'code') : [];
// The plan VERSION each shown period was agreed with (an older agreement keeps its own name, e.g. Basic v1)
$period_versions = $billing_ready ? get_database_connection()->query(
    'SELECT s.id, v.version, v.name_ar, v.name_en FROM subscriptions s JOIN subscription_plan_versions v ON v.id = s.plan_version_id'
)->fetchAll(PDO::FETCH_UNIQUE) : [];
$billing_rows = $billing_ready ? array_column(subscription_overview([], $today, 100000)['rows'], null, 'shop_id') : [];

/** Name of the plan version a period was agreed with, plus its version number; else the plan name. */
function overview_period_plan(array $shop, array $versions, array $plans): string
{
    $period = $shop['subscription']['period'];
    if ($period !== null && isset($versions[$period['id']])) {
        $v = $versions[$period['id']];
        return '<span class="plan-cell">' . bilingual($v['name_ar'], $v['name_en']) . ' <span class="plan-version num">v' . (int) $v['version'] . '</span></span>';
    }
    return overview_plan_name($shop['plan'], $plans);
}

/** Subscription badge for this table: "Current" (not "Active") so it never reads like the shop status. */
function overview_sub_badge(string $status): string
{
    return $status === 'valid' ? bilingual('ساري', 'Current', 'span', 'badge badge-success') : billing_badge('sub', $status);
}

/** Bars group by plan code: the plan's base name (without a version's demo label) when known. */
function overview_plan_group_name(string $code, array $plans): string
{
    $base = get_translations()['plan.' . $code] ?? null;
    return $base !== null ? bilingual($base[0], $base[1]) : overview_plan_name($code, $plans);
}

/** [Arabic, English] plain-text name of a plan (for <option>). */
function overview_plan_texts(string $code, array $plans): array
{
    if (isset($plans[$code])) {
        return [$plans[$code]['name_ar'], $plans[$code]['name_en']];
    }
    return get_translations()['plan.' . $code] ?? [$code, $code];
}

/** A plan's display name by code (all plans, archived too); before migration 009 the three fixed names. */
function overview_plan_name(?string $code, array $plans): string
{
    if ($code === null) {
        return bilingual('بدون اشتراك', 'No subscription');
    }
    if (isset($plans[$code])) {
        return bilingual($plans[$code]['name_ar'], $plans[$code]['name_en']);
    }
    return isset(get_translations()['plan.' . $code]) ? translated('plan.' . $code) : escape_html($code);
}

// ---------- Platform-wide numbers (never affected by the table filters) ----------
$not_cancelled = array_filter($shops, fn ($s) => $s['status'] !== 'cancelled');
$expiring = count(array_filter($not_cancelled, fn ($s) => $s['subscription']['status'] === 'expiring'));
$active_without_cover = count(array_filter($shops, fn ($s) => $s['status'] === 'active' && in_array($s['subscription']['status'], ['expired', 'none'], true)));
$overdue = count(array_filter($billing_rows, fn ($r) => $r['payment_status'] === 'overdue' && $r['shop_status'] !== 'cancelled'));
$unpaid = count(array_filter($billing_rows, fn ($r) => in_array($r['payment_status'], ['unpaid', 'partial'], true) && $r['shop_status'] !== 'cancelled'));
$restricted = count(array_filter($billing_rows, fn ($r) => $r['access']['state'] === 'restricted' && ($r['access']['kind'] ?? '') === 'billing'));
$status_counts = ['active' => (int) $counts['shops_active'], 'pending_activation' => (int) $counts['shops_pending'],
                  'suspended' => (int) $counts['shops_suspended'], 'cancelled' => (int) $counts['shops_cancelled']];
$plan_counts = [];
foreach ($not_cancelled as $shop) {
    $key = $shop['plan'] ?? '';
    $plan_counts[$key] = ($plan_counts[$key] ?? 0) + 1;
}
arsort($plan_counts);

// ---------- Table filters (GET; kept in every link so "details" can come back to the same view) ----------
$shop_statuses = ['active', 'pending_activation', 'suspended', 'cancelled'];
$filters = [
    'q' => mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 60),
    'status' => in_array($_GET['status'] ?? '', $shop_statuses, true) ? $_GET['status'] : '',
    'plan' => (string) ($_GET['plan'] ?? ''),
    'sort' => in_array($_GET['sort'] ?? '', ['newest', 'name', 'expiry'], true) ? $_GET['sort'] : 'newest',
];
$plan_codes = array_values(array_unique(array_filter(array_merge(array_keys($plans), array_column($shops, 'plan')))));
if ($filters['plan'] !== 'none' && !in_array($filters['plan'], $plan_codes, true)) {
    $filters['plan'] = '';
}
$rows = array_values(array_filter($shops, function ($shop) use ($filters) {
    if ($filters['q'] !== '') {
        $haystack = mb_strtolower($shop['name_ar'] . ' ' . $shop['name_en'] . ' ' . $shop['cr_number']);
        if (!str_contains($haystack, mb_strtolower($filters['q']))) {
            return false;
        }
    }
    if ($filters['status'] !== '' && $shop['status'] !== $filters['status']) {
        return false;
    }
    if ($filters['plan'] === 'none' && $shop['plan'] !== null) {
        return false;
    }
    if ($filters['plan'] !== '' && $filters['plan'] !== 'none' && $shop['plan'] !== $filters['plan']) {
        return false;
    }
    return true;
}));
usort($rows, function ($a, $b) use ($filters) {
    return match ($filters['sort']) {
        'name' => strcmp(mb_strtolower($a['name_en']), mb_strtolower($b['name_en'])),
        // Soonest end of coverage first; shops without coverage at the end
        'expiry' => strcmp($a['subscription']['covered_until'] ?? $a['end_date'] ?? '9999', $b['subscription']['covered_until'] ?? $b['end_date'] ?? '9999'),
        default => strcmp((string) $b['created_at'], (string) $a['created_at']),
    } ?: $a['id'] <=> $b['id'];
});
$per_page = 10;
$total = count($rows);
$pages = max(1, (int) ceil($total / $per_page));
$page = min($pages, max(1, (int) ($_GET['page'] ?? 1)));
$page_rows = array_slice($rows, ($page - 1) * $per_page, $per_page);
$filtered = $filters['q'] !== '' || $filters['status'] !== '' || $filters['plan'] !== '';
$query = fn (array $changes = []) => http_build_query(array_filter(array_merge($filters, ['page' => $page], $changes),
    fn ($v, $k) => $v !== '' && !($k === 'sort' && $v === 'newest') && !($k === 'page' && (int) $v === 1), ARRAY_FILTER_USE_BOTH));
$list_link = fn (array $changes = []) => '/admin.php' . (($q = $query($changes)) === '' ? '' : '?' . $q) . '#shops';
$return_to = '/admin.php' . (($q = $query()) === '' ? '' : '?' . $q);
$count_html = bilingual($total . ' من ' . count($shops) . ' محل', $total . ' of ' . count($shops) . ' shops');

/** The table of shops with its pages (also sent alone, as JSON, for the instant filters). */
$render_results = function () use ($page_rows, $shops, $plans, $period_versions, $billing_ready, $pages, $page, $list_link, $return_to) {
    if ($page_rows === []) {
        if ($shops === []) {
            render_empty_state('store', 'لا توجد محلات مسجلة بعد', 'No shops registered yet', 'أضف أول محل من زر "إضافة محل".', 'Add the first shop with "Add shop".');
        } else {
            render_empty_state('search', 'لا توجد محلات تطابق الفلاتر', 'No shops match the filters', 'غيّر البحث أو أعد ضبط الفلاتر.', 'Change the search or reset the filters.');
        }
        return;
    }
    ?>
    <div class="table-wrapper">
      <table class="data-table overview-table">
        <thead><tr>
          <th scope="col"><?= bilingual('المحل', 'Shop') ?></th>
          <th scope="col"><?= bilingual('الباقة', 'Plan') ?></th>
          <th scope="col"><?= bilingual('حالة المحل', 'Shop status') ?></th>
          <th scope="col"><?= bilingual('الاشتراك', 'Subscription') ?></th>
          <th scope="col"><span class="visually-hidden"><?= translated('common.actions') ?></span></th>
        </tr></thead>
        <tbody>
          <?php foreach ($page_rows as $shop): ?>
            <?php $sub = $shop['subscription']; ?>
            <tr data-shop-row="<?= (int) $shop['id'] ?>">
              <td data-label="<?= escape_html(tx('المحل', 'Shop')) ?>"><?= bilingual_field($shop, 'name', 'span', 'shop-name') ?>
                <div class="shop-cr"><?= bilingual('س.ت', 'CR') ?> <?= ltr_text($shop['cr_number']) ?></div></td>
              <td data-label="<?= escape_html(tx('الباقة', 'Plan')) ?>"><?= overview_period_plan($shop, $period_versions, $plans) ?></td>
              <td data-label="<?= escape_html(tx('حالة المحل', 'Shop status')) ?>"><?= status_badge('shop', $shop['status']) ?></td>
              <td data-label="<?= escape_html(tx('الاشتراك', 'Subscription')) ?>">
                <?php if ($sub['period'] === null): ?><?= overview_sub_badge('none') ?>
                <?php else: ?>
                  <?= overview_sub_badge($sub['status']) ?>
                  <div class="coverage"><?= $sub['covered_until'] !== null
                      ? bilingual('مغطّى حتى', 'Covered until') . ' ' . format_date($sub['covered_until'])
                      : ($sub['status'] === 'upcoming' ? bilingual('يبدأ', 'Starts') . ' ' . format_date($sub['period']['start_date'])
                          : bilingual('انتهى', 'Ended') . ' ' . format_date($sub['period']['end_date'])) ?></div>
                <?php endif; ?>
              </td>
              <td class="actions-cell">
                <?php if ($billing_ready): ?>
                  <a class="button button-outline button-small" href="/admin-subscription.php?shop_id=<?= (int) $shop['id'] ?>&amp;return=<?= rawurlencode($return_to) ?>"
                     aria-label="<?= escape_html(tx('تفاصيل ', 'Details of ') . tx($shop['name_ar'], $shop['name_en'])) ?>"><?= bilingual('التفاصيل', 'Details') ?></a>
                <?php else: ?>
                  <a class="button button-outline button-small" href="/admin-shops.php"><?= bilingual('التفاصيل', 'Details') ?></a>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($pages > 1): ?>
      <nav class="pagination" aria-label="<?= escape_html(tx('صفحات النتائج', 'Result pages')) ?>">
        <?php if ($page > 1): ?><a class="button button-outline button-small" data-page="<?= $page - 1 ?>" href="<?= escape_html($list_link(['page' => $page - 1])) ?>"><?= bilingual('السابق', 'Previous') ?></a><?php endif; ?>
        <span class="num"><?= bilingual('صفحة ' . $page . ' من ' . $pages, 'Page ' . $page . ' of ' . $pages) ?></span>
        <?php if ($page < $pages): ?><a class="button button-outline button-small" data-page="<?= $page + 1 ?>" href="<?= escape_html($list_link(['page' => $page + 1])) ?>"><?= bilingual('التالي', 'Next') ?></a><?php endif; ?>
      </nav>
    <?php endif; ?>
    <?php
};

// Instant filters: only the table, the count and the pages (same filters and rules as the full page)
if (($_GET['partial'] ?? '') === 'shops') {
    ob_start();
    $render_results();
    send_json(['html' => ob_get_clean(), 'count' => $count_html, 'filtered' => $filtered || $filters['sort'] !== 'newest', 'page' => $page, 'pages' => $pages]);
}

// ---------- Chart data (real counts; one fixed colour per category, the same in every chart type) ----------
$status_colours = ['active' => '#2f8a5f', 'pending_activation' => '#c98a17', 'suspended' => '#c0392b', 'cancelled' => '#8f96a3'];
$status_chart = [];
foreach ($status_counts as $status => $value) {
    [$ar, $en] = get_translations()['shop.' . $status];
    $status_chart[] = ['key' => $status, 'ar' => $ar, 'en' => $en, 'value' => $value, 'color' => $status_colours[$status], 'href' => '/admin.php?status=' . $status . '#shops'];
}
$plan_palette = ['#6b1d2a', '#2f5d8a', '#2f8a7a', '#b7791f', '#7c5aa6', '#5b6472'];
$plan_order = array_values(array_unique(array_merge(array_keys($plans), $plan_codes)));
$plan_chart = [];
foreach ($plan_counts as $code => $value) {
    $code = (string) $code;
    [$ar, $en] = $code === '' ? ['بدون اشتراك', 'No subscription'] : (get_translations()['plan.' . $code] ?? overview_plan_texts($code, $plans));
    $index = array_search($code, $plan_order, true);
    $plan_chart[] = ['key' => $code === '' ? 'none' : $code, 'ar' => $ar, 'en' => $en, 'value' => $value,
        'color' => $code === '' ? '#9ca3af' : $plan_palette[($index === false ? 0 : $index) % count($plan_palette)],
        'href' => '/admin.php?plan=' . ($code === '' ? 'none' : rawurlencode($code)) . '#shops'];
}

/** A summary chart: horizontal bars rendered on the server (works without JavaScript); the script can switch type. */
function render_summary_chart(string $id, string $title_ar, string $title_en, array $items, string $empty_ar, string $empty_en): void
{
    $max = max(1, $items === [] ? 1 : max(array_column($items, 'value')));
    ?>
    <div class="summary-chart" data-chart-id="<?= $id ?>" data-chart="<?= escape_html(json_encode($items, JSON_UNESCAPED_UNICODE)) ?>"
         data-empty-ar="<?= escape_html($empty_ar) ?>" data-empty-en="<?= escape_html($empty_en) ?>">
      <div class="summary-chart-head">
        <h3 class="summary-title" id="<?= $id ?>-title"><?= bilingual($title_ar, $title_en) ?></h3>
        <div class="chart-switch" role="group" aria-labelledby="<?= $id ?>-title" hidden>
          <?php foreach (['bars' => ['chart-bar', 'أشرطة أفقية', 'Horizontal bars'], 'columns' => ['chart-column', 'أعمدة', 'Columns'], 'doughnut' => ['chart-pie', 'دائري', 'Doughnut']] as $type => [$icon_name, $ar, $en]): ?>
            <button type="button" class="chart-switch-button" data-chart-type="<?= $type ?>" aria-pressed="<?= $type === 'bars' ? 'true' : 'false' ?>"
                    title="<?= escape_html(tx($ar, $en)) ?>" data-ar-title="<?= escape_html($ar) ?>" data-en-title="<?= escape_html($en) ?>">
              <?= icon($icon_name) ?><?= bilingual($ar, $en, 'span', 'visually-hidden') ?></button>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="chart-body" data-type="bars">
        <?php if ($items === []): ?>
          <p class="chart-empty"><?= bilingual($empty_ar, $empty_en) ?></p>
        <?php else: ?>
          <ul class="bar-list">
            <?php foreach ($items as $item): ?>
              <li><a href="<?= escape_html($item['href']) ?>">
                <span class="bar-label"><?= bilingual($item['ar'], $item['en']) ?></span>
                <span class="bar-track"><?php if ($item['value'] > 0): ?><span class="bar-fill" style="background-color: <?= $item['color'] ?>; inline-size: <?= round(100 * $item['value'] / $max) ?>%"></span><?php endif; ?></span>
                <span class="bar-value num"><?= (int) $item['value'] ?></span></a></li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>
    </div>
    <?php
}

render_app_start($account, '/admin.php', 'Overview');
?>
<div class="admin-overview">
<div class="page-header">
  <div>
    <h1 class="page-title"><?= bilingual('نظرة عامة على المنصة', 'Platform overview') ?></h1>
    <p class="page-description"><?= bilingual('حالة المحلات والاشتراكات وطلبات الدعم في مكان واحد.', 'Shops, subscriptions and support requests in one place.') ?></p>
  </div>
  <div class="page-actions">
    <a class="button button-primary" href="/admin-shops.php?register=1"><?= icon('plus') ?><?= bilingual('إضافة محل', 'Add shop') ?></a>
  </div>
</div>

<?php if ($settings !== null && ($gaps = billing_configuration_gaps($settings)) !== []): ?>
  <?php $gap_text = ['tax_not_configured' => ['ضريبة الاشتراكات غير مُعدّة', 'Subscription tax is not configured'],
      'tax_rate_missing' => ['نسبة الضريبة غير محددة', 'The VAT rate is missing'],
      'company_name_missing' => ['اسم الشركة غير مُدخل', 'The company name is missing'],
      'access_policy_not_decided' => ['سياسة الوصول غير محددة', 'The access policy is not decided']]; ?>
  <details class="setup-notice admin-msg" data-tone="warning">
    <summary><?= icon('settings', 'icon admin-msg-icon') ?>
      <span><?= bilingual('إعداد الفوترة غير مكتمل: لا تُصدر فواتير مدفوعة حتى يكتمل', 'Billing setup is incomplete: paid invoices cannot be issued yet') ?>
        <span class="setup-notice-count num">(<?= count($gaps) ?>)</span></span>
      <span class="setup-notice-more"><?= bilingual('التفاصيل', 'Details') ?></span></summary>
    <ul>
      <?php foreach ($gaps as $gap): ?><li><?= bilingual(...($gap_text[$gap] ?? [$gap, $gap])) ?></li><?php endforeach; ?>
    </ul>
    <a class="button button-outline button-small" href="/admin-billing-settings.php"><?= bilingual('إكمال الإعداد', 'Complete the setup') ?></a>
  </details>
<?php endif; ?>

<section aria-labelledby="kpi-title">
  <h2 class="visually-hidden" id="kpi-title"><?= bilingual('أهم الأرقام', 'Key numbers') ?></h2>
  <div class="kpi-grid">
    <?php
    $kpis = [
        ['store', 'محلات نشطة', 'Active shops', $status_counts['active'], '/admin.php?status=active#shops', 'primary'],
        ['clock', 'بانتظار التفعيل', 'Awaiting activation', $status_counts['pending_activation'], '/admin.php?status=pending_activation#shops', 'warning'],
        ['calendar', 'اشتراكات تنتهي خلال 30 يومًا', 'Subscriptions ending within 30 days', $expiring, $billing_ready ? '/admin-renewals.php?expiry=30' : '/admin-shops.php', 'warning'],
        ['life-buoy', 'طلبات دعم مفتوحة', 'Open support requests', $open_tickets, '/admin-support.php', 'info'],
    ];
    foreach ($kpis as [$icon_name, $ar, $en, $value, $href, $tone]): ?>
      <a class="kpi-card" data-tone="<?= $tone ?>" href="<?= escape_html($href) ?>">
        <span class="kpi-icon"><?= icon($icon_name) ?></span>
        <span class="kpi-label"><?= bilingual($ar, $en) ?></span>
        <?php // The visible number may count up (aria-hidden); screen readers get the final value once ?>
        <span class="kpi-value num" data-count="<?= (int) $value ?>" aria-hidden="true"><?= (int) $value ?></span>
        <span class="visually-hidden"><?= (int) $value ?></span>
      </a>
    <?php endforeach; ?>
  </div>
</section>

<?php
$attention = array_values(array_filter([
    [$status_counts['pending_activation'], 'warning', 'محل بانتظار تفعيل المدير', 'shop(s) waiting for the manager to activate', 'إعادة إرسال الدعوة', 'Resend the invitation', '/admin-shops.php'],
    [$overdue, 'danger', 'محل لديه فاتورة متأخرة السداد', 'shop(s) with an overdue invoice', 'تسجيل الدفع', 'Record the payment', '/admin-renewals.php?payment=overdue'],
    [$restricted, 'danger', 'محل مقيّد الوصول بسبب الفوترة', 'shop(s) restricted by billing', 'التجديد أو الدفع', 'Renew or record payment', '/admin-renewals.php'],
    [$active_without_cover, 'danger', 'محل نشط بلا اشتراك ساري', 'active shop(s) without current coverage', 'تجديد الاشتراك', 'Renew the subscription', '/admin-renewals.php?status=expired'],
    [$expiring, 'warning', 'اشتراك ينتهي خلال 30 يومًا', 'subscription(s) ending within 30 days', 'التجديد المبكر', 'Renew early', '/admin-renewals.php?expiry=30'],
    [$unpaid, 'warning', 'محل لديه فاتورة غير مدفوعة بالكامل', 'shop(s) with an unpaid invoice', 'متابعة الدفع', 'Follow up payment', '/admin-renewals.php?payment=unpaid'],
    [(int) ($ticket_counts['open'] ?? 0), 'info', 'طلب دعم جديد بلا رد', 'new support request(s) without a reply', 'الرد على الطلب', 'Reply', '/admin-support.php?status=open'],
    [(int) $counts['renewals_open'], 'info', 'طلب تجديد مفتوح', 'open renewal request(s)', 'مراجعة الطلب', 'Review', '/admin-renewals.php'],
], fn ($item) => $item[0] > 0));
?>
<?php if ($attention === []): ?>
  <p class="attention-ok admin-msg" data-tone="success" role="status" id="attention"><?= icon('check', 'icon admin-msg-icon') ?>
    <span><strong><?= bilingual('لا شيء يحتاج انتباهك الآن', 'Nothing needs your attention right now') ?></strong>
      · <?= bilingual('لا تفعيل معلّق، ولا فواتير متأخرة، ولا اشتراكات تنتهي قريبًا، ولا طلبات دعم جديدة.',
          'No pending activations, overdue invoices, subscriptions ending soon or new support requests.') ?></span></p>
<?php else: ?>
  <section class="panel attention" id="attention" aria-labelledby="attention-title">
    <h2 class="section-title" id="attention-title"><?= bilingual('يحتاج انتباهك', 'Needs your attention') ?></h2>
    <ul class="attention-list">
      <?php foreach ($attention as [$count, $tone, $ar, $en, $action_ar, $action_en, $href]): ?>
        <li data-tone="<?= $tone ?>">
          <span class="attention-count num"><?= (int) $count ?></span>
          <span class="attention-text"><?= bilingual($ar, $en) ?></span>
          <a class="attention-action" href="<?= escape_html($href) ?>"><?= bilingual($action_ar, $action_en) ?><?= icon('chevron-left', 'icon kpi-arrow') ?></a>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>
<?php endif; ?>

<section class="panel summary" aria-labelledby="summary-title">
  <div class="section-title-row">
    <h2 class="section-title" id="summary-title"><?= bilingual('ملخص المنصة', 'Platform summary') ?></h2>
    <span class="scope-chip"><?= bilingual('كل المحلات · لا تتأثر بفلاتر الجدول', 'All shops · not affected by the table filters') ?></span>
  </div>
  <div class="summary-cols">
    <?php render_summary_chart('chart-status', 'حالات المحلات', 'Shop statuses', $status_chart, 'لا توجد محلات بعد.', 'No shops yet.'); ?>
    <?php render_summary_chart('chart-plan', 'الباقة الحالية (المحلات غير الملغاة)', 'Current plan (shops not cancelled)', $plan_chart, 'لا توجد محلات غير ملغاة.', 'No shops that are not cancelled.'); ?>
  </div>
</section>

<section class="panel shops-panel" id="shops" aria-labelledby="shops-title">
  <div class="section-title-row">
    <h2 class="section-title" id="shops-title"><?= bilingual('المحلات', 'Shops') ?></h2>
    <span class="result-count" id="shops-count" role="status"><?= $count_html ?></span>
  </div>
  <form class="overview-filters" id="shop-filters" method="get" action="/admin.php#shops" role="search">
    <div class="filter-field filter-search">
      <label for="f-q"><?= bilingual('بحث بالاسم أو السجل التجاري', 'Search by name or CR') ?></label>
      <input class="form-input" id="f-q" name="q" type="search" value="<?= escape_html($filters['q']) ?>" maxlength="60" autocomplete="off">
    </div>
    <div class="filter-field">
      <label for="f-status"><?= bilingual('حالة المحل', 'Shop status') ?></label>
      <select class="form-input" id="f-status" name="status">
        <option value="" data-ar="كل الحالات" data-en="All statuses"><?= tx('كل الحالات', 'All statuses') ?></option>
        <?php foreach ($shop_statuses as $status): ?>
          <?php [$st_ar, $st_en] = get_translations()['shop.' . $status]; ?>
          <option value="<?= $status ?>" data-ar="<?= escape_html($st_ar) ?>" data-en="<?= escape_html($st_en) ?>" <?= $filters['status'] === $status ? 'selected' : '' ?>><?= escape_html(tx($st_ar, $st_en)) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="filter-field">
      <label for="f-plan"><?= bilingual('الباقة', 'Plan') ?></label>
      <select class="form-input" id="f-plan" name="plan">
        <option value="" data-ar="كل الباقات" data-en="All plans"><?= tx('كل الباقات', 'All plans') ?></option>
        <?php foreach ($plan_codes as $code): ?>
          <?php [$plan_ar, $plan_en] = overview_plan_texts($code, $plans); ?>
          <option value="<?= escape_html($code) ?>" data-ar="<?= escape_html($plan_ar) ?>" data-en="<?= escape_html($plan_en) ?>" <?= $filters['plan'] === $code ? 'selected' : '' ?>><?= escape_html(tx($plan_ar, $plan_en)) ?></option>
        <?php endforeach; ?>
        <option value="none" <?= $filters['plan'] === 'none' ? 'selected' : '' ?> data-ar="بدون اشتراك" data-en="No subscription"><?= tx('بدون اشتراك', 'No subscription') ?></option>
      </select>
    </div>
    <div class="filter-field">
      <label for="f-sort"><?= bilingual('الترتيب', 'Sort') ?></label>
      <select class="form-input" id="f-sort" name="sort">
        <option value="newest" <?= $filters['sort'] === 'newest' ? 'selected' : '' ?> data-ar="الأحدث تسجيلًا" data-en="Newest first"><?= tx('الأحدث تسجيلًا', 'Newest first') ?></option>
        <option value="name" <?= $filters['sort'] === 'name' ? 'selected' : '' ?> data-ar="الاسم" data-en="Name"><?= tx('الاسم', 'Name') ?></option>
        <option value="expiry" <?= $filters['sort'] === 'expiry' ? 'selected' : '' ?> data-ar="أقرب انتهاء للتغطية" data-en="Coverage ending soonest"><?= tx('أقرب انتهاء للتغطية', 'Coverage ending soonest') ?></option>
      </select>
    </div>
    <div class="filter-actions">
      <?php // "Apply" is for browsers without JavaScript; with it, every change applies at once (admin-overview.js) ?>
      <button type="submit" class="button button-primary filter-submit"><?= icon('search') ?><?= bilingual('تطبيق', 'Apply') ?></button>
      <a class="button button-outline" href="/admin.php#shops" data-action="reset-filters" <?= $filtered || $filters['sort'] !== 'newest' ? '' : 'hidden' ?>><?= bilingual('إعادة الضبط', 'Reset') ?></a>
    </div>
  </form>
  <p class="admin-msg shops-error" data-tone="error" id="shops-error" role="alert" hidden><?= icon('circle-x', 'icon admin-msg-icon') ?>
    <span><?= bilingual('تعذّر تحديث الجدول. تحقق من الاتصال ثم حاول مرة أخرى.', 'The table could not be updated. Check the connection and try again.') ?></span></p>
  <div id="shops-results" class="shops-results"><?php $render_results(); ?></div>
</section>
</div>
<?php
render_app_end(['/assets/js/admin-overview.js']);
