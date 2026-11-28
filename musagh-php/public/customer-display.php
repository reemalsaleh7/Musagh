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
require_once __DIR__ . '/../src/app_version.php';

header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');   // Cannot be shown inside another site's frame
header("Content-Security-Policy: frame-ancestors 'none'");   // Replaces the 'self' rule from page_bootstrap.php
?>
<!doctype html>
<?= html_open_tag() ?>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="referrer" content="no-referrer">
  <meta name="robots" content="noindex">
  <meta name="app-version" content="<?= escape_html(app_version()) ?>">
  <title>Musagh | مُصاغ</title>
  <link rel="icon" type="image/png" href="/favicon.png">
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Arabic:wght@400;500;600;700&family=Inter:wght@400;500;600;700&display=swap">
  <link rel="stylesheet" href="<?= escape_html(versioned_asset('/assets/css/main.css')) ?>">
</head>
<body class="customer-display">
  <header class="cd-header">
    <img class="cd-logo" id="cd-musagh-logo" src="/assets/img/brand/musagh-logo_ivory.png" alt="مُصاغ MUSAGH" draggable="false">
    <?php // The shop / branch logo replaces it when one is set (loaded with the display token, customer-display.js) ?>
    <span class="cd-shop-logo" id="cd-shop-logo" hidden><img alt="" draggable="false"></span>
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

    <section class="cd-screen cd-message cd-greeting" id="screen-welcome" hidden>
      <img class="cd-symbol" src="/assets/img/brand/musagh-symbol_burgundy.png" alt="" draggable="false">
      <h1 data-ar="أهلًا وسهلًا" data-en="Welcome"><?= tx('أهلًا وسهلًا', 'Welcome') ?></h1>
      <p data-ar="ستظهر هنا تفاصيل قطعكم وأسعارها أثناء البيع." data-en="Your items and their prices will appear here during the sale."><?= tx('ستظهر هنا تفاصيل قطعكم وأسعارها أثناء البيع.', 'Your items and their prices will appear here during the sale.') ?></p>
    </section>

    <!-- The price of the item being looked at (the last one scanned), for browsing and comparing. Scanning sells nothing. -->
    <section class="cd-screen cd-quote" id="screen-quotation" hidden>
      <div class="cd-stage">
        <article class="cd-item" id="cd-item" aria-live="polite">
          <div class="cd-item-info">
          <div class="cd-item-head">
            <div class="cd-media cd-item-media" id="cd-item-media"></div>
            <div class="cd-item-title">
              <p class="cd-item-type" id="cd-item-type"></p>
              <h1 class="cd-item-name" id="cd-item-name"></h1>
              <p class="cd-item-code" id="cd-item-code" dir="ltr"></p>
              <div class="cd-specs">
                <div class="cd-spec"><span class="cd-spec-label" data-ar="العيار" data-en="Karat"><?= tx('العيار', 'Karat') ?></span><strong class="cd-spec-value" id="cd-item-karat"></strong></div>
                <div class="cd-spec"><span class="cd-spec-label" data-ar="الوزن" data-en="Weight"><?= tx('الوزن', 'Weight') ?></span><strong class="cd-spec-value" id="cd-item-weight"></strong></div>
              </div>
            </div>
          </div>

          <dl class="cd-breakdown">
            <div><dt data-ar="قيمة الذهب" data-en="Gold value"><?= tx('قيمة الذهب', 'Gold value') ?></dt><dd id="cd-item-gold"></dd></div>
            <div><dt data-ar="المصنعية" data-en="Workmanship"><?= tx('المصنعية', 'Workmanship') ?></dt><dd id="cd-item-making"></dd></div>
            <div><dt data-ar="الرسوم" data-en="Fees"><?= tx('الرسوم', 'Fees') ?></dt><dd id="cd-item-fees"></dd></div>
            <div id="cd-item-discount-row"><dt data-ar="الخصم" data-en="Discount"><?= tx('الخصم', 'Discount') ?></dt><dd id="cd-item-discount"></dd></div>
            <div><dt id="cd-vat-label"></dt><dd id="cd-item-vat"></dd></div>
          </dl>
          <p class="cd-gram" id="cd-gram"></p>
          </div>

          <div class="cd-price-block">
            <p class="cd-price-label" data-ar="سعر القطعة" data-en="Item price"><?= tx('سعر القطعة', 'Item price') ?></p>
            <p class="cd-was" id="cd-was" hidden>
              <s class="cd-was-price" id="cd-was-price"></s>
              <span class="cd-saving" id="cd-saving"></span>
            </p>
            <p class="cd-price"><span class="cd-price-amount" id="cd-price"></span> <span class="cd-currency" data-ar="د.ب" data-en="BHD"><?= tx('د.ب', 'BHD') ?></span></p>
            <p class="cd-price-note" id="cd-price-note"></p>
          </div>
        </article>
      </div>
      <aside class="cd-viewed" id="cd-viewed" hidden aria-labelledby="cd-viewed-title">
        <h2 class="cd-viewed-title" id="cd-viewed-title" data-ar="قطع تمت معاينتها" data-en="Items viewed"><?= tx('قطع تمت معاينتها', 'Items viewed') ?></h2>
        <div class="cd-viewed-list" id="cd-viewed-list"></div>
      </aside>
      <p class="cd-foot"><span data-ar="يُراجع السعر عند إتمام الشراء" data-en="The price is confirmed at checkout"><?= tx('يُراجع السعر عند إتمام الشراء', 'The price is confirmed at checkout') ?></span>
        <span class="cd-updated" id="cd-updated"></span></p>
    </section>

    <section class="cd-screen cd-message cd-greeting" id="screen-thank-you" hidden>
      <img class="cd-symbol" src="/assets/img/brand/musagh-symbol_burgundy.png" alt="" draggable="false">
      <h1 data-ar="شكرًا لتسوقكم معنا" data-en="Thank you for shopping with us"><?= tx('شكرًا لتسوقكم معنا', 'Thank you for shopping with us') ?></h1>
      <p data-ar="نتمنى أن تسعدكم قطعكم الجديدة." data-en="We hope you enjoy your new pieces."><?= tx('نتمنى أن تسعدكم قطعكم الجديدة.', 'We hope you enjoy your new pieces.') ?></p>
    </section>

    <section class="cd-screen cd-message cd-warning" id="screen-offline" hidden>
      <h1 data-ar="شاشة العميل غير متصلة" data-en="Customer display not connected"><?= tx('شاشة العميل غير متصلة', 'Customer display not connected') ?></h1>
      <p data-ar="بانتظار اتصال شاشة الكاشير. لا تُعرض أسعار قديمة." data-en="Waiting for the cashier screen. Old prices are not shown."></p>
    </section>

    <section class="cd-screen cd-message cd-warning" id="screen-invalid" hidden>
      <h1 data-ar="انتهى ربط شاشة العميل" data-en="Customer display pairing ended"><?= tx('انتهى ربط شاشة العميل', 'Customer display pairing ended') ?></h1>
      <p data-ar="افتح شاشة العميل من جديد من شاشة الكاشير، أو أنشئ رابط ربط جديد (الرابط يعمل مرة واحدة ولدقائق قليلة)." data-en="Open the customer display again from the cashier screen, or create a new pairing link (a link works once, for a few minutes)."></p>
    </section>
  </main>

  <script>const TRANSLATIONS = <?= json_encode(get_translations(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
  <script src="<?= escape_html(versioned_asset('/assets/js/i18n.js')) ?>"></script>
  <script src="<?= escape_html(versioned_asset('/assets/js/customer-display.js')) ?>"></script>
</body>
</html>
