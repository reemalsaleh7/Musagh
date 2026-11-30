<?php
/*
 * Platform administrator: registered shops and "Register shop" (FR02, FR03, FR04).
 *
 * The list (compact): search (shop name, CR, manager or shop email - the emails are on the Details page, not in the table),
 * shop status, plan, sort, count, reset and pages. With JavaScript the
 * filters apply at once (?partial=shops answers only the table as JSON); the URL keeps them, and "Details" comes back to
 * the same view. Cancelled and test shops stay listed. The plan shown is the VERSION each period was agreed with
 * (an older agreement keeps its own name), never the newest version's renamed label.
 * Each row: shop + CR, manager name, shop status, plan, subscription badge + "Covered until", branches, Details and a
 * keyboard-accessible "more actions" menu (Edit, Resend activation, Suspend / Reactivate / Cancel registration - each still confirmed).
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/shops.php';
require_once __DIR__ . '/../src/views/billing_views.php';

$account = require_capability_page('admin');
$shops = list_shops_for_admin();
// After migration 009 the first period is chosen like a renewal (plan version, cycle, price or an explicit free period)
$billing_ready = billing_schema_ready();
$billing_plans = $billing_ready ? list_plans(false) : [];
$all_plans = $billing_ready ? array_column(list_plans(true), null, 'code') : [];
// The plan VERSION each shown period was agreed with
$period_versions = $billing_ready ? get_database_connection()->query(
    'SELECT s.id, v.version, v.name_ar, v.name_en FROM subscriptions s JOIN subscription_plan_versions v ON v.id = s.plan_version_id'
)->fetchAll(PDO::FETCH_UNIQUE) : [];

/** [Arabic, English] base name of a plan code (the fixed names, else the plan's own names). */
function shop_plan_texts(string $code, array $all_plans): array
{
    return get_translations()['plan.' . $code] ?? (isset($all_plans[$code]) ? [$all_plans[$code]['name_ar'], $all_plans[$code]['name_en']] : [$code, $code]);
}

/** The plan of the period shown: the agreed version's own name (not the newest version's label). The version number is on the Details page. */
function shop_period_plan(array $shop, array $versions, array $all_plans): string
{
    $period = $shop['subscription']['period'];
    if ($period === null) {
        return '<span class="muted-text">—</span>';
    }
    if (isset($versions[$period['id']])) {
        $v = $versions[$period['id']];
        return bilingual($v['name_ar'], $v['name_en'], 'span', 'plan-cell');
    }
    return bilingual(...shop_plan_texts((string) $period['plan'], $all_plans));
}

/** The shop's current values for the Edit dialog and the confirmation dialogs, as JSON in a data attribute. */
function shop_form_values(array $shop): string
{
    $values = [
        'shop_id'    => (int) $shop['id'],
        'name_ar'    => $shop['name_ar'],
        'name_en'    => $shop['name_en'],
        'cr_number'  => $shop['cr_number'],
        'phone'      => $shop['phone'],
        'address_ar' => $shop['address_ar'],
        'address_en' => $shop['address_en'],
        'shop_email' => $shop['email'],
    ];
    return escape_html(json_encode($values, JSON_UNESCAPED_UNICODE));
}

/** A labelled input for the Edit dialog (ids start with "edit-" so they differ from the Register dialog). */
function render_edit_shop_field(string $name, string $label_ar, string $label_en, string $type, string $extra_attributes = ''): void
{
    ?>
    <div class="form-field">
      <label class="form-label" for="edit-<?= $name ?>"><?= bilingual($label_ar, $label_en) ?></label>
      <input class="form-input" id="edit-<?= $name ?>" name="<?= $name ?>" type="<?= $type ?>" <?= $extra_attributes ?>>
      <p class="field-error" role="alert"></p>
    </div>
    <?php
}

// ---------- Filters (GET; kept in every link so "Details" can come back to the same view) ----------
$shop_statuses = ['active', 'pending_activation', 'suspended', 'cancelled'];
$plan_codes = array_values(array_unique(array_filter(array_merge(array_keys($all_plans), array_map(fn ($s) => $s['plan'], $shops)))));
$filters = [
    'q' => mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 80),
    'status' => in_array($_GET['status'] ?? '', $shop_statuses, true) ? $_GET['status'] : '',
    'plan' => in_array($_GET['plan'] ?? '', array_merge($plan_codes, ['none']), true) ? $_GET['plan'] : '',
    'sort' => in_array($_GET['sort'] ?? '', ['newest', 'name', 'expiry', 'status'], true) ? $_GET['sort'] : 'newest',
];
$rows = array_values(array_filter($shops, function ($shop) use ($filters) {
    if ($filters['q'] !== '') {
        $haystack = mb_strtolower($shop['name_ar'] . ' ' . $shop['name_en'] . ' ' . $shop['cr_number'] . ' ' . $shop['manager_email'] . ' ' . $shop['email']);
        if (!str_contains($haystack, mb_strtolower($filters['q']))) {
            return false;
        }
    }
    if ($filters['status'] !== '' && $shop['status'] !== $filters['status']) {
        return false;
    }
    if ($filters['plan'] === 'none') {
        return $shop['plan'] === null;
    }
    return $filters['plan'] === '' || $shop['plan'] === $filters['plan'];
}));
$status_order = array_flip($shop_statuses);
usort($rows, function ($a, $b) use ($filters, $status_order) {
    return match ($filters['sort']) {
        'name' => strcmp(mb_strtolower($a['name_en']), mb_strtolower($b['name_en'])),
        'expiry' => strcmp($a['subscription']['covered_until'] ?? $a['end_date'] ?? '9999', $b['subscription']['covered_until'] ?? $b['end_date'] ?? '9999'),
        'status' => ($status_order[$a['status']] ?? 9) <=> ($status_order[$b['status']] ?? 9),
        default => strcmp((string) $b['created_at'], (string) $a['created_at']),
    } ?: $a['id'] <=> $b['id'];
});
$per_page = 15;
$total = count($rows);
$pages = max(1, (int) ceil($total / $per_page));
$page = min($pages, max(1, (int) ($_GET['page'] ?? 1)));
$page_rows = array_slice($rows, ($page - 1) * $per_page, $per_page);
$filtered = $filters['q'] !== '' || $filters['status'] !== '' || $filters['plan'] !== '' || $filters['sort'] !== 'newest';
$query = fn (array $changes = []) => http_build_query(array_filter(array_merge($filters, ['page' => $page], $changes),
    fn ($v, $k) => $v !== '' && !($k === 'sort' && $v === 'newest') && !($k === 'page' && (int) $v === 1), ARRAY_FILTER_USE_BOTH));
$list_link = fn (array $changes = []) => '/admin-shops.php' . (($q = $query($changes)) === '' ? '' : '?' . $q);
$return_to = $list_link();
$count_html = bilingual($total . ' من ' . count($shops) . ' محل', $total . ' of ' . count($shops) . ' shops');

/** The table of shops with its pages (also sent alone, as JSON, for the instant filters). */
$render_results = function () use ($page_rows, $shops, $period_versions, $all_plans, $billing_ready, $pages, $page, $list_link, $return_to) {
    if ($page_rows === []) {
        if ($shops === []) {
            render_empty_state('store', 'لا توجد محلات مسجلة بعد', 'No shops registered yet',
                'اضغط "تسجيل محل" لإضافة أول محل ودعوة مديره.', 'Press "Register shop" to add the first shop and invite its manager.');
        } else {
            render_empty_state('search', 'لا توجد محلات تطابق البحث', 'No shops match the search', 'غيّر البحث أو أعد ضبط الفلاتر.', 'Change the search or reset the filters.');
        }
        return;
    }
    ?>
    <div class="table-wrapper">
      <table class="data-table shops-table">
        <thead><tr>
          <th scope="col"><?= bilingual('المحل', 'Shop') ?></th>
          <th scope="col"><?= bilingual('المدير', 'Manager') ?></th>
          <th scope="col"><?= bilingual('حالة المحل', 'Shop status') ?></th>
          <th scope="col"><?= bilingual('الباقة', 'Plan') ?></th>
          <th scope="col"><?= bilingual('الاشتراك', 'Subscription') ?></th>
          <th scope="col" class="num-col"><?= bilingual('الفروع', 'Branches') ?></th>
          <th scope="col"><span class="visually-hidden"><?= translated('common.actions') ?></span></th>
        </tr></thead>
        <tbody>
          <?php foreach ($page_rows as $shop): ?>
            <?php $sub = $shop['subscription']; $shop_label = tx($shop['name_ar'], $shop['name_en']); $menu_id = 'shop-menu-' . (int) $shop['id']; ?>
            <tr data-shop-row="<?= (int) $shop['id'] ?>">
              <td data-label="<?= escape_html(tx('المحل', 'Shop')) ?>">
                <?= bilingual_field($shop, 'name', 'span', 'shop-name') ?>
                <div class="shop-meta"><?= bilingual('س.ت', 'CR') ?> <?= ltr_text($shop['cr_number']) ?></div>
              </td>
              <td data-label="<?= escape_html(tx('المدير', 'Manager')) ?>">
                <?= $shop['manager_id'] === null ? '<span class="muted-text">—</span>' : bilingual_field($shop, 'manager_name') ?>
              </td>
              <td data-label="<?= escape_html(tx('حالة المحل', 'Shop status')) ?>">
                <?php if ((string) $shop['status_reason'] !== '' && in_array($shop['status'], ['suspended', 'cancelled'], true)): ?>
                  <?php // One badge; the reason is its tooltip (and read by screen readers). It is also on the Details page. ?>
                  <span class="status-with-reason" title="<?= escape_html($shop['status_reason']) ?>"><?= status_badge('shop', $shop['status']) ?><span class="visually-hidden"> · <?= escape_html($shop['status_reason']) ?></span></span>
                <?php else: ?><?= status_badge('shop', $shop['status']) ?><?php endif; ?>
              </td>
              <td data-label="<?= escape_html(tx('الباقة', 'Plan')) ?>"><?= shop_period_plan($shop, $period_versions, $all_plans) ?></td>
              <td data-label="<?= escape_html(tx('الاشتراك', 'Subscription')) ?>" data-subscription-status="<?= escape_html($sub['status']) ?>">
                <?php if ($sub['period'] === null): ?>
                  <?= billing_badge('sub', 'none') ?>
                <?php else: ?>
                  <?= $sub['status'] === 'valid' ? bilingual('ساري', 'Current', 'span', 'badge badge-success') : billing_badge('sub', $sub['status']) ?>
                  <?php // covered_until = last day of the consecutive coverage (existing calculation); null = nothing covers today ?>
                  <div class="shop-meta coverage-line">
                    <?php if ($sub['covered_until'] !== null): ?><?= bilingual('مغطى حتى', 'Covered until') ?> <?= ltr_text($sub['covered_until']) ?>
                    <?php else: ?><?= bilingual('لا تغطية اليوم', 'Not covered today') ?><?php endif; ?>
                  </div>
                <?php endif; ?>
              </td>
              <td data-label="<?= escape_html(tx('الفروع', 'Branches')) ?>" class="num num-col"><?= (int) $shop['branch_count'] ?></td>
              <td class="actions-cell">
                <div class="row-actions">
                  <?php if ($billing_ready): ?>
                    <a class="button button-outline button-small" href="/admin-subscription.php?shop_id=<?= (int) $shop['id'] ?>&amp;return=<?= rawurlencode($return_to) ?>"
                       aria-label="<?= escape_html(tx('تفاصيل ', 'Details of ') . $shop_label) ?>"
                       data-ar-title="<?= escape_html('تفاصيل ' . $shop['name_ar']) ?>" data-en-title="<?= escape_html('Details of ' . $shop['name_en']) ?>"><?= bilingual('التفاصيل', 'Details') ?></a>
                  <?php endif; ?>
                  <?php
                  // The menu offers only what the shop's state allows (same rules as before)
                  $can_edit = $shop['status'] !== 'cancelled';
                  $can_resend = $shop['status'] === 'pending_activation' && $shop['manager_status'] === 'invited';
                  $status_action = ['active' => 'suspend', 'suspended' => 'reactivate', 'pending_activation' => 'cancel_registration'][$shop['status']] ?? null;
                  ?>
                  <?php if ($can_edit || $can_resend || $status_action !== null): ?>
                    <div class="row-menu">
                      <button type="button" class="button button-ghost button-small row-menu-toggle" aria-haspopup="menu" aria-expanded="false" aria-controls="<?= $menu_id ?>"
                              aria-label="<?= escape_html(tx('إجراءات أخرى: ', 'More actions: ') . $shop_label) ?>"
                              data-ar-title="<?= escape_html('إجراءات أخرى: ' . $shop['name_ar']) ?>" data-en-title="<?= escape_html('More actions: ' . $shop['name_en']) ?>"><?= icon('ellipsis-vertical') ?></button>
                      <div class="row-menu-list" role="menu" id="<?= $menu_id ?>" hidden>
                        <?php if ($can_edit): ?>
                          <button type="button" role="menuitem" tabindex="-1" data-action="edit-shop" data-shop="<?= shop_form_values($shop) ?>"><?= icon('pencil') ?><?= translated('common.edit') ?></button>
                        <?php endif; ?>
                        <?php if ($can_resend): ?>
                          <button type="button" role="menuitem" tabindex="-1" data-action="resend-shop-activation" data-account-id="<?= (int) $shop['manager_id'] ?>"><?= icon('mail') ?><?= bilingual('إعادة إرسال التفعيل', 'Resend activation') ?></button>
                        <?php endif; ?>
                        <?php if ($status_action !== null): ?>
                          <?php if ($can_edit || $can_resend): ?><div class="row-menu-separator" role="separator"></div><?php endif; ?>
                          <?php if ($status_action === 'suspend'): ?>
                            <button type="button" role="menuitem" tabindex="-1" class="is-danger" data-action="change-shop-status" data-status-action="suspend" data-shop="<?= shop_form_values($shop) ?>"><?= icon('circle-x') ?><?= bilingual('إيقاف المحل…', 'Suspend shop…') ?></button>
                          <?php elseif ($status_action === 'reactivate'): ?>
                            <button type="button" role="menuitem" tabindex="-1" data-action="change-shop-status" data-status-action="reactivate" data-shop="<?= shop_form_values($shop) ?>"><?= icon('refresh-ccw') ?><?= bilingual('إعادة التفعيل…', 'Reactivate…') ?></button>
                          <?php else: ?>
                            <button type="button" role="menuitem" tabindex="-1" class="is-danger" data-action="change-shop-status" data-status-action="cancel_registration" data-shop="<?= shop_form_values($shop) ?>"><?= icon('circle-x') ?><?= bilingual('إلغاء التسجيل…', 'Cancel registration…') ?></button>
                          <?php endif; ?>
                        <?php endif; ?>
                      </div>
                    </div>
                  <?php else: ?>
                    <span class="row-menu-spacer" aria-hidden="true"></span><?php // keeps "Details" aligned with the other rows ?>
                  <?php endif; ?>
                </div>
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

// Instant filters: only the table, the count and the pages
if (($_GET['partial'] ?? '') === 'shops') {
    ob_start();
    $render_results();
    send_json(['html' => ob_get_clean(), 'count' => $count_html, 'filtered' => $filtered]);
}

render_app_start($account, '/admin-shops.php', 'Shops');
?>
<div class="admin-page admin-shops">
<div class="page-header">
  <h1 class="page-title"><?= bilingual('المحلات', 'Shops') ?></h1>
  <div class="page-actions">
    <button type="button" class="button button-primary" data-action="open-register-shop"><?= icon('plus') ?><?= bilingual('تسجيل محل', 'Register shop') ?></button>
  </div>
</div>

<p class="admin-msg" id="shops-message" role="status" hidden></p>

<section class="panel shops-panel" id="shops" aria-label="<?= escape_html(tx('قائمة المحلات', 'Shop list')) ?>">
  <form class="overview-filters" id="shop-filters" method="get" action="/admin-shops.php" role="search">
    <div class="filter-field filter-search">
      <label for="f-q"><?= bilingual('بحث في المحلات', 'Search shops') ?></label>
      <input class="form-input" id="f-q" name="q" type="search" value="<?= escape_html($filters['q']) ?>" maxlength="80" autocomplete="off"
             placeholder="<?= escape_html(tx('الاسم أو السجل التجاري أو البريد', 'Name, CR or email')) ?>"
             data-ar-placeholder="الاسم أو السجل التجاري أو البريد" data-en-placeholder="Name, CR or email">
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
          <?php [$plan_ar, $plan_en] = shop_plan_texts($code, $all_plans); ?>
          <option value="<?= escape_html($code) ?>" data-ar="<?= escape_html($plan_ar) ?>" data-en="<?= escape_html($plan_en) ?>" <?= $filters['plan'] === $code ? 'selected' : '' ?>><?= escape_html(tx($plan_ar, $plan_en)) ?></option>
        <?php endforeach; ?>
        <option value="none" data-ar="بدون اشتراك" data-en="No subscription" <?= $filters['plan'] === 'none' ? 'selected' : '' ?>><?= tx('بدون اشتراك', 'No subscription') ?></option>
      </select>
    </div>
    <div class="filter-field">
      <label for="f-sort"><?= bilingual('الترتيب', 'Sort') ?></label>
      <select class="form-input" id="f-sort" name="sort">
        <?php foreach (['newest' => ['الأحدث تسجيلًا', 'Newest first'], 'name' => ['الاسم', 'Name'], 'expiry' => ['أقرب انتهاء للتغطية', 'Coverage ending soonest'], 'status' => ['حالة المحل', 'Shop status']] as $value => [$ar, $en]): ?>
          <option value="<?= $value ?>" data-ar="<?= $ar ?>" data-en="<?= $en ?>" <?= $filters['sort'] === $value ? 'selected' : '' ?>><?= tx($ar, $en) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="filter-actions">
      <span class="result-count" id="shops-count" role="status"><?= $count_html ?></span>
      <button type="submit" class="button button-primary filter-submit"><?= icon('search') ?><?= bilingual('تطبيق', 'Apply') ?></button>
      <a class="button button-outline" href="/admin-shops.php" data-action="reset-filters" <?= $filtered ? '' : 'hidden' ?>><?= bilingual('إعادة الضبط', 'Reset') ?></a>
    </div>
  </form>
  <p class="admin-msg shops-error" data-tone="error" id="shops-error" role="alert" hidden><?= icon('circle-x', 'icon admin-msg-icon') ?>
    <span><?= bilingual('تعذّر تحديث الجدول. تحقق من الاتصال ثم حاول مرة أخرى.', 'The table could not be updated. Check the connection and try again.') ?></span></p>
  <div id="shops-results" class="shops-results"><?php $render_results(); ?></div>
</section>
</div>

<!-- Register shop dialog -->
<dialog class="dialog dialog-wide admin-form-dialog" id="register-shop-dialog" aria-labelledby="register-shop-title">
  <form id="register-shop-form" novalidate data-billing="<?= $billing_ready ? '1' : '0' ?>">
    <div class="dialog-header">
      <?= bilingual('تسجيل محل جديد', 'Register a new shop', 'h2', 'dialog-title') ?>
      <button type="button" class="button button-ghost button-icon" data-action="close-dialog" data-ar-title="إغلاق" data-en-title="Close"><?= icon('x') ?></button>
    </div>

    <div class="dialog-body">
      <?= bilingual('بيانات المحل', 'Shop details', 'h3', 'form-section-title') ?>
      <div class="form-grid">
        <?php render_form_field('name_ar', 'اسم المحل (عربي)', 'Shop name (Arabic)', 'text', 'maxlength="120" autofocus'); ?>
        <?php render_form_field('name_en', 'اسم المحل (EN)', 'Shop name (English)', 'text', 'dir="ltr" maxlength="120"'); ?>
        <?php render_form_field('cr_number', 'رقم السجل التجاري', 'Commercial registration no.', 'text', 'dir="ltr" maxlength="30" required'); ?>
        <?php render_form_field('phone', 'هاتف المحل', 'Shop phone', 'tel', 'dir="ltr" maxlength="20" required'); ?>
        <?php render_form_field('address_ar', 'العنوان (عربي)', 'Address (Arabic)', 'text', 'maxlength="250"'); ?>
        <?php render_form_field('address_en', 'العنوان (EN)', 'Address (English)', 'text', 'dir="ltr" maxlength="250"'); ?>
        <?php render_form_field('shop_email', 'بريد المحل (اختياري)', 'Shop email (optional)', 'email', 'dir="ltr" maxlength="254"'); ?>
      </div>

      <?= bilingual('الاشتراك', 'Subscription', 'h3', 'form-section-title') ?>
      <?php if ($billing_ready): ?>
      <p class="muted-text"><?= bilingual('الفترة الأولى تُسعَّر من الباقة وتصدر فاتورتها مع التسجيل، أو تكون فترة مجانية صريحة بسبب. لا توجد فترة بلا سعر.',
          'The first period is priced from the plan and its invoice is issued with the registration, or it is an explicit free period with a reason. There is no period without a price.') ?></p>
      <div class="form-grid form-grid-3" data-billing-period>
        <div class="form-field"><label class="form-label" for="reg-plan"><?= bilingual('الباقة', 'Plan') ?></label>
          <select class="form-input" id="reg-plan" name="plan_version_id" required>
            <?php foreach ($billing_plans as $plan): ?>
              <option value="<?= (int) $plan['version_id'] ?>"><?= escape_html(tx($plan['name_ar'], $plan['name_en'])) ?> (v<?= (int) $plan['version'] ?>) ·
                <?= escape_html(tx('شهري', 'monthly')) ?> <?= $plan['monthly_price_fils'] === null ? escape_html(tx('غير مُعدّ', 'not configured')) : format_fils_as_bhd_display($plan['monthly_price_fils']) ?> ·
                <?= escape_html(tx('سنوي', 'annual')) ?> <?= $plan['annual_price_fils'] === null ? escape_html(tx('غير مُعدّ', 'not configured')) : format_fils_as_bhd_display($plan['annual_price_fils']) ?></option>
            <?php endforeach; ?>
          </select><p class="field-error" data-error-for="plan_version_id"></p></div>
        <div class="form-field"><label class="form-label" for="reg-cycle"><?= bilingual('دورة الفوترة', 'Billing cycle') ?></label>
          <select class="form-input" id="reg-cycle" name="billing_cycle"><option value="annual"><?= tx('سنوي', 'Annual') ?></option><option value="monthly"><?= tx('شهري', 'Monthly') ?></option></select>
          <p class="field-error" data-error-for="billing_cycle"></p></div>
        <div class="form-field"><label class="form-label" for="reg-cycles"><?= bilingual('عدد الدورات', 'Number of cycles') ?></label>
          <input class="form-input" id="reg-cycles" name="cycles" type="number" min="1" max="36" value="1" inputmode="numeric" dir="ltr"><p class="field-error" data-error-for="cycles"></p></div>
        <div class="form-field"><label class="form-label" for="reg-start"><?= bilingual('تاريخ البدء (فارغ = اليوم)', 'Start date (empty = today)') ?></label>
          <input class="form-input" id="reg-start" name="start_date" type="date" dir="ltr"><p class="field-error" data-error-for="start_date"></p></div>
        <div class="form-field"><label class="form-label" for="reg-discount"><?= bilingual('خصم (د.ب)', 'Discount (BHD)') ?></label>
          <input class="form-input" id="reg-discount" name="discount" inputmode="decimal" dir="ltr" placeholder="0.000"><p class="field-error" data-error-for="discount"></p></div>
        <div class="form-field"><label class="form-label" for="reg-discount-reason"><?= bilingual('سبب الخصم (مطلوب مع الخصم)', 'Discount reason (required with a discount)') ?></label>
          <input class="form-input" id="reg-discount-reason" name="discount_reason" maxlength="200"><p class="field-error" data-error-for="discount_reason"></p></div>
      </div>
      <?php render_complimentary_fields('reg'); ?>
      <div id="reg-quote" class="preview-box" hidden aria-live="polite"></div>
      <?php else: ?>
      <div class="form-grid form-grid-3">
        <div class="form-field">
          <label class="form-label" for="field-plan"><?= bilingual('الباقة', 'Plan') ?></label>
          <select class="form-input" id="field-plan" name="plan">
            <?php foreach (SUBSCRIPTION_PLANS as $plan): ?>
              <?php $label = get_translations()['plan.' . $plan]; ?>
              <option value="<?= $plan ?>" data-ar="<?= escape_html($label[0]) ?>" data-en="<?= escape_html($label[1]) ?>"><?= escape_html(tx($label[0], $label[1])) ?></option>
            <?php endforeach; ?>
          </select>
          <p class="field-error" role="alert"></p>
        </div>
        <?php render_form_field('start_date', 'تاريخ البدء', 'Start date', 'date', 'required'); ?>
        <?php render_form_field('end_date', 'تاريخ الانتهاء', 'End date', 'date', 'required'); ?>
      </div>
      <?php endif; ?>

      <?= bilingual('مدير المحل', 'Shop manager', 'h3', 'form-section-title') ?>
      <div class="form-grid">
        <?php render_form_field('manager_name_ar', 'اسم المدير (عربي)', 'Manager name (Arabic)', 'text', 'maxlength="120"'); ?>
        <?php render_form_field('manager_name_en', 'اسم المدير (EN)', 'Manager name (English)', 'text', 'dir="ltr" maxlength="120"'); ?>
        <?php render_form_field('manager_email', 'بريد المدير', 'Manager email', 'email', 'dir="ltr" maxlength="254" required'); ?>
        <?php render_form_field('manager_phone', 'هاتف المدير (اختياري)', 'Manager phone (optional)', 'tel', 'dir="ltr" maxlength="20"'); ?>
      </div>

      <div class="note">
        <?= icon('info') ?>
        <?= bilingual('سيستلم المدير بريدًا برابط تفعيل لمرة واحدة (صالح 72 ساعة) لإنشاء كلمة المرور. يصبح المحل نشطًا بعد التفعيل.',
            'The manager receives an email with a one-time activation link (valid 72 hours) to create a password. The shop becomes active after activation.', 'div') ?>
      </div>
    </div>

    <?php // Errors of the registration (duplicate CR / email, billing settings, server) shown INSIDE the form; filled by admin-shops.js ?>
    <p class="admin-msg register-shop-error" data-tone="error" id="register-shop-error" role="alert" tabindex="-1" hidden></p>

    <div class="dialog-footer">
      <button type="button" class="button button-outline" data-action="close-dialog"><?= translated('common.cancel') ?></button>
      <button type="submit" class="button button-primary" id="register-shop-submit"><?= $billing_ready
          ? bilingual('معاينة الاشتراك', 'Preview the subscription') : bilingual('تسجيل المحل وإرسال الدعوة', 'Register and send invite') ?></button>
    </div>
  </form>
</dialog>

<!-- Edit shop dialog (filled with the shop's current values by admin-shops.js) -->
<dialog class="dialog dialog-wide admin-form-dialog" id="edit-shop-dialog" aria-labelledby="edit-shop-title">
  <form id="edit-shop-form" novalidate>
    <input type="hidden" name="shop_id">
    <div class="dialog-header">
      <?= bilingual('تعديل بيانات المحل', 'Edit shop details', 'h2', 'dialog-title') ?>
      <button type="button" class="button button-ghost button-icon" data-action="close-dialog" data-ar-title="إغلاق" data-en-title="Close"><?= icon('x') ?></button>
    </div>
    <div class="dialog-body">
      <div class="form-grid">
        <?php render_edit_shop_field('name_ar', 'اسم المحل (عربي)', 'Shop name (Arabic)', 'text', 'maxlength="120"'); ?>
        <?php render_edit_shop_field('name_en', 'اسم المحل (EN)', 'Shop name (English)', 'text', 'dir="ltr" maxlength="120"'); ?>
        <?php render_edit_shop_field('cr_number', 'رقم السجل التجاري', 'Commercial registration no.', 'text', 'dir="ltr" maxlength="30" required'); ?>
        <?php render_edit_shop_field('phone', 'هاتف المحل', 'Shop phone', 'tel', 'dir="ltr" maxlength="20" required'); ?>
        <?php render_edit_shop_field('address_ar', 'العنوان (عربي)', 'Address (Arabic)', 'text', 'maxlength="250"'); ?>
        <?php render_edit_shop_field('address_en', 'العنوان (EN)', 'Address (English)', 'text', 'dir="ltr" maxlength="250"'); ?>
        <?php render_edit_shop_field('shop_email', 'بريد المحل (اختياري)', 'Shop email (optional)', 'email', 'dir="ltr" maxlength="254"'); ?>
      </div>
      <div class="note">
        <?= icon('info') ?>
        <?= bilingual('كل تعديل يُسجَّل في سجل النشاط مع القيم القديمة والجديدة.', 'Every change is recorded in the activity log with the old and new values.', 'div') ?>
      </div>
    </div>
    <div class="dialog-footer">
      <button type="button" class="button button-outline" data-action="close-dialog"><?= translated('common.cancel') ?></button>
      <button type="submit" class="button button-primary"><?= translated('common.save') ?></button>
    </div>
  </form>
</dialog>

<!-- Confirmation for Suspend / Reactivate / Cancel Registration (texts are set by admin-shops.js) -->
<dialog class="dialog admin-form-dialog admin-confirm-dialog" id="shop-status-dialog" aria-labelledby="shop-status-title">
  <form id="shop-status-form" novalidate>
    <input type="hidden" name="shop_id">
    <input type="hidden" name="action">
    <div class="dialog-header">
      <h2 class="dialog-title" id="shop-status-title"></h2>
      <button type="button" class="button button-ghost button-icon" data-action="close-dialog" data-ar-title="إغلاق" data-en-title="Close"><?= icon('x') ?></button>
    </div>
    <div class="dialog-body">
      <p class="strong-text"><span id="shop-status-shop-name"></span> · <bdi class="isolate-ltr" id="shop-status-shop-cr"></bdi></p>
      <div class="note">
        <?= icon('info') ?>
        <div id="shop-status-message"></div>
      </div>
      <div class="form-field" id="shop-status-reason-field">
        <label class="form-label" for="shop-status-reason" id="shop-status-reason-label"></label>
        <textarea class="form-input form-textarea" id="shop-status-reason" name="reason" rows="3" maxlength="250"></textarea>
        <p class="field-error" role="alert"></p>
      </div>
    </div>
    <div class="dialog-footer">
      <button type="button" class="button button-outline" data-action="close-dialog"><?= bilingual('تراجع', 'Go back') ?></button>
      <button type="submit" class="button" id="shop-status-confirm"></button>
    </div>
  </form>
</dialog>

<?php require __DIR__ . '/../src/views/activation_link_dialog.php'; ?>

<?php
render_app_end(['/assets/js/admin-row-menu.js', '/assets/js/admin-shops.js']);
