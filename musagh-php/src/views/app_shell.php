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

function is_sidebar_collapsed(): bool
{
    return ($_COOKIE['musagh_sidebar'] ?? '') === 'collapsed';
}

function render_app_start(array $account, string $current_path, string $browser_title): void
{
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
    $collapsed_class = is_sidebar_collapsed() ? ' sidebar-collapsed' : '';
    // Requests waiting for the manager, shown as a number next to "Returns & Approvals"
    $pending_approvals = account_can($account, 'approve') && $account['shop_id'] !== null
        ? array_sum(count_pending_approvals((int) $account['shop_id'])) : 0;
    ?>
<!doctype html>
<?= html_open_tag() ?>
<head>
  <?php render_page_head($browser_title . ' · Musagh | مُصاغ'); ?>
</head>
<body class="app-body<?= $collapsed_class ?>">
  <a class="skip-link" href="#main-content" data-ar="تخطي إلى المحتوى" data-en="Skip to content"><?= tx('تخطي إلى المحتوى', 'Skip to content') ?></a>

  <div class="app-layout">
    <aside class="sidebar no-print" id="sidebar">
      <div class="sidebar-logo">
        <a href="<?= escape_html(get_home_path($account)) ?>" aria-label="Musagh">
          <img class="logo logo-full" src="/assets/img/brand/musagh-logo_ivory.png" alt="مُصاغ MUSAGH" draggable="false">
          <img class="logo-symbol" src="/assets/img/brand/musagh-symbol_ivory.png" alt="مُصاغ" draggable="false">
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
                <?php if ($path === '/approvals.php' && $pending_approvals > 0): ?>
                  <span class="sidebar-badge num" id="sidebar-pending-approvals"><?= $pending_approvals ?><span class="visually-hidden"
                        data-ar=" طلبات بانتظار قرارك" data-en=" requests waiting for you"><?= tx(' طلبات بانتظار قرارك', ' requests waiting for you') ?></span></span>
                <?php endif; ?>
              </a>
            </li>
          <?php endforeach; ?>
        </ul>
      </nav>

      <div class="sidebar-footer">
        <button type="button" class="sidebar-collapse-button" data-action="toggle-sidebar">
          <?= icon('chevrons-right', 'sidebar-icon collapse-icon') ?>
          <?= bilingual('طي القائمة', 'Collapse', 'span', 'sidebar-label') ?>
        </button>
      </div>
    </aside>
    <div class="sidebar-backdrop" data-action="close-menu"></div>

    <div class="app-main">
      <header class="topbar no-print">
        <button type="button" class="button button-ghost button-icon menu-button" data-action="open-menu"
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
          <label class="branch-select">
            <?= icon('building-2') ?>
            <span class="visually-hidden" data-ar="الفرع النشط" data-en="Active branch"><?= tx('الفرع النشط', 'Active branch') ?></span>
            <select data-action="choose-branch">
              <?php foreach ($branches as $branch): ?>
                <option value="<?= (int) $branch['id'] ?>" <?= (int) $branch['id'] === (int) $active_branch['id'] ? 'selected' : '' ?>
                        data-ar="<?= escape_html($branch['name_ar']) ?>" data-en="<?= escape_html($branch['name_en']) ?>">
                  <?= escape_html(tx($branch['name_ar'], $branch['name_en'])) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </label>
        <?php elseif ($account['role'] === 'branch' && $active_branch !== null): ?>
          <div class="branch-chip"><?= icon('building-2') ?><?= bilingual_field($active_branch, 'name') ?></div>
        <?php endif; ?>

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
            <button type="button" class="account-menu-item" data-action="sign-out">
              <?= icon('log-out') ?><?= translated('common.signOut') ?>
            </button>
          </div>
        </details>
      </header>

      <main class="page-content" id="main-content">
    <?php
}

/** Closes the layout and loads the shared scripts plus any page scripts. */
function render_app_end(array $page_scripts = []): void
{
    ?>
      </main>
    </div>
  </div>

  <div class="toast-area" id="toast-area" role="status" aria-live="polite"></div>

  <?php render_common_scripts(); ?>
  <script src="/assets/js/app-shell.js"></script>
  <?php foreach ($page_scripts as $script): ?>
  <script src="<?= escape_html($script) ?>"></script>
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
