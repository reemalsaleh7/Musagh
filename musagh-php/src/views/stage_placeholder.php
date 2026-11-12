<?php
/*
 * TEMPORARY page used in Stage 2 to test sign-in and permissions.
 * Stage 3 replaces it with the real app shell (sidebar, navigation, pages).
 *
 * Before including this file, set:
 *   $account     the signed-in account (from require_capability_page)
 *   $page_title  ['ar' => ..., 'en' => ...]
 */

require_once __DIR__ . '/page_head.php';

$public_account = get_public_account_details($account);
?>
<!doctype html>
<html lang="ar" dir="rtl">
<head>
  <?php render_page_head($page_title['en'] . ' · Musagh | مُصاغ'); ?>
</head>
<body>
  <div class="auth-frame">
    <div class="auth-frame-inner auth-frame-wide">
      <div class="auth-frame-logo">
        <img class="logo" src="/assets/img/brand/musagh-logo_ivory.png" alt="مُصاغ MUSAGH" draggable="false">
      </div>
      <div class="panel auth-frame-panel">
        <h1 class="auth-frame-title" data-ar="<?= escape_html($page_title['ar']) ?>" data-en="<?= escape_html($page_title['en']) ?>"></h1>
        <p>
          <strong data-ar="<?= escape_html($account['display_name_ar']) ?>" data-en="<?= escape_html($account['display_name_en']) ?>"></strong>
          · <span data-i18n="role.<?= escape_html($account['role']) ?>"></span>
          · <span class="ltr muted-text"><?= escape_html($account['email']) ?></span>
        </p>

        <p class="eyebrow" data-ar="الصلاحيات التي يتحقق منها الخادم:" data-en="Capabilities checked by the server:"></p>
        <ul class="capability-list" id="capability-list">
          <?php foreach ($public_account['capabilities'] as $capability): ?>
            <li class="ltr"><?= escape_html($capability) ?></li>
          <?php endforeach; ?>
        </ul>

        <div class="note">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>
          <div data-ar="صفحة مؤقتة للمرحلة الثانية. الواجهة الكاملة تأتي في المرحلة الثالثة." data-en="Temporary Stage 2 page. The full interface comes in Stage 3."></div>
        </div>

        <div class="placeholder-actions">
          <button type="button" class="button button-ghost button-small" data-action="toggle-language">
            <span data-ar="English" data-en="العربية"></span>
          </button>
          <button type="button" class="button button-primary" data-action="sign-out" data-i18n="common.signOut"></button>
        </div>
      </div>
    </div>
  </div>
  <?php render_common_scripts(); ?>
</body>
</html>
