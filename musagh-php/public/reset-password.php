<?php
/*
 * Reset password page: the user opens the link from the reset email and creates a new password.
 * The token is checked on the server before the form is shown (and again when the form is sent).
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/password_reset.php';
require_once __DIR__ . '/../src/views/page_head.php';
require_once __DIR__ . '/../src/views/password_field.php';

start_secure_session();
header('Referrer-Policy: no-referrer');   // Keep the token out of Referer headers

$token = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
$reset_account = ($token !== '' && ctype_xdigit($token)) ? find_account_for_reset_token($token) : null;
?>
<!doctype html>
<?= html_open_tag() ?>
<head>
  <?php render_page_head('Reset password · Musagh | مُصاغ'); ?>
</head>
<body>
  <div class="auth-frame">
    <div class="auth-frame-inner">
      <div class="auth-frame-logo">
        <img class="logo" src="/assets/img/brand/musagh-logo_ivory.png" alt="مُصاغ MUSAGH" draggable="false">
      </div>

      <div class="panel auth-frame-panel">
        <h1 class="auth-frame-title" data-ar="إعادة تعيين كلمة المرور" data-en="Reset password"></h1>

        <?php if ($reset_account === null): ?>
          <p class="muted-text" data-i18n="err.RESET_TOKEN_INVALID"></p>
          <p class="auth-frame-footer">
            <a href="/forgot-password.php" data-ar="طلب رابط جديد" data-en="Request a new link"></a>
            ·
            <a href="/index.php" data-ar="العودة لتسجيل الدخول" data-en="Back to sign in"></a>
          </p>
        <?php else: ?>
          <p class="muted-text" data-ar="أنشئ كلمة مرور جديدة لحسابك. سيتم تسجيل الخروج من جميع الأجهزة."
             data-en="Create a new password for your account. Every device will be signed out."></p>

          <form id="reset-form" class="login-form" novalidate data-token="<?= escape_html($token) ?>">
            <!-- The account email as the form's username, so password managers update the right entry. -->
            <div class="form-field">
              <label class="form-label" for="reset-email" data-i18n="common.email"></label>
              <input class="form-input" id="reset-email" name="username" type="email" dir="ltr" autocomplete="username"
                     value="<?= escape_html($reset_account['email']) ?>" readonly>
            </div>
            <div class="form-field">
              <label class="form-label" for="password" data-ar="كلمة المرور الجديدة" data-en="New password"></label>
              <?php render_password_input('password', 'name="new-password" autocomplete="new-password" minlength="8" maxlength="72" required'); ?>
            </div>
            <div class="form-field">
              <label class="form-label" for="password-confirm" data-ar="تأكيد كلمة المرور" data-en="Confirm password"></label>
              <?php render_password_input('password-confirm', 'name="confirm-password" autocomplete="new-password" maxlength="72" required'); ?>
            </div>

            <p class="field-error" id="reset-error" role="alert"></p>

            <button type="submit" id="reset-button" class="button button-primary button-touch button-full-width" data-ar="حفظ كلمة المرور" data-en="Save password"></button>
          </form>

          <div class="note" id="reset-success" hidden>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg>
            <div>
              <span data-ar="تم تغيير كلمة المرور. سجّل الدخول بكلمة المرور الجديدة." data-en="Your password was changed. Sign in with the new password."></span>
              <a href="/index.php" data-ar="تسجيل الدخول" data-en="Sign in"></a>
            </div>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <?php render_common_scripts(); ?>
  <script src="/assets/js/password-toggle.js"></script>
  <script src="/assets/js/reset-password.js"></script>
</body>
</html>
