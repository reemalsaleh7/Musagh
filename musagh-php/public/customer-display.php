<?php
/*
 * Customer display window (read-only). Opened from the cashier screen, usually moved to a second
 * monitor (Windows "Extend" mode) and shown full screen.
 *
 * No sign-in: the window receives a display token in its URL fragment (#t=...), which the browser never
 * sends to the server. assets/js/customer-display.js keeps it for this window only (sessionStorage),
 * removes it from the address bar and asks /api/customer-display/state.php for the current state.
 *
 * Always in both languages: every text in Arabic with its English below it (smaller); a value is shown once.
 * The page is laid out right to left; each Arabic and English text has its own direction (lang / dir), so numbers
 * never flip and the languages never mix in one sentence. There is no language switch on this screen.
 *
 * This page deliberately does NOT use the normal page head: that prints the CSRF token, which must never
 * reach the customer screen. No PHP session is started here.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/views/i18n.php';
require_once __DIR__ . '/../src/app_version.php';

header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');   // Cannot be shown inside another site's frame
header("Content-Security-Policy: frame-ancestors 'none'");   // Replaces the 'self' rule from page_bootstrap.php

/** One text in both languages: Arabic, then the English below it (smaller); each with its own direction. */
function cd_pair(string $ar, string $en, string $tag = 'span', string $class = ''): string
{
    return '<' . $tag . ' class="cd-bi' . ($class === '' ? '' : ' ' . $class) . '"><span class="cd-ar" lang="ar" dir="rtl">' . escape_html($ar)
        . '</span><span class="cd-en" lang="en" dir="ltr">' . escape_html($en) . '</span></' . $tag . '>';
}

/** One table row: the Arabic name on the right, the value in the middle, the English name on the left (RTL page). */
function cd_row(string $ar, string $en, string $value_id, string $row_id = ''): string
{
    return '<div class="cd-row"' . ($row_id === '' ? '' : ' id="' . $row_id . '"') . '><span class="cd-row-ar" lang="ar" dir="rtl">' . escape_html($ar) . '</span>'
        . '<span class="cd-row-value" id="' . $value_id . '" dir="ltr"></span><span class="cd-row-en" lang="en" dir="ltr">' . escape_html($en) . '</span></div>';
}

/** A row whose names are filled by customer-display.js: ids "<id>" (Arabic) and "<id>-en" (English). */
function cd_row_slot(string $label_id, string $value_id): string
{
    return '<div class="cd-row"><span class="cd-row-ar" lang="ar" dir="rtl" id="' . $label_id . '"></span><span class="cd-row-value" id="' . $value_id . '" dir="ltr"></span>'
        . '<span class="cd-row-en" lang="en" dir="ltr" id="' . $label_id . '-en"></span></div>';
}

/** The same, filled later by customer-display.js: ids "<id>" (Arabic) and "<id>-en" (English). */
function cd_slot(string $id, string $tag = 'span', string $class = ''): string
{
    return '<' . $tag . ' class="cd-bi' . ($class === '' ? '' : ' ' . $class) . '"><span class="cd-ar" lang="ar" dir="rtl" id="' . $id . '"></span>'
        . '<span class="cd-en" lang="en" dir="ltr" id="' . $id . '-en"></span></' . $tag . '>';
}
?>
<!doctype html>
<html lang="ar" dir="rtl">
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
  <?php // Colours: Musagh's until the display's shop theme arrives with the first answer (customer-display.js applyTheme) ?>
  <header class="cd-header">
    <span class="cd-shop-logo" id="cd-shop-logo" data-brand-logo data-on="brand" hidden><img alt="" draggable="false"></span>
    <div class="cd-shop">
      <?= cd_slot('cd-branch-name', 'div', 'cd-branch-name') ?>
    </div>
    <div class="cd-header-actions">
      <button type="button" class="cd-header-button" id="cd-fullscreen"><?= cd_pair('ملء الشاشة', 'Full screen') ?></button>
    </div>
  </header>

  <main class="cd-main">
    <section class="cd-screen cd-message" id="screen-connecting">
      <?= cd_pair('جارٍ الاتصال…', 'Connecting…', 'p') ?>
    </section>

    <?php // Welcome: on ivory, centred: the greeting in one row (Arabic right, English left), then the description (Arabic, then English) ?>
    <section class="cd-screen cd-message cd-welcome" id="screen-welcome" hidden>
      <div class="cd-welcome-group">
        <?= cd_pair('أهلًا وسهلًا', 'Welcome', 'h1', 'cd-welcome-title cd-side') ?>
        <?= cd_pair('ستظهر هنا تفاصيل قطعكم وأسعارها أثناء البيع', 'Your items and their prices will appear here during the sale', 'p', 'cd-welcome-text') ?>
      </div>
    </section>

    <!-- The price of the item being looked at (the last one scanned), for browsing and comparing. Scanning sells nothing. -->
    <section class="cd-screen cd-quote" id="screen-quotation" hidden>
      <div class="cd-stage">
        <article class="cd-item" id="cd-item" aria-live="polite">
          <div class="cd-item-info">
            <div class="cd-item-head">
              <?php // The whole piece: never cropped or stretched (object-fit: contain) ?>
              <div class="cd-media cd-item-media" id="cd-item-media"></div>
              <div class="cd-item-title">
                <?php // Arabic on the right, its English facing it on the left, on the same level; the code once below ?>
                <?= cd_slot('cd-item-type', 'p', 'cd-item-type cd-side') ?>
                <?= cd_slot('cd-item-name', 'h1', 'cd-item-name cd-side') ?>
                <p class="cd-item-code" id="cd-item-code" dir="ltr"></p>
              </div>
            </div>

            <?php // One light table (same columns for every row): the Arabic name on the right, the value in the middle, the English name on the left ?>
            <div class="cd-table cd-breakdown">
              <?= cd_row('العيار', 'Karat', 'cd-item-karat') ?>
              <?= cd_row('الوزن (غ)', 'Weight (g)', 'cd-item-weight') ?>
              <?= cd_row('قيمة الذهب', 'Gold value', 'cd-item-gold') ?>
              <?= cd_row('المصنعية', 'Workmanship', 'cd-item-making') ?>
              <?= cd_row('الرسوم', 'Fees', 'cd-item-fees') ?>
              <?= cd_row_slot('cd-vat-label', 'cd-item-vat') ?>
              <?= cd_row('الخصم', 'Discount', 'cd-item-discount', 'cd-item-discount-row') ?>
              <?= cd_row_slot('cd-gram', 'cd-gram-value') ?>
            </div>
          </div>

          <?php // The price: the main thing on the screen, on the shop's colour; the amount once, the currency in both languages, smaller ?>
          <div class="cd-price-block">
            <?= cd_pair('سعر القطعة', 'Item price', 'p', 'cd-price-label') ?>
            <div class="cd-was" id="cd-was" hidden>
              <s class="cd-was-price" id="cd-was-price" dir="ltr"></s>
              <span class="cd-saving"><?= cd_pair('خصم', 'Discount') ?><span class="cd-saving-value" id="cd-saving" dir="ltr"></span></span>
            </div>
            <p class="cd-price" dir="ltr"><span class="cd-price-amount" id="cd-price"></span><?= cd_pair('د.ب', 'BHD', 'span', 'cd-currency') ?></p>
            <?= cd_slot('cd-price-note', 'p', 'cd-price-note') ?>
          </div>
        </article>
      </div>
      <aside class="cd-viewed" id="cd-viewed" hidden aria-labelledby="cd-viewed-title">
        <h2 class="cd-viewed-title" id="cd-viewed-title"><?= cd_pair('قطع تمت معاينتها', 'Items viewed') ?></h2>
        <div class="cd-viewed-list" id="cd-viewed-list"></div>
      </aside>
      <?php // One Arabic line, the English line below it; the time of the price once, beside them ?>
      <div class="cd-foot">
        <?= cd_pair('يُراجع السعر عند إتمام الشراء · آخر تحديث للسعر', 'The price is confirmed at checkout · Price updated', 'div', 'cd-foot-text') ?>
        <span class="cd-updated-time" id="cd-updated" dir="ltr"></span>
      </div>
    </section>

    <section class="cd-screen cd-message cd-greeting" id="screen-thank-you" hidden>
      <div class="cd-greeting-group">
        <div class="cd-mark"><span class="cd-mark-logo" data-brand-logo data-on="surface" hidden><img alt="" draggable="false"></span><span class="cd-mark-symbol" aria-hidden="true"></span></div>
        <?= cd_pair('شكرًا لتسوقكم معنا', 'Thank you for shopping with us', 'h1') ?>
        <?= cd_pair('نتمنى أن تسعدكم قطعكم الجديدة', 'We hope you enjoy your new pieces', 'p', 'cd-greeting-text') ?>
      </div>
    </section>

    <section class="cd-screen cd-message cd-warning" id="screen-offline" hidden>
      <?= cd_pair('شاشة العميل غير متصلة', 'Customer display not connected', 'h1') ?>
      <?= cd_pair('بانتظار اتصال شاشة الكاشير. لا تُعرض أسعار قديمة', 'Waiting for the cashier screen. Old prices are not shown', 'p') ?>
    </section>

    <section class="cd-screen cd-message cd-warning" id="screen-invalid" hidden>
      <?= cd_pair('انتهى ربط شاشة العميل', 'Customer display pairing ended', 'h1') ?>
      <?= cd_pair('افتح شاشة العميل من جديد من شاشة الكاشير، أو أنشئ رابط ربط جديد (الرابط يعمل مرة واحدة ولدقائق قليلة)', 'Open the customer display again from the cashier screen, or create a new pairing link (a link works once, for a few minutes)', 'p') ?>
    </section>
  </main>

  <script src="<?= escape_html(versioned_asset('/assets/js/customer-display.js')) ?>"></script>
</body>
</html>
