<?php
/*
 * Include this FIRST in every page (not API endpoints; they use api_bootstrap.php).
 * It hides PHP error details from visitors and shows a friendly page instead.
 * The real error goes to the PHP error log.
 */

ini_set('display_errors', '0');
date_default_timezone_set('Asia/Bahrain');   // Times are shown in Bahrain time

// Clickjacking: no other site may show these pages inside a frame. Same-origin framing stays allowed (nothing in the app
// frames itself today; printing, PDFs and new tabs are not frames). The customer display sets the stricter 'none'.
if (!headers_sent()) {
    header('X-Frame-Options: SAMEORIGIN');
    header("Content-Security-Policy: frame-ancestors 'self'");
}

set_exception_handler(function (Throwable $error) {
    error_log('Musagh page error: ' . $error->getMessage() . ' in ' . $error->getFile() . ':' . $error->getLine());
    http_response_code(500);
    ?>
<!doctype html>
<html lang="ar" dir="rtl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Musagh | مُصاغ</title>
  <link rel="stylesheet" href="/assets/css/main.css">
</head>
<body>
  <div class="auth-frame">
    <div class="auth-frame-inner">
      <div class="panel auth-frame-panel">
        <h1 class="auth-frame-title">تعذّر تحميل الصفحة · This page didn't load</h1>
        <p class="muted-text">حدث خطأ. حاول مرة أخرى أو ارجع للرئيسية. · Something went wrong. Try again or go back home.</p>
        <p class="auth-frame-footer"><a href="/index.php">الرئيسية · Home</a></p>
      </div>
    </div>
  </div>
</body>
</html>
    <?php
});
