<?php
require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/page_head.php';
require_once __DIR__ . '/../src/views/password_field.php';

start_secure_session();

// Already signed in: go straight to the account's home page.
try {
    $signed_in_account = load_config() === null ? null : get_signed_in_account();
} catch (Throwable $error) {
    error_log('Login page could not check the session: ' . $error->getMessage());
    $signed_in_account = null;   // Still show the login form; the API reports the real error
}
if ($signed_in_account !== null) {
    header('Location: ' . get_home_path($signed_in_account));
    exit;
}
?>
<!doctype html>
<?= html_open_tag() ?>
<head>
  <?php render_page_head('Sign in · Musagh | مُصاغ'); ?>
  <meta name="description" content="Gold shop operations for Bahrain: pricing, sales, invoices, inventory and transfers.">
</head>
<body>
  <div class="login-page">

    <!-- Burgundy brand panel (large screens only) -->
    <aside class="login-brand-side">
      <img class="logo" src="/assets/img/brand/musagh-logo_ivory.png" alt="مُصاغ MUSAGH" draggable="false">
      <div>
        <p class="login-slogan"
           data-ar="كل قطعة ذهب، بسعرها الصحيح، في مكانها الصحيح."
           data-en="Every gold piece, priced right, in the right place."></p>
        <ul class="login-benefits">
          <li data-ar="مسح الباركود وتسعير فوري حسب العيار والوزن" data-en="Scan and price instantly by karat and weight"></li>
          <li data-ar="فواتير محفوظة، مخزون وتحويلات بين الفروع" data-en="Preserved invoices, stock and branch transfers"></li>
          <li data-ar="موافقات المدير على الخصومات والمرتجعات" data-en="Manager approvals for discounts and returns"></li>
        </ul>
      </div>
      <p class="login-copyright">© 2026 Musagh · <span data-ar="مملكة البحرين" data-en="Kingdom of Bahrain"></span></p>
    </aside>

    <main class="login-main">
      <div class="login-top-bar">
        <div class="login-mobile-logo">
          <img class="logo" src="/assets/img/brand/musagh-logo_ivory.png" alt="مُصاغ MUSAGH" draggable="false">
        </div>
        <span></span>
        <button type="button" class="button button-ghost button-small" data-action="toggle-language">
          <!-- Lucide "languages" icon -->
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 8 6 6"/><path d="m4 14 6-6 2-3"/><path d="M2 5h12"/><path d="M7 2h1"/><path d="m22 22-5-10-5 10"/><path d="M14 18h6"/></svg>
          <span data-ar="English" data-en="العربية"></span>
        </button>
      </div>

      <div class="login-content">
        <h1 class="login-title" data-ar="تسجيل الدخول" data-en="Sign in"></h1>
        <p class="login-subtitle"
           data-ar="لمديري المحلات وحسابات الفروع ومسؤولي المنصة."
           data-en="For shop managers, branch accounts and platform administrators."></p>

        <form id="login-form" class="login-form" novalidate>
          <div class="form-field">
            <label class="form-label" for="email" data-i18n="common.email"></label>
            <!-- autocomplete="username": password managers pair the saved password with this email -->
            <input class="form-input" id="email" name="email" type="email" dir="ltr" autocomplete="username" autocapitalize="none" spellcheck="false" required>
            <p class="field-error" id="email-error"></p>
          </div>

          <div class="form-field">
            <div class="label-row">
              <label class="form-label" for="password" data-ar="كلمة المرور" data-en="Password"></label>
              <a class="small-link" href="/forgot-password.php" data-ar="نسيت كلمة المرور؟" data-en="Forgot password?"></a>
            </div>
            <?php render_password_input('password', 'name="password" autocomplete="current-password" required'); ?>
            <p class="field-error" id="password-error"></p>
          </div>

          <div class="note" id="form-message" role="status" hidden>
            <!-- Lucide "info" icon -->
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>
            <div id="form-message-text"></div>
          </div>

          <button type="submit" id="login-button" class="button button-primary button-touch button-full-width" data-ar="تسجيل الدخول" data-en="Sign in"></button>

          <p class="login-footer-text">
            <span data-ar="لديك دعوة تفعيل؟" data-en="Have an activation invite?"></span>
            <a href="/activate.php" data-ar="تفعيل الحساب" data-en="Activate account"></a>
          </p>
        </form>
      </div>
    </main>
  </div>

  <?php render_common_scripts(); ?>
  <script src="/assets/js/password-toggle.js"></script>
  <script src="/assets/js/login.js"></script>
</body>
</html>
