<?php
/*
 * Platform administrator: Subscriptions overview.
 *
 * Five clickable metrics (real values; they overlap, e.g. a current shop may also have a scheduled period), one compact
 * setup notice, instant filters (search, plan, subscription status, payment status, expiry, sort; ?partial=rows answers
 * only the table as JSON), a focused table (shop, plan, coverage with a remaining-coverage bar, subscription status,
 * payment status, actions) and a CSV export of the same filtered rows. Billing cycle, agreed price, period dates,
 * plan version and scheduled periods are on the details page (/admin-subscription.php?shop_id=N).
 * The shop's administrative status (suspended) is shown separately from the subscription and payment status.
 * Dates and remaining days use the Bahrain date (get_today()).
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/views/billing_views.php';

$account = require_capability_page('admin');
require_billing_schema(false);
$today = get_today();

const SUBSCRIPTION_SORTS = [
    'covered_until-asc' => ['أقرب انتهاء أولًا', 'Ending soonest'], 'covered_until-desc' => ['أبعد انتهاء أولًا', 'Ending latest'],
    'name-asc' => ['اسم المحل', 'Shop name'], 'balance-desc' => ['أعلى رصيد مستحق', 'Highest balance'],
    'payment_status-asc' => ['حالة الدفع', 'Payment status'], 'status-asc' => ['حالة الاشتراك', 'Subscription status'],
];

function overview_filters(array $query): array
{
    $plans = array_column(list_plans(), 'code');
    $pick = fn (string $name, array $allowed) => in_array($query[$name] ?? '', $allowed, true) ? $query[$name] : '';
    $sort = ($query['sort'] ?? 'covered_until') . '-' . (($query['direction'] ?? 'asc') === 'desc' ? 'desc' : 'asc');
    [$sort_column, $direction] = explode('-', isset(SUBSCRIPTION_SORTS[$sort]) ? $sort : 'covered_until-asc');
    return [
        'search' => mb_substr(trim((string) ($query['q'] ?? '')), 0, 60),
        'plan' => $pick('plan', $plans),
        'status' => $pick('status', ['active', 'valid', 'expiring', 'upcoming', 'expired', 'none', 'suspended', 'scheduled']),
        'payment' => $pick('payment', array_merge(PAYMENT_STATUSES, ['outstanding'])),
        'expiry' => $pick('expiry', ['7', '30', '90', 'expired']),
        'sort' => $sort_column, 'direction' => $direction,
        'page' => max(1, (int) ($query['page'] ?? 1)),
    ];
}

$filters = overview_filters($_GET);
$overview = subscription_overview($filters, $today);
$query_values = function (array $changes = []) use ($filters): array {
    $values = array_merge(['q' => $filters['search'], 'plan' => $filters['plan'], 'status' => $filters['status'], 'payment' => $filters['payment'],
        'expiry' => $filters['expiry'], 'sort' => $filters['sort'], 'direction' => $filters['direction'], 'page' => $filters['page']], $changes);
    return array_filter($values, fn ($v, $k) => $v !== '' && $v !== null && !($k === 'sort' && $v === 'covered_until')
        && !($k === 'direction' && $v === 'asc') && !($k === 'page' && (int) $v === 1), ARRAY_FILTER_USE_BOTH);
};
$query_for = fn (array $changes = []) => (($q = http_build_query($query_values($changes))) === '' ? '' : '?' . $q);
$filtered = $filters['search'] !== '' || $filters['plan'] !== '' || $filters['status'] !== '' || $filters['payment'] !== '' || $filters['expiry'] !== '';
$return_to = '/admin-renewals.php' . $query_for();

/** Coverage: "Covered until" + days, and a remaining-coverage bar only when today sits inside a known continuous interval. */
function subscription_coverage_cell(array $row, string $today): string
{
    $status = $row['status'];
    if ($status === 'none' || $row['period_start'] === null) {
        return '<span class="coverage-empty">' . bilingual('لا توجد فترة', 'No period') . '</span>';
    }
    if ($status === 'upcoming') {
        return '<div class="coverage-line">' . bilingual('يبدأ', 'Starts') . ' ' . format_date($row['period_start']) . '</div>'
            . '<div class="coverage-days" data-tone="info">' . bilingual('بعد ' . (int) $row['remaining_days'] . ' يوم', 'in ' . (int) $row['remaining_days'] . ' days') . '</div>';
    }
    if ($status === 'expired') {
        return '<div class="coverage-line">' . bilingual('انتهت', 'Ended') . ' ' . format_date($row['period_end']) . '</div>'
            . '<div class="coverage-days" data-tone="danger">' . bilingual('منذ ' . abs((int) $row['remaining_days']) . ' يوم', abs((int) $row['remaining_days']) . ' days ago') . '</div>';
    }
    // valid / expiring: covered today
    $days = (int) $row['remaining_days'];
    $html = '<div class="coverage-line">' . bilingual('مغطى حتى', 'Covered until') . ' ' . format_date($row['covered_until']) . '</div>'
        . '<div class="coverage-days" data-tone="' . ($status === 'expiring' ? 'warning' : 'success') . '">'
        . bilingual('متبقٍ ' . $days . ' يوم', $days . ' days left') . '</div>';
    if ($row['coverage_start'] !== null && $row['covered_until'] !== null) {
        $total = days_between($row['coverage_start'], $row['covered_until']);
        if ($total > 0) {
            $share = max(0, min(100, round($days / $total * 100, 1)));
            $label_ar = 'التغطية المتبقية: ' . $days . ' من ' . $total . ' يومًا متصلة (' . $row['coverage_start'] . ' ← ' . $row['covered_until'] . ')';
            $label_en = 'Remaining coverage: ' . $days . ' of ' . $total . ' continuous days (' . $row['coverage_start'] . ' → ' . $row['covered_until'] . ')';
            $html .= '<span class="coverage-bar" data-tone="' . ($status === 'expiring' ? 'warning' : 'success') . '" role="img"'
                . ' aria-label="' . escape_html(tx($label_ar, $label_en)) . '" title="' . escape_html(tx($label_ar, $label_en)) . '"'
                . ' data-ar-title="' . escape_html($label_ar) . '" data-en-title="' . escape_html($label_en) . '">'
                . '<span class="coverage-bar-fill" style="inline-size: ' . $share . '%"></span></span>';
        }
    }
    return $html;
}

/** The table (also answered alone as JSON for the instant filters). */
$render_rows = function () use ($overview, $filtered, $today, $query_for, $return_to): void {
    if ($overview['rows'] === []) {
        echo '<div class="subs-empty">';
        if ($filtered) {
            render_empty_state('search', 'لا توجد نتائج', 'No results', 'لا توجد محلات تطابق البحث أو الفلاتر.', 'No shops match the search or the filters.');
        } else {
            render_empty_state('store', 'لا توجد محلات بعد', 'No shops yet', 'سجّل محلًا من صفحة المحلات ثم أنشئ اشتراكه هنا.', 'Register a shop on the Shops page, then create its subscription here.');
        }
        echo '</div>';
        return;
    }
    ?>
    <div class="table-wrapper">
      <table class="data-table subs-table">
        <thead><tr>
          <th scope="col"><?= bilingual('المحل', 'Shop') ?></th>
          <th scope="col"><?= bilingual('الباقة', 'Plan') ?></th>
          <th scope="col"><?= bilingual('التغطية', 'Coverage') ?></th>
          <th scope="col"><?= bilingual('حالة الاشتراك', 'Subscription') ?></th>
          <th scope="col"><?= bilingual('حالة الدفع', 'Payment') ?></th>
          <th scope="col"><span class="visually-hidden"><?= translated('common.actions') ?></span></th>
        </tr></thead>
        <tbody>
          <?php foreach ($overview['page_rows'] as $row): ?>
            <?php $id = $row['shop_id']; $details = '/admin-subscription.php?shop_id=' . $id . '&return=' . rawurlencode($return_to); $name = tx($row['name_ar'], $row['name_en']); ?>
            <tr data-shop-row="<?= $id ?>" data-status="<?= escape_html($row['status']) ?>">
              <td data-label="<?= escape_html(tx('المحل', 'Shop')) ?>">
                <div class="subs-shop"><strong><?= bilingual($row['name_ar'], $row['name_en']) ?></strong>
                  <?php // The administrative status is separate from the subscription: a suspended shop has no access whatever its coverage ?>
                  <?php if ($row['shop_status'] !== 'active'): ?><?= status_badge('shop', $row['shop_status']) ?><?php endif; ?></div>
                <div class="subs-meta"><?= bilingual('س.ت', 'CR') ?> <?= ltr_text($row['cr_number']) ?></div>
              </td>
              <td data-label="<?= escape_html(tx('الباقة', 'Plan')) ?>"><?= $row['plan'] === null ? '<span class="muted-text">—</span>'
                  : bilingual((string) ($row['plan_name_ar'] ?? $row['plan']), (string) ($row['plan_name_en'] ?? $row['plan'])) ?></td>
              <td data-label="<?= escape_html(tx('التغطية', 'Coverage')) ?>" class="coverage-cell">
                <?= subscription_coverage_cell($row, $today) ?>
                <?php if ($row['scheduled'] && $row['status'] !== 'upcoming'): ?><span class="subs-tag" data-tone="info"><?= bilingual('فترة مجدولة', 'Scheduled period') ?></span><?php endif; ?>
              </td>
              <td data-label="<?= escape_html(tx('حالة الاشتراك', 'Subscription')) ?>">
                <?= billing_badge('sub', $row['status']) ?>
                <?php if ($row['access']['state'] !== 'full'): ?>
                  <div class="subs-access"><?= billing_badge('access', $row['access']['state']) ?>
                    <?php if ($row['shop_status'] === 'suspended'): ?><span class="subs-meta"><?= bilingual('موقوف إداريًا', 'Suspended by admin') ?></span><?php endif; ?></div>
                <?php endif; ?>
              </td>
              <td data-label="<?= escape_html(tx('حالة الدفع', 'Payment')) ?>">
                <?= billing_badge('pay', $row['payment_status']) ?>
                <?php if ($row['balance_fils'] > 0): ?><div class="subs-meta"><?= bilingual('الرصيد', 'Balance') ?> <?= money_cell($row['balance_fils']) ?></div><?php endif; ?>
              </td>
              <td class="actions-cell">
                <div class="row-actions">
                  <a class="button button-outline button-small" href="<?= escape_html($details) ?>" aria-label="<?= escape_html(tx('تفاصيل اشتراك ', 'Subscription details of ') . $name) ?>"><?= bilingual('التفاصيل', 'Details') ?></a>
                  <a class="button button-primary button-small" href="<?= escape_html($details) ?>#renew" aria-label="<?= escape_html(($row['status'] === 'none' ? tx('إنشاء اشتراك لـ ', 'Create a subscription for ') : tx('تجديد اشتراك ', 'Renew the subscription of ')) . $name) ?>"><?= $row['status'] === 'none' ? bilingual('إنشاء', 'Create') : bilingual('تجديد', 'Renew') ?></a>
                  <div class="row-menu">
                    <button type="button" class="button button-ghost button-small row-menu-toggle" aria-haspopup="menu" aria-expanded="false" aria-controls="subs-menu-<?= $id ?>"
                            aria-label="<?= escape_html(tx('إجراءات أخرى: ', 'More actions: ') . $name) ?>"><?= icon('ellipsis-vertical') ?></button>
                    <div class="row-menu-list" role="menu" id="subs-menu-<?= $id ?>" hidden>
                      <a role="menuitem" tabindex="-1" href="<?= escape_html($details) ?>#billing"><?= icon('receipt-text') ?><?= bilingual('الفواتير والمدفوعات', 'Invoices & payments') ?></a>
                      <a role="menuitem" tabindex="-1" href="<?= escape_html($details) ?>#history"><?= icon('history') ?><?= bilingual('السجل', 'History') ?></a>
                      <a role="menuitem" tabindex="-1" href="/admin-shops.php?q=<?= rawurlencode((string) $row['cr_number']) ?>"><?= icon('store') ?><?= bilingual('المحل في صفحة المحلات', 'Shop on the Shops page') ?></a>
                    </div>
                  </div>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($overview['pages'] > 1): ?>
      <nav class="pagination" aria-label="<?= tx('الصفحات', 'Pages') ?>">
        <?php if ($overview['page'] > 1): ?><a class="button button-outline button-small" data-page="<?= $overview['page'] - 1 ?>" href="<?= escape_html('/admin-renewals.php' . $query_for(['page' => $overview['page'] - 1])) ?>"><?= bilingual('السابق', 'Previous') ?></a><?php endif; ?>
        <span class="num"><?= bilingual('صفحة ' . $overview['page'] . ' من ' . $overview['pages'], 'Page ' . $overview['page'] . ' of ' . $overview['pages']) ?></span>
        <?php if ($overview['page'] < $overview['pages']): ?><a class="button button-outline button-small" data-page="<?= $overview['page'] + 1 ?>" href="<?= escape_html('/admin-renewals.php' . $query_for(['page' => $overview['page'] + 1])) ?>"><?= bilingual('التالي', 'Next') ?></a><?php endif; ?>
      </nav>
    <?php endif; ?>
    <?php
};
$count_html = bilingual($overview['total'] . ' محل', $overview['total'] . ' shops');

if (($_GET['partial'] ?? '') === 'rows') {
    ob_start(); $render_rows(); $html = ob_get_clean();
    send_json(['html' => $html, 'count' => $count_html, 'filtered' => $filtered, 'export' => '/admin-subscriptions-export.php' . $query_for(['page' => ''])]);
}

render_app_start($account, '/admin-renewals.php', 'Subscriptions');
$cards = $overview['cards'];
// Clickable metrics: [key, icon, label, value html, count for the animation, destination, tone when not zero]
$metrics = [
    ['current', 'circle-check', ['سارية', 'Current'], $cards['active'], '?status=active', 'success'],
    ['expiring', 'clock', ['تنتهي خلال 30 يومًا', 'Expiring within 30 days'], $cards['expiring'], '?status=expiring', 'warning'],
    ['expired', 'circle-x', ['منتهية', 'Expired'], $cards['expired'], '?status=expired', 'danger'],
    ['scheduled', 'calendar', ['محلات لها فترة مجدولة', 'Shops with scheduled periods'], $cards['scheduled'], '?status=scheduled', 'info'],
];
?>
<div class="admin-page subs-page">
<div class="page-header subs-header">
  <h1 class="page-title"><?= bilingual('الاشتراكات', 'Subscriptions') ?></h1>
  <div class="page-actions">
    <a class="button button-ghost button-small" href="/admin-plans.php"><?= icon('credit-card') ?><?= bilingual('الباقات والأسعار', 'Plans & prices') ?></a>
    <a class="button button-ghost button-small" href="/admin-billing-settings.php"><?= icon('settings') ?><?= bilingual('إعدادات الفوترة', 'Billing settings') ?></a>
  </div>
</div>

<?php render_billing_setup_notice($overview['settings']); ?>

<section class="subs-metrics" aria-label="<?= escape_html(tx('ملخص الاشتراكات', 'Subscriptions summary')) ?>">
  <?php foreach ($metrics as [$key, $icon_name, [$ar, $en], $value, $href, $tone]): ?>
    <a class="subs-metric" href="/admin-renewals.php<?= $href ?>" data-metric="<?= $key ?>" data-tone="<?= $value > 0 ? $tone : 'neutral' ?>">
      <span class="subs-metric-label"><?= icon($icon_name) ?><?= bilingual($ar, $en) ?></span>
      <span class="subs-metric-value num" data-count="<?= (int) $value ?>"><?= (int) $value ?></span>
    </a>
  <?php endforeach; ?>
  <a class="subs-metric subs-metric-money" href="/admin-renewals.php?payment=outstanding&amp;sort=balance&amp;direction=desc" data-metric="outstanding" data-tone="<?= $cards['outstanding_fils'] > 0 ? 'warning' : 'neutral' ?>">
    <span class="subs-metric-label"><?= icon('receipt-text') ?><?= bilingual('أرصدة فواتير غير مدفوعة', 'Unpaid invoice balances') ?></span>
    <span class="subs-metric-value"><span class="num ltr" data-count="<?= (int) $cards['outstanding_fils'] ?>" data-money="1"><?= escape_html(format_fils_as_bhd_display($cards['outstanding_fils'])) ?></span>
      <?= bilingual('د.ب', 'BHD', 'span', 'subs-metric-unit') ?></span>
    <span class="subs-metric-sub"><?= bilingual($cards['outstanding_shops'] . ' محل · لا تشمل الفترات القديمة غير المعروفة', $cards['outstanding_shops'] . ' shops · older unknown periods not included') ?></span>
  </a>
</section>
<p class="subs-metrics-note"><?= bilingual('الأرقام قد تتداخل: محل ساري قد تكون له فترة مجدولة أيضًا.', 'The figures can overlap: a current shop may also have a scheduled period.') ?></p>

<section class="panel subs-panel" id="subs" aria-label="<?= escape_html(tx('قائمة الاشتراكات', 'Subscription list')) ?>">
  <form class="subs-filters" id="subs-filters" method="get" action="/admin-renewals.php" role="search">
    <div class="filter-field filter-search">
      <label for="f-q"><?= bilingual('بحث', 'Search') ?></label>
      <input class="form-input" id="f-q" name="q" type="search" value="<?= escape_html($filters['search']) ?>" maxlength="60" autocomplete="off"
             data-ar-placeholder="اسم المحل أو السجل التجاري" data-en-placeholder="Shop name or CR" placeholder="<?= escape_html(tx('اسم المحل أو السجل التجاري', 'Shop name or CR')) ?>">
    </div>
    <?php
    $select = function (string $name, string $ar, string $en, array $options, string $current, string $all_ar = 'الكل', string $all_en = 'All'): void {
        echo '<div class="filter-field"><label for="f-' . $name . '">' . bilingual($ar, $en) . '</label><select class="form-input" id="f-' . $name . '" name="' . $name . '">';
        if ($all_ar !== '') {
            echo '<option value="" data-ar="' . escape_html($all_ar) . '" data-en="' . escape_html($all_en) . '">' . escape_html(tx($all_ar, $all_en)) . '</option>';
        }
        foreach ($options as $value => [$o_ar, $o_en]) {
            echo '<option value="' . escape_html((string) $value) . '"' . ($current === (string) $value ? ' selected' : '') . ' data-ar="' . escape_html($o_ar) . '" data-en="' . escape_html($o_en) . '">'
                . escape_html(tx($o_ar, $o_en)) . '</option>';
        }
        echo '</select></div>';
    };
    $plan_options = [];
    foreach (list_plans() as $plan) {
        $plan_options[$plan['code']] = [$plan['name_ar'] . ($plan['status'] === 'archived' ? ' (مؤرشفة)' : ''), $plan['name_en'] . ($plan['status'] === 'archived' ? ' (archived)' : '')];
    }
    $select('plan', 'الباقة', 'Plan', $plan_options, $filters['plan']);
    $select('status', 'الاشتراك', 'Subscription', ['active' => ['ساري (الكل)', 'Current (all)'], 'expiring' => ['ينتهي قريبًا', 'Expiring soon'],
        'upcoming' => ['لم يبدأ بعد', 'Not started yet'], 'scheduled' => ['له فترة مجدولة', 'Has a scheduled period'], 'expired' => ['منتهي', 'Expired'],
        'none' => ['بدون اشتراك', 'No subscription'], 'suspended' => ['المحل موقوف', 'Shop suspended']], $filters['status']);
    $pay_options = ['outstanding' => ['عليه رصيد مستحق', 'Has a balance due']];
    foreach (PAYMENT_STATUSES as $key) {
        $pay_options[$key] = array_slice(billing_label('pay', $key), 0, 2);
    }
    $select('payment', 'الدفع', 'Payment', $pay_options, $filters['payment']);
    $select('expiry', 'الانتهاء', 'Expiry', ['7' => ['خلال 7 أيام', 'Within 7 days'], '30' => ['خلال 30 يومًا', 'Within 30 days'],
        '90' => ['خلال 90 يومًا', 'Within 90 days'], 'expired' => ['انتهى', 'Already ended']], $filters['expiry']);
    $select('sort', 'الترتيب', 'Sort', SUBSCRIPTION_SORTS, $overview['sort'] . '-' . $overview['direction'], '', '');
    ?>
    <button type="submit" class="button button-primary filter-submit"><?= translated('common.filter') ?></button>
  </form>
  <div class="subs-toolbar">
    <span class="result-count" id="subs-count" role="status"><?= $count_html ?></span>
    <a class="button button-ghost button-small" href="/admin-renewals.php" data-action="reset-filters" <?= $filtered ? '' : 'hidden' ?>><?= icon('x') ?><?= bilingual('إعادة الضبط', 'Reset') ?></a>
    <a class="button button-outline button-small subs-export" id="subs-export" href="/admin-subscriptions-export.php<?= escape_html($query_for(['page' => ''])) ?>"
       title="<?= escape_html(tx('تصدير النتائج المعروضة (حسب الفلاتر)', 'Export the shown results (filtered)')) ?>"><?= icon('download') ?><?= bilingual('تصدير CSV', 'Export CSV') ?></a>
  </div>
  <p class="admin-msg subs-error" data-tone="error" id="subs-error" role="alert" hidden><?= icon('circle-x', 'icon admin-msg-icon') ?>
    <span><?= bilingual('تعذّر تحديث الجدول. تحقق من الاتصال ثم حاول مرة أخرى.', 'The table could not be updated. Check the connection and try again.') ?></span></p>
  <div id="subs-results" class="subs-results"><?php $render_rows(); ?></div>
</section>
</div>
<?php render_app_end(['/assets/js/admin-row-menu.js', '/assets/js/admin-subscriptions-list.js']); ?>
