<?php
/*
 * Customer display window (read-only). Opened from the cashier screen, usually moved to a second
 * monitor (Windows "Extend" mode) and shown full screen.
 *
 * No sign-in: the window receives a display token in its URL fragment (#t=...), which the browser never
 * sends to the server. assets/js/customer-display.js keeps it for this window only (sessionStorage),
 * removes it from the address bar and asks /api/customer-display/state.php for the current state.
 *
 * This page deliberately does NOT use the normal page head: that prints the CSRF token, which must never
 * reach the customer screen. No PHP session is started here.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/views/i18n.php';
require_once __DIR__ . '/../src/views/icons.php';

header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');   // Cannot be shown inside another site's frame
?>
<!doctype html>
<?= html_open_tag() ?>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="referrer" content="no-referrer">
  <meta name="robots" content="noindex">
  <title>Musagh | مُصاغ</title>
  <link rel="icon" type="image/png" href="/favicon.png">
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Arabic:wght@400;500;600;700&family=Inter:wght@400;500;600;700&display=swap">
  <link rel="stylesheet" href="/assets/css/main.css">
</head>
<body class="customer-display">
  <header class="cd-header">
    <img class="cd-logo" src="/assets/img/brand/musagh-logo_ivory.png" alt="مُصاغ MUSAGH" draggable="false">
    <div class="cd-shop">
      <div class="cd-shop-name" id="cd-shop-name"></div>
      <div class="cd-branch-name" id="cd-branch-name"></div>
    </div>
    <div class="cd-header-actions">
      <button type="button" class="button button-ghost button-small cd-header-button" data-action="toggle-language">
        <?= icon('languages') ?><span data-ar="English" data-en="العربية"><?= tx('English', 'العربية') ?></span>
      </button>
      <button type="button" class="button button-ghost button-small cd-header-button" id="cd-fullscreen">
        <span data-ar="ملء الشاشة" data-en="Full screen"><?= tx('ملء الشاشة', 'Full screen') ?></span>
      </button>
    </div>
  </header>

  <main class="cd-main">
    <section class="cd-screen cd-message" id="screen-connecting">
      <p data-ar="جارٍ الاتصال…" data-en="Connecting…"><?= tx('جارٍ الاتصال…', 'Connecting…') ?></p>
    </section>

    <section class="cd-screen cd-message" id="screen-welcome" hidden>
      <h1 data-ar="أهلًا وسهلًا" data-en="Welcome"><?= tx('أهلًا وسهلًا', 'Welcome') ?></h1>
      <p data-ar="ستظهر هنا تفاصيل قطعكم وأسعارها أثناء البيع." data-en="Your items and their prices will appear here during the sale."></p>
    </section>

    <section class="cd-screen" id="screen-quotation" hidden>
      <div class="cd-quotation-banner">
        <strong data-ar="عرض سعر مبدئي" data-en="Quotation"><?= tx('عرض سعر مبدئي', 'Quotation') ?></strong>
        <span data-ar="الأسعار غير نهائية حتى إتمام البيع وإصدار الفاتورة." data-en="Prices are not final until the sale is completed and the invoice is issued."></span>
      </div>
      <div class="cd-table-wrapper">
        <table class="cd-table">
          <thead>
            <tr>
              <th data-ar="القطعة" data-en="Item"></th>
              <th data-ar="العيار" data-en="Karat"></th>
              <th data-ar="الوزن (غ)" data-en="Weight (g)"></th>
              <th data-ar="سعر الغرام (د.ب)" data-en="Price per gram (BHD)"></th>
              <th data-ar="قيمة الذهب" data-en="Gold value"></th>
              <th data-ar="المصنعية" data-en="Workmanship"></th>
              <th data-ar="الرسوم" data-en="Fees"></th>
              <th data-ar="الخصم" data-en="Discount"></th>
              <th data-ar="الضريبة" data-en="VAT"></th>
              <th data-ar="الإجمالي (د.ب)" data-en="Total (BHD)"></th>
            </tr>
          </thead>
          <tbody id="cd-lines"></tbody>
        </table>
      </div>
      <dl class="cd-totals">
        <div><dt data-ar="قيمة الذهب" data-en="Gold value"></dt><dd id="cd-total-gold"></dd></div>
        <div><dt data-ar="المصنعية" data-en="Workmanship"></dt><dd id="cd-total-making"></dd></div>
        <div><dt data-ar="الرسوم" data-en="Fees"></dt><dd id="cd-total-fees"></dd></div>
        <div id="cd-discount-row"><dt data-ar="الخصم" data-en="Discount"></dt><dd id="cd-total-discount"></dd></div>
        <div><dt id="cd-vat-label"></dt><dd id="cd-total-vat"></dd></div>
        <div class="cd-grand-total"><dt data-ar="الإجمالي (د.ب)" data-en="Total (BHD)"></dt><dd id="cd-total"></dd></div>
      </dl>
      <p class="cd-rate-note" id="cd-rate-note"></p>
    </section>

    <section class="cd-screen cd-message" id="screen-thank-you" hidden>
      <h1 data-ar="شكرًا لتسوقكم معنا" data-en="Thank you for shopping with us"><?= tx('شكرًا لتسوقكم معنا', 'Thank you for shopping with us') ?></h1>
    </section>

    <section class="cd-screen cd-message cd-warning" id="screen-offline" hidden>
      <h1 data-ar="شاشة العميل غير متصلة" data-en="Customer display not connected"><?= tx('شاشة العميل غير متصلة', 'Customer display not connected') ?></h1>
      <p data-ar="بانتظار اتصال شاشة الكاشير. لا تُعرض أسعار قديمة." data-en="Waiting for the cashier screen. Old prices are not shown."></p>
    </section>

    <section class="cd-screen cd-message cd-warning" id="screen-invalid" hidden>
      <h1 data-ar="انتهى ربط شاشة العميل" data-en="Customer display pairing ended"><?= tx('انتهى ربط شاشة العميل', 'Customer display pairing ended') ?></h1>
      <p data-ar="افتح شاشة العميل من جديد من شاشة الكاشير." data-en="Open the customer display again from the cashier screen."></p>
    </section>
  </main>

  <script>const TRANSLATIONS = <?= json_encode(get_translations(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
  <script src="/assets/js/i18n.js"></script>
  <script src="/assets/js/customer-display.js"></script>
</body>
</html>
