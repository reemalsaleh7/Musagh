<?php
/*
 * Account activation page (FR04): the invited user opens the link from the email
 * and creates a password. The token is checked on the server before the form is shown.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/views/page_head.php';
require_once __DIR__ . '/../src/views/password_field.php';

start_secure_session();

$token = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
$invited_account = ($token !== '' && ctype_xdigit($token)) ? find_account_for_activation_token($token) : null;
?>
<!doctype html>
<?= html_open_tag() ?>
<head>
  <?php render_page_head('Activate account · Musagh | مُصاغ'); ?>
</head>
<body>
  <div class="auth-frame">
    <div class="auth-frame-inner">
      <div class="auth-frame-logo">
        <img class="logo" src="/assets/img/brand/musagh-logo_ivory.png" alt="مُصاغ MUSAGH" draggable="false">
      </div>

      <div class="panel auth-frame-panel">
        <h1 class="auth-frame-title" data-ar="تفعيل الحساب" data-en="Activate account"></h1>

        <?php if ($invited_account === null): ?>
          <p class="muted-text" data-i18n="err.TOKEN_INVALID"></p>
          <p class="auth-frame-footer"><a href="/index.php" data-ar="العودة لتسجيل الدخول" data-en="Back to sign in"></a></p>
        <?php else: ?>
          <p class="muted-text" data-ar="أنشئ كلمة مرور لحسابك. ستستخدمها مع هذا البريد لتسجيل الدخول."
             data-en="Create a password for your account. You will sign in with it and this email."></p>

          <form id="activate-form" class="login-form" novalidate data-token="<?= escape_html($token) ?>">
            <!-- The account email as the form's username: browsers and password managers then save
                 the new password for THIS account (not for another account used on the same site). -->
            <div class="form-field">
              <label class="form-label" for="activate-email" data-i18n="common.email"></label>
              <input class="form-input" id="activate-email" name="username" type="email" dir="ltr" autocomplete="username"
                     value="<?= escape_html($invited_account['email']) ?>" readonly>
            </div>
            <div class="form-field">
              <label class="form-label" for="password" data-ar="كلمة المرور الجديدة" data-en="New password"></label>
              <?php render_password_input('password', 'name="new-password" autocomplete="new-password" minlength="8" maxlength="72" required'); ?>
            </div>
            <div class="form-field">
              <label class="form-label" for="password-confirm" data-ar="تأكيد كلمة المرور" data-en="Confirm password"></label>
              <?php render_password_input('password-confirm', 'name="confirm-password" autocomplete="new-password" maxlength="72" required'); ?>
            </div>

            <p class="field-error" id="activate-error" role="alert"></p>

            <button type="submit" id="activate-button" class="button button-primary button-touch button-full-width" data-ar="تفعيل الحساب" data-en="Activate account"></button>
          </form>

          <div class="note" id="activate-success" hidden>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg>
            <div>
              <span data-ar="تم تفعيل الحساب. يمكنك الآن تسجيل الدخول." data-en="Your account is active. You can now sign in."></span>
              <a href="/index.php" data-ar="تسجيل الدخول" data-en="Sign in"></a>
            </div>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <?php render_common_scripts(); ?>
  <script src="/assets/js/password-toggle.js"></script>
  <script src="/assets/js/activate.js"></script>
</body>
</html>
