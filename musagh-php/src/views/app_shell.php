<?php
/*
 * The signed-in layout: burgundy sidebar, top bar and page content
 * (same structure as the original AppShell component).
 *
 * Usage in a page:
 *     render_app_start($account, '/branches.php', 'Branches & Access');
 *     ... page HTML ...
 *     render_app_end(['/assets/js/branches.js']);
 */

require_once __DIR__ . '/page_head.php';
require_once __DIR__ . '/components.php';
require_once __DIR__ . '/../navigation.php';
require_once __DIR__ . '/../approvals.php';
require_once __DIR__ . '/../branding.php';
require_once __DIR__ . '/../theme.php';

function is_sidebar_collapsed(): bool
{
    return ($_COOKIE['musagh_sidebar'] ?? '') === 'collapsed';
}

/**
 * Remembers (from render_app_start) whether the signed-in account can sell. Then every page of the account gets
 * the barcode scanner (scanner.js, in <head>) and keeps this tab's customer display connected (customer-display-cashier.js).
 */
function app_shell_account_can_sell(?bool $value = null): bool
{
    static $can_sell = false;
    if ($value !== null) {
        $can_sell = $value;
    }
    return $can_sell;
}

function render_app_start(array $account, string $current_path, string $browser_title): void
{
    app_shell_account_can_sell(account_can($account, 'sell'));
    $navigation = get_navigation_items($account);
    $current_item = null;
    foreach ($navigation as $item) {
        if ($item[0] === $current_path) {
            $current_item = $item;
        }
    }

    $shop = get_account_shop($account);
    $branches = list_account_branches($account);
    $active_branch = get_active_branch($account, $branches);
    // Manager: the branch scope from the top bar (src/branch_scope.php); null = all branches
    require_once __DIR__ . '/../branch_scope.php';
    $branch_scope = manager_branch_scope($account);
    $scoped_page = is_branch_scoped_page($current_path);
    $collapsed_class = is_sidebar_collapsed() ? ' sidebar-collapsed' : '';
    // Notifications (src/notifications.php): unread in the bell, and support conversations with unread replies
    require_once __DIR__ . '/../notifications.php';
    $notice_counts = notification_counts($account);
    ?>
<!doctype html>
<?= html_open_tag() ?>
<head>
  <?php render_page_head($browser_title . ' · Musagh | مُصاغ'); ?>
  <?php // Shared Musagh look for every role (tokens, Tajawal, sidebar, buttons, inputs, tables, dialogs, messages) ?>
  <link rel="stylesheet" href="<?= escape_html(versioned_asset('/assets/css/ui.css')) ?>">
  <?php if ($account['role'] === 'admin'): ?>
  <?php // Platform administrator pages only (admin.css, every rule scoped to body.role-admin) ?>
  <link rel="stylesheet" href="<?= escape_html(versioned_asset('/assets/css/admin.css')) ?>">
  <?php endif; ?>
  <?php if (app_shell_account_can_sell()): ?>
  <?php // Inline (not a separate file): it listens from the first moment of the page, so a scan made while the
        // page changes is not lost waiting for one more request ?>
  <script><?php readfile(__DIR__ . '/../../public/assets/js/scanner.js'); ?></script>
  <?php endif; ?>
</head>
<?php
// Shop colour theme (managers and branches of a shop with a saved theme); admins and the rest keep Musagh's colours
$theme_style = account_theme_style($account);
$dark_on_frame = str_contains($theme_style, '--on-frame: #111827');   // a light frame: the burgundy Musagh files read better
$musagh_tone = $dark_on_frame ? 'burgundy' : 'ivory';
?>
<body style="<?= escape_html($theme_style) ?>" class="app-body role-<?= escape_html($account['role']) ?> page-<?= escape_html(trim(preg_replace('/[^a-z0-9]+/', '-', basename($current_path, '.php')), '-')) ?><?= $collapsed_class ?>">
  <a class="skip-link" href="#main-content" data-ar="تخطي إلى المحتوى" data-en="Skip to content"><?= tx('تخطي إلى المحتوى', 'Skip to content') ?></a>

  <div class="app-layout">
    <aside class="sidebar no-print" id="sidebar">
      <?php
      // Shop or branch logo (branch -> shop -> Musagh; admins always see Musagh). Shown directly on the frame, as large
      // as its proportions allow (about 176 x 110 px). A soft backing is added only when a transparent logo would not be
      // visible on the frame colour (app-shell.js); the logo itself is never recoloured.
      $sidebar_logo = resolve_account_logo($account);
      ?>
      <div class="sidebar-logo<?= $sidebar_logo ? ' has-shop-logo' : '' ?>">
        <a href="<?= escape_html(get_home_path($account)) ?>" aria-label="<?= escape_html($sidebar_logo && $shop ? tx($shop['name_ar'], $shop['name_en']) : 'Musagh') ?>">
          <?php if ($sidebar_logo): ?>
            <span class="shop-logo-box" data-logo-visibility style="--logo-ratio: <?= logo_ratio_css($sidebar_logo) ?>"><img src="<?= escape_html($sidebar_logo['url']) ?>" alt="<?= escape_html($shop ? tx($shop['name_ar'], $shop['name_en']) : '') ?>" draggable="false"></span>
          <?php else: ?>
            <img class="logo logo-full" src="/assets/img/brand/musagh-logo_<?= $musagh_tone ?>.png" alt="مُصاغ MUSAGH" draggable="false">
            <img class="logo-symbol" src="/assets/img/brand/musagh-symbol_<?= $musagh_tone ?>.png" alt="مُصاغ" draggable="false">
          <?php endif; ?>
        </a>
      </div>

      <nav class="sidebar-nav" data-ar-title="التنقل الرئيسي" data-en-title="Main navigation" aria-label="<?= tx('التنقل الرئيسي', 'Main navigation') ?>">
        <ul>
          <?php foreach ($navigation as [$path, $label_key, $icon_name]): ?>
            <?php $is_current = $current_item !== null && $current_item[0] === $path; ?>
            <li>
              <a href="<?= escape_html($path) ?>" class="sidebar-link<?= $is_current ? ' is-current' : '' ?>"
                 <?= $is_current ? 'aria-current="page"' : '' ?> title="<?= escape_html(t($label_key)) ?>">
                <?= icon($icon_name, 'sidebar-icon') ?>
                <?= translated($label_key, 'span', 'sidebar-label') ?>
                <?php if ($path === '/support.php' || $path === '/admin-support.php'): ?>
                  <span class="sidebar-badge num" id="sidebar-support-unread"<?= $notice_counts['support'] > 0 ? '' : ' hidden' ?>><span data-count><?= $notice_counts['support'] ?></span><span class="visually-hidden"
                        data-ar=" محادثات فيها ردود غير مقروءة" data-en=" conversations with unread replies"><?= tx(' محادثات فيها ردود غير مقروءة', ' conversations with unread replies') ?></span></span>
                <?php endif; ?>
                <?php if ($path === '/register-review.php'): ?>
                  <?php // Register closings awaiting review and registers open past their day (falls when handled) ?>
                  <span class="sidebar-badge num" id="sidebar-pending-registers"<?= ($notice_counts['registers'] ?? 0) > 0 ? '' : ' hidden' ?>><?= (int) ($notice_counts['registers'] ?? 0) ?><span class="visually-hidden"
                        data-ar=" صناديق تحتاج مراجعة" data-en=" registers needing review"><?= tx(' صناديق تحتاج مراجعة', ' registers needing review') ?></span></span>
                <?php endif; ?>
                <?php if (($path === '/approvals.php' && $account['role'] === 'manager') || ($path === '/returns.php' && $account['role'] === 'branch')): ?>
                  <?php // Requests that still need action (not read state): falls only when the request is handled ?>
                  <span class="sidebar-badge num" id="sidebar-pending-approvals"<?= $notice_counts['pending'] > 0 ? '' : ' hidden' ?>><?= $notice_counts['pending'] ?><span class="visually-hidden"
                        data-ar=" طلبات تحتاج إجراء" data-en=" requests needing action"><?= tx(' طلبات تحتاج إجراء', ' requests needing action') ?></span></span>
                <?php endif; ?>
              </a>
            </li>
          <?php endforeach; ?>
        </ul>
      </nav>

      <div class="sidebar-footer">
        <?php if ($account['role'] !== 'admin'): ?>
          <p class="sidebar-by-musagh"><img src="/assets/img/brand/musagh-symbol_<?= $musagh_tone ?>.png" alt="" draggable="false"><?= bilingual('بواسطة مُصاغ', 'by Musagh', 'span', 'sidebar-label') ?></p>
        <?php endif; ?>
        <button type="button" class="sidebar-collapse-button" data-action="toggle-sidebar">
          <?= icon('chevrons-right', 'sidebar-icon collapse-icon') ?>
          <?= bilingual('طي القائمة', 'Collapse', 'span', 'sidebar-label') ?>
        </button>
      </div>
    </aside>
    <div class="sidebar-backdrop" data-action="close-menu"></div>

    <div class="app-main">
      <header class="topbar no-print">
        <button type="button" class="button button-ghost button-icon menu-button" data-action="open-menu" aria-controls="sidebar" aria-expanded="false"
                data-ar-title="فتح القائمة" data-en-title="Open menu" aria-label="<?= tx('فتح القائمة', 'Open menu') ?>">
          <?= icon('menu') ?>
        </button>

        <div class="topbar-title">
          <div class="topbar-page"><?= $current_item ? translated($current_item[1]) : translated('app.name') ?></div>
          <div class="topbar-subtitle">
            <?= $shop === null ? translated('role.admin') : bilingual_field($shop, 'name') ?>
          </div>
        </div>

        <?php if ($account['role'] === 'manager' && count($branches) > 0): ?>
          <label class="branch-select" data-branch-scope>
            <?= icon('building-2') ?>
            <span class="visually-hidden" data-ar="نطاق الفرع" data-en="Branch scope"><?= tx('نطاق الفرع', 'Branch scope') ?></span>
            <select data-action="choose-branch" aria-describedby="branch-scope-status">
              <option value="all" <?= $branch_scope === null ? 'selected' : '' ?> data-ar="جميع الفروع" data-en="All branches"><?= tx('جميع الفروع', 'All branches') ?></option>
              <?php foreach ($branches as $branch): ?>
                <option value="<?= (int) $branch['id'] ?>" <?= (int) $branch['id'] === $branch_scope ? 'selected' : '' ?>
                        data-ar="<?= escape_html($branch['name_ar']) ?>" data-en="<?= escape_html($branch['name_en']) ?>">
                  <?= escape_html(tx($branch['name_ar'], $branch['name_en'])) ?>
                </option>
              <?php endforeach; ?>
            </select>
            <span class="branch-scope-status" id="branch-scope-status" role="status" aria-live="polite"></span>
          </label>
        <?php elseif ($account['role'] === 'branch' && $active_branch !== null): ?>
          <div class="branch-chip"><?= icon('building-2') ?><?= bilingual_field($active_branch, 'name') ?></div>
        <?php endif; ?>

        <?php // The bell: unread notifications. Opening it lists them; an item is read when it is opened (assets/js/notifications.js) ?>
        <div class="notice-bell" data-notice-bell>
          <button type="button" class="button button-ghost button-icon notice-bell-button" aria-haspopup="true" aria-expanded="false" aria-controls="notice-panel"
                  data-ar-title="الإشعارات" data-en-title="Notifications" title="<?= escape_html(tx('الإشعارات', 'Notifications')) ?>">
            <?= icon('bell') ?>
            <span class="notice-bell-count num" data-notice-count<?= $notice_counts['unread'] > 0 ? '' : ' hidden' ?>><?= $notice_counts['unread'] > 99 ? '99+' : $notice_counts['unread'] ?></span>
            <span class="visually-hidden" data-notice-label><?= escape_html(tx('الإشعارات', 'Notifications') . ($notice_counts['unread'] > 0 ? ' (' . $notice_counts['unread'] . ')' : '')) ?></span>
          </button>
          <div class="notice-panel panel" id="notice-panel" role="region" aria-label="<?= escape_html(tx('الإشعارات', 'Notifications')) ?>" hidden>
            <div class="notice-panel-head">
              <strong><?= bilingual('الإشعارات', 'Notifications') ?></strong>
              <button type="button" class="button button-ghost button-small" data-notice-read-all><?= bilingual('تعليم الكل كمقروء', 'Mark all as read') ?></button>
            </div>
            <ul class="notice-list" data-notice-list></ul>
          </div>
        </div>

        <button type="button" class="button button-ghost button-small language-button" data-action="toggle-language">
          <?= icon('languages') ?>
          <span data-ar="EN" data-en="عربي"><?= tx('EN', 'عربي') ?></span>
        </button>

        <details class="account-menu">
          <summary class="button button-ghost button-small" data-ar-title="قائمة الحساب" data-en-title="Account menu">
            <span class="avatar"><?= icon('user-round') ?></span>
            <?php
            // The name is cut with "…" when long (.account-name); the tooltip shows it in full.
            $name_ar = (string) $account['display_name_ar'] !== '' ? (string) $account['display_name_ar'] : (string) $account['display_name_en'];
            $name_en = (string) $account['display_name_en'] !== '' ? (string) $account['display_name_en'] : (string) $account['display_name_ar'];
            ?>
            <span class="account-name" data-ar="<?= escape_html($name_ar) ?>" data-en="<?= escape_html($name_en) ?>"
                  data-ar-title="<?= escape_html($name_ar) ?>" data-en-title="<?= escape_html($name_en) ?>"
                  title="<?= escape_html(tx($name_ar, $name_en)) ?>"><?= escape_html(tx($name_ar, $name_en)) ?></span>
          </summary>
          <div class="account-menu-panel panel">
            <div class="account-menu-header">
              <?= bilingual_field($account, 'display_name', 'strong') ?>
              <span class="ltr muted-text small-text"><?= escape_html($account['email']) ?></span>
              <?= translated('role.' . $account['role'], 'span', 'gold-text small-text') ?>
            </div>
            <?php if (in_array($account['role'], ['admin', 'manager'], true)): ?>
              <a class="account-menu-item" href="/account.php"><?= icon('circle-user') ?><?= translated('nav.account') ?></a>
            <?php endif; ?>
            <button type="button" class="account-menu-item" data-action="sign-out">
              <?= icon('log-out') ?><?= translated('common.signOut') ?>
            </button>
          </div>
        </details>
      </header>

      <main class="page-content" id="main-content">
        <?php if ($account['role'] === 'manager' && count($branches) > 1 && !$scoped_page && !in_array($current_path, ['/subscription.php'], true)): ?>
          <p class="scope-note" id="page-scope-note"><?= icon('info') ?><?= bilingual('هذه الصفحة على مستوى المحل كله، ولا تتغير باختيار الفرع في الأعلى.',
              'This page covers the whole shop; the branch chosen at the top does not change it.') ?></p>
        <?php endif; ?>
    <?php
    render_subscription_bar($account, $current_path);
}

/**
 * Shop accounts: a warning on every page when the subscription is in its grace period, restricted, or has unread
 * reminders (managers). Text and colour together; links to the subscription page for managers.
 */
function render_subscription_bar(array $account, string $current_path): void
{
    if ($account['role'] === 'admin' || empty($account['shop_id']) || $current_path === '/subscription.php') {
        return;
    }
    require_once __DIR__ . '/../subscriptions.php';
    if (!billing_schema_ready()) {
        return;
    }
    require_once __DIR__ . '/billing_views.php';
    require_once __DIR__ . '/../subscription_access.php';
    $access = current_shop_access($account);
    $unread = 0;
    if ($account['role'] === 'manager') {
        $database = get_database_connection();
        // At most once per sign-in session and day: create the reminders that are due (in-app only, no messages sent)
        $marker = 'subscription_notices_' . get_today();
        if (empty($_SESSION[$marker])) {
            refresh_subscription_notices($database, (int) $account['shop_id'], get_today());
            $_SESSION[$marker] = true;
        }
        $unread = count(list_subscription_notices($database, (int) $account['shop_id'], true));
    }
    if (($access === null || $access['state'] === 'full') && $unread === 0) {
        return;
    }
    $tone = $access !== null && $access['state'] === 'restricted' ? 'error' : 'warning';
    echo '<p class="billing-flag subscription-bar" data-tone="' . $tone . '" role="status">';
    if ($access !== null && $access['state'] !== 'full') {
        echo billing_text('reason', $access['reason']) . '. ';
        echo $access['until'] ? bilingual('فترة سماح حتى ', 'Grace period until ') . format_date($access['until']) . '. ' : '';
    }
    if ($unread > 0) {
        echo bilingual('لديك ' . $unread . ' تنبيه اشتراك.', 'You have ' . $unread . ' subscription reminder(s).') . ' ';
    }
    if ($account['role'] === 'manager') {
        echo '<a href="/subscription.php">' . bilingual('عرض الاشتراك', 'View subscription') . '</a>';
    }
    echo '</p>';
}

/** Closes the layout and loads the shared scripts plus any page scripts. */
function render_app_end(array $page_scripts = []): void
{
    if (app_shell_account_can_sell()) {
        // The customer display stays connected (heartbeat) on every page of a seller, not only on the sales page
        $page_scripts = array_values(array_unique(array_merge(['/assets/js/customer-display-cashier.js'], $page_scripts)));
    }
    ?>
      </main>
    </div>
  </div>

  <div class="toast-area" id="toast-area" role="status" aria-live="polite"></div>

  <?php render_common_scripts(); ?>
  <script src="<?= escape_html(versioned_asset('/assets/js/app-shell.js')) ?>"></script>
  <script src="<?= escape_html(versioned_asset('/assets/js/notifications.js')) ?>"></script>
  <?php foreach ($page_scripts as $script): ?>
  <script src="<?= escape_html(versioned_asset($script)) ?>"></script>
  <?php endforeach; ?>
</body>
</html>
    <?php
}

/** A page that exists in the menu but whose features come in a later migration stage. */
function render_coming_soon_page(array $account, string $current_path, string $title_key): void
{
    render_app_start($account, $current_path, t($title_key));
    $entry = get_translations()[$title_key];
    render_page_header($entry[0], $entry[1]);
    ?>
    <div class="panel">
      <?php render_empty_state('clock',
          'هذا القسم قيد الترحيل', 'This section is being migrated',
          'سيتوفر في مرحلة لاحقة من الترحيل إلى PHP وPostgreSQL.', 'It will be available in a later stage of the PHP and PostgreSQL migration.'); ?>
    </div>
    <?php
    render_app_end();
}
