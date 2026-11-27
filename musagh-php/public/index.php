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
  <?php // Sign-in page only: every rule in login.css is scoped to body.signin-body ?>
  <link rel="stylesheet" href="<?= escape_html(versioned_asset('/assets/css/login.css')) ?>">
</head>
<body class="signin-body">
  <div class="signin">
    <div class="signin-shell">

      <!-- Brand panel: logo, one line about the platform and what it covers -->
      <section class="signin-brand">
        <!-- Geometric ornament drawn from the Musagh symbol (nested diamonds), decorative only -->
        <svg class="signin-ornament" viewBox="0 0 200 200" aria-hidden="true" focusable="false">
          <g fill="none" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round">
            <rect x="30" y="30" width="140" height="140" transform="rotate(45 100 100)"/>
            <rect x="50" y="50" width="100" height="100" transform="rotate(45 100 100)"/>
            <rect x="70" y="70" width="60" height="60" transform="rotate(45 100 100)"/>
          </g>
          <circle cx="100" cy="100" r="6" fill="currentColor"/>
        </svg>

        <img class="signin-logo" src="/assets/img/brand/musagh-logo_ivory.png" alt="مُصاغ MUSAGH" width="1300" height="400" draggable="false">

        <div class="signin-brand-body">
          <?= bilingual('منصة إدارة محلات الذهب', 'Gold shop management platform', 'p', 'signin-eyebrow') ?>
          <?= bilingual('إدارة الذهب، بدقة ووضوح', 'Gold management, precise and clear', 'h2', 'signin-headline') ?>
          <?= bilingual('المخزون والتسعير والمبيعات في مكان واحد، لكل فروع محلك.',
              'Inventory, pricing and sales in one place, for every branch of your shop.', 'p', 'signin-lead') ?>
          <ul class="signin-points">
            <li><?= bilingual('تسعير فوري حسب العيار والوزن وسعر الذهب', 'Instant pricing by karat, weight and the gold rate') ?></li>
            <li><?= bilingual('مخزون وتحويلات بين الفروع وفواتير محفوظة', 'Stock, branch transfers and preserved invoices') ?></li>
            <li><?= bilingual('موافقات المدير على الخصومات والمرتجعات', 'Manager approvals for discounts and returns') ?></li>
          </ul>
        </div>

        <a class="signin-about" href="/home.php"><?= bilingual('تعرّف على مصاغ', 'Discover Musagh') ?></a>
        <p class="signin-copyright">© 2026 Musagh · <?= bilingual('مملكة البحرين', 'Kingdom of Bahrain') ?></p>
      </section>

      <!-- Sign-in panel -->
      <main class="signin-panel">
        <div class="signin-panel-top">
          <button type="button" class="signin-lang" data-action="toggle-language"
                  data-ar-title="تغيير اللغة إلى الإنجليزية" data-en-title="Switch language to Arabic"
                  title="<?= escape_html(tx('تغيير اللغة إلى الإنجليزية', 'Switch language to Arabic')) ?>">
            <!-- Lucide "languages" icon -->
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 8 6 6"/><path d="m4 14 6-6 2-3"/><path d="M2 5h12"/><path d="M7 2h1"/><path d="m22 22-5-10-5 10"/><path d="M14 18h6"/></svg>
            <?= bilingual('English', 'العربية') ?>
          </button>
        </div>

        <div class="signin-content">
          <?= bilingual('مرحبًا بك', 'Welcome back', 'p', 'signin-welcome') ?>
          <?= bilingual('تسجيل الدخول', 'Sign in', 'h1', 'signin-title') ?>
          <?= bilingual('لمديري المحلات وحسابات الفروع ومسؤولي المنصة.',
              'For shop managers, branch accounts and platform administrators.', 'p', 'signin-subtitle') ?>

          <form id="login-form" class="signin-form" novalidate>
            <div class="signin-field">
              <label class="signin-label" for="email" data-i18n="common.email"><?= escape_html(tx('البريد الإلكتروني', 'Email')) ?></label>
              <!-- autocomplete="username": password managers pair the saved password with this email -->
              <input class="form-input signin-input" id="email" name="email" type="email" dir="ltr" autocomplete="username" autocapitalize="none" spellcheck="false" required
                     inputmode="email" placeholder="name@example.com" aria-describedby="email-error">
              <p class="field-error signin-error" id="email-error"></p>
            </div>

            <div class="signin-field">
              <div class="signin-label-row">
                <?= str_replace('<label', '<label for="password"', bilingual('كلمة المرور', 'Password', 'label', 'signin-label')) ?>
                <a class="signin-forgot" href="/forgot-password.php" data-ar="نسيت كلمة المرور؟" data-en="Forgot password?"><?= escape_html(tx('نسيت كلمة المرور؟', 'Forgot password?')) ?></a>
              </div>
              <?php render_password_input('password', 'name="password" autocomplete="current-password" required aria-describedby="password-error"'); ?>
              <p class="field-error signin-error" id="password-error"></p>
            </div>

            <div class="note signin-message" id="form-message" role="status" hidden>
              <!-- Lucide "info" icon -->
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>
              <div id="form-message-text"></div>
            </div>

            <button type="submit" id="login-button" class="signin-submit" data-ar="تسجيل الدخول" data-en="Sign in"><?= escape_html(tx('تسجيل الدخول', 'Sign in')) ?></button>
          </form>

          <p class="signin-activate">
            <?= bilingual('لديك دعوة تفعيل؟', 'Have an activation invite?') ?>
            <a href="/activate.php" data-ar="تفعيل الحساب" data-en="Activate account"><?= escape_html(tx('تفعيل الحساب', 'Activate account')) ?></a>
          </p>
        </div>
      </main>
    </div>
  </div>

  <?php render_common_scripts(); ?>
  <script src="/assets/js/password-toggle.js"></script>
  <script src="/assets/js/login.js"></script>
</body>
</html>
