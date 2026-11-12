<?php
/*
 * Shown (with HTTP 403) when a signed-in account opens a page it is not allowed to use.
 * Included by require_capability_page(); opening it directly just shows the message.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/page_head.php';

start_secure_session();
$current_account = get_signed_in_account();
$home_path = $current_account === null ? '/index.php' : get_home_path($current_account);
?>
<!doctype html>
<html lang="ar" dir="rtl">
<head>
  <?php render_page_head('No access · Musagh | مُصاغ'); ?>
</head>
<body>
  <div class="auth-frame">
    <div class="auth-frame-inner">
      <div class="panel auth-frame-panel">
        <h1 class="auth-frame-title" data-ar="لا توجد صلاحية" data-en="No access"></h1>
        <p class="muted-text" data-i18n="err.FORBIDDEN"></p>
        <p class="auth-frame-footer"><a href="<?= escape_html($home_path) ?>" data-ar="العودة للصفحة الرئيسية" data-en="Back to home"></a></p>
      </div>
    </div>
  </div>
  <?php render_common_scripts(); ?>
</body>
</html>
