<?php
/*
 * Forgot password. Self-service reset needs real email delivery, which is added in a later stage.
 * Until then, the page explains who can help.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/session.php';
require_once __DIR__ . '/../src/views/page_head.php';

start_secure_session();
?>
<!doctype html>
<html lang="ar" dir="rtl">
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
           data-ar="استعادة كلمة المرور عبر البريد ستتوفر لاحقًا. حسابات الفروع: تواصل مع مدير المحل. المديرون: تواصلوا مع مسؤول منصة مُصاغ."
           data-en="Email password reset will be available later. Branch accounts: contact your shop manager. Managers: contact the Musagh platform administrator."></p>
        <p class="auth-frame-footer"><a href="/index.php" data-ar="العودة لتسجيل الدخول" data-en="Back to sign in"></a></p>
      </div>
    </div>
  </div>
  <?php render_common_scripts(); ?>
</body>
</html>
