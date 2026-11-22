<?php
/*
 * Forgot password: platform admins and shop managers ask for a reset link by email.
 * Branch accounts are shared per branch, so they recover through their shop manager.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/session.php';
require_once __DIR__ . '/../src/views/page_head.php';

start_secure_session();
?>
<!doctype html>
<?= html_open_tag() ?>
<head>
  <?php render_page_head('Forgot password · Musagh | مُصاغ'); ?>
</head>
<body>
  <div class="auth-frame">
    <div class="auth-frame-inner">
      <div class="auth-frame-logo">
        <img class="logo" src="/assets/img/brand/musagh-logo_ivory.png" alt="مُصاغ MUSAGH" draggable="false">
      </div>
      <div class="panel auth-frame-panel">
        <h1 class="auth-frame-title" data-ar="نسيت كلمة المرور" data-en="Forgot password"></h1>
        <p class="muted-text"
           data-ar="لمسؤولي المنصة ومديري المحلات: أدخل بريد حسابك وسنرسل إليك رابطًا لإعادة تعيين كلمة المرور."
           data-en="Platform administrators and shop managers: enter your account email and we will send you a password reset link."></p>

        <form id="forgot-form" class="login-form" novalidate>
          <div class="form-field">
            <label class="form-label" for="forgot-email" data-i18n="common.email"></label>
            <input class="form-input" id="forgot-email" name="email" type="email" dir="ltr" autocomplete="username" autocapitalize="none" spellcheck="false" required>
            <p class="field-error" id="forgot-error" role="alert"></p>
          </div>

          <button type="submit" id="forgot-button" class="button button-primary button-touch button-full-width" data-ar="إرسال رابط إعادة التعيين" data-en="Send reset link"></button>
        </form>

        <div class="note" id="forgot-success" role="status" hidden>
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg>
          <div>
            <span data-ar="إذا كان هذا البريد لحساب مسؤول أو مدير محل نشط، فستصلك رسالة خلال دقائق تحتوي على رابط صالح لمدة 60 دقيقة ولمرة واحدة. تحقق أيضًا من مجلد الرسائل غير المرغوب فيها."
                  data-en="If this email belongs to an active administrator or shop manager account, you will receive a message within a few minutes with a link that works once and expires in 60 minutes. Check your spam folder too."></span>
          </div>
        </div>

        <p class="muted-text"
           data-ar="حسابات الفروع: تواصل مع مدير المحل لإعادة ضبط كلمة المرور."
           data-en="Branch accounts: contact your shop manager to reset the password."></p>
        <p class="auth-frame-footer"><a href="/index.php" data-ar="العودة لتسجيل الدخول" data-en="Back to sign in"></a></p>
      </div>
    </div>
  </div>
  <?php render_common_scripts(); ?>
  <script src="/assets/js/forgot-password.js"></script>
</body>
</html>
