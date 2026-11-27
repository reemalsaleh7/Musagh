<?php
/*
 * Public landing page of Musagh: an editorial, jewellery-campaign presentation of the platform before signing in.
 * Reads nothing except "is someone already signed in?" (the call to action then leads to their home page).
 * Same language mechanism as every page (musagh_lang cookie, data-ar / data-en, RTL / LTR). Display headlines are
 * composed per language (their own line breaks and emphasis): both are in the page and CSS shows the one of html[lang].
 *
 * Assets: assets/css/landing.css, assets/js/landing.js (intro sequence, parallax, reveals, pinned journey, menu).
 * Images in assets/img/landing:
 *   hero-rings-*, solitaire-satin-*, bands-satin-*  studio renders made for Musagh (path-traced, original models:
 *                                                    a solitaire and a band engraved with the logo's nested diamonds)
 *   screen-*-ar|en.webp                              real captures of the system (isolated test copy, demo shop)
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/page_head.php';
require_once __DIR__ . '/../src/barcode.php';

start_secure_session();
try {
    $signed_in_account = load_config() === null ? null : get_signed_in_account();
} catch (Throwable $error) {
    error_log('Landing page could not check the session: ' . $error->getMessage());
    $signed_in_account = null;
}
$home_path = $signed_in_account === null ? null : get_home_path($signed_in_account);
$language = get_page_language();

// Demo hang tag on the hero jewellery (positions from the studio render's camera; see landing.js)
const LANDING_DEMO_CODE = 'MS-10101';
const LANDING_TAG_CORNERS = '20.415,70.986 49.615,74.850 48.962,93.100 20.192,88.500';
const LANDING_THREAD = 'M471.8 804.1 Q477.9 815.7 450.9 840.9 C356.7 899.0 356.7 899.0 314.8 955.7 L296.1 1122.3';
const LANDING_THREAD_SHADOW = 'M471.8 804.1 Q477.9 815.7 450.9 840.9 C356.7 899.0 356.7 899.0 314.8 955.7 L296.1 1122.3';

/** The demo code as a Code 128 SVG (src/barcode.php), its own quiet zone cropped: the white panel around it gives the margin. */
function landing_barcode(int $height): string
{
    $bars = strlen(encode_code128b(LANDING_DEMO_CODE));
    return str_replace('viewBox="0 0 ' . ($bars + 20) . ' ' . $height . '"', 'viewBox="10 0 ' . $bars . ' ' . $height . '"', render_code128_svg(LANDING_DEMO_CODE, $height));
}

/** The sign-in button, or "my dashboard" when an account is already signed in. */
function landing_account_link(?string $home_path, string $class): string
{
    return $home_path === null
        ? '<a class="' . $class . '" href="/index.php">' . bilingual('تسجيل الدخول', 'Sign in') . '</a>'
        : '<a class="' . $class . '" href="' . escape_html($home_path) . '">' . bilingual('لوحتي', 'My dashboard') . '</a>';
}

/** A display headline composed per language. $ar / $en: lines (HTML allowed: <em>). */
function landing_display(array $ar, array $en, string $tag, string $class): string
{
    $lines = fn (array $list) => implode('', array_map(fn ($line) => '<span class="lx-line"><span>' . $line . '</span></span>', $list));
    return '<' . $tag . ' class="' . $class . '"><span class="lx-ar" lang="ar">' . $lines($ar) . '</span><span class="lx-en" lang="en">' . $lines($en) . '</span></' . $tag . '>';
}

/** The logo's nested diamonds, as a thin ornament. */
function landing_ornament(string $class): string
{
    return '<svg class="' . $class . '" viewBox="0 0 200 200" aria-hidden="true" focusable="false"><g fill="none" stroke="currentColor" stroke-width="0.6" stroke-linejoin="round">'
        . '<rect x="29" y="29" width="142" height="142" transform="rotate(45 100 100)"/><rect x="47" y="47" width="106" height="106" transform="rotate(45 100 100)"/>'
        . '<rect x="65" y="65" width="70" height="70" transform="rotate(45 100 100)"/><rect x="83" y="83" width="34" height="34" transform="rotate(45 100 100)"/></g></svg>';
}

$features = [
    ['المخزون والباركود', 'Inventory and barcodes', 'كل قطعة برمز وباركود وصورة ووزن وعيار. اطبع ملصقها، وامسحها بالقارئ من أي شاشة، واعرف أين هي وما حالتها.',
     'Every piece gets a code, a barcode, a photo, its weight and karat. Print its label, scan it from any screen, always know where it is and its status.'],
    ['تسعير لحظي', 'Live pricing', 'يُحسب السعر عند المسح من الوزن والعيار وسعر الذهب المرجعي، مع المصنعية والرسوم والضريبة كما ضبطها محلك.',
     'The price is worked out at scan time from weight, karat and the reference gold rate, with making charges, fees and VAT as your shop sets them.'],
    ['المبيعات والفواتير', 'Sales and invoices', 'فاتورة ضريبية تُحفظ كما صدرت بسعر لحظتها، ومرتجعات وخصومات بموافقة المدير، وتقارير تُنزَّل CSV وPDF.',
     'A tax invoice kept exactly as issued, at the price of its moment; returns and discounts approved by the manager; reports in CSV and PDF.'],
    ['شاشة العميل', 'Customer display', 'شاشة ثانية تعرض للعميل القطع وسعرها أثناء البيع، على نفس الجهاز أو على جهاز آخر يُربط برمز QR.',
     'A second screen shows the customer the pieces and their price during the sale, on the same computer or another device paired by QR code.'],
    ['الصندوق وإقفال الوردية', 'Cash register and shift closing', 'افتح الوردية بنقدها ودع النظام يحسب النقد المتوقع، ثم اعدد الدرج وأقفل. المدير يراجع الفروق ويعتمد أو يعيد للتصحيح.',
     'Open the shift with its cash and let the system work out the expected cash, then count the drawer and close. The manager reviews differences and approves or returns them.'],
    ['الفروع والصلاحيات', 'Branches and permissions', 'حساب لكل فرع بصلاحيات محددة: البيع، وتسجيل المخزون، والتحويل بين الفروع. والمدير يتابع فرعًا واحدًا أو كل الفروع.',
     'One account per branch with chosen permissions: selling, registering stock, transfers between branches. The manager follows one branch or all of them.'],
];
$steps = [
    ['inventory', 'التسجيل', 'Register', 'تُدخل القطعة بوزنها وعيارها وتكلفتها وصورتها، فيُولَّد رمزها وباركودها وتظهر في المخزون.',
     'The piece is entered with its weight, karat, cost and photo; its code and barcode are generated and it joins the inventory.'],
    ['journey', 'التتبّع', 'Track', 'كل حركة تُسجَّل: تحويل بين الفروع، تعديل، صورة جديدة، مرتجع. رحلتها كاملة في صفحة واحدة.',
     'Every movement is recorded: transfers, edits, a new photo, a return. Its whole journey on one page.'],
    ['sales', 'التسعير', 'Price', 'عند المسح يظهر تفصيل سعرها: قيمة الذهب، والمصنعية، والضريبة، والإجمالي، بسعر الذهب ووقته.',
     'At scan time its price is broken down: gold value, making charges, VAT and total, with the gold rate and its time.'],
    ['register', 'البيع والصندوق', 'Sell and close', 'تُباع وتصدر فاتورتها، ويدخل مبلغها في صندوق الوردية حتى إقفالها ومراجعتها.',
     'It is sold and invoiced; the amount goes into the shift register until it is closed and reviewed.'],
];
// Demo branches for the branch section (illustrative figures, labelled as such on the page). path: link in the hub SVG.
$branches = [
    ['ar' => 'فرع الرفاع', 'en' => 'Riffa branch', 'sales' => '18,420.350 BHD', 'invoices' => '64', 'stock' => '212 · 1,486.200 g', 'register' => ['مفتوح الآن', 'Open now'], 'share' => 0.74,
     'y' => 16, 'path' => 'M150 84 C 240 84, 250 200, 330 236'],
    ['ar' => 'فرع المنامة', 'en' => 'Manama branch', 'sales' => '24,905.100 BHD', 'invoices' => '81', 'stock' => '268 · 1,902.450 g', 'register' => ['بانتظار المراجعة', 'Awaiting review'], 'share' => 1,
     'y' => 50, 'path' => 'M150 260 C 230 260, 260 260, 330 260'],
    ['ar' => 'فرع المحرق', 'en' => 'Muharraq branch', 'sales' => '12,760.800 BHD', 'invoices' => '47', 'stock' => '154 · 1,034.900 g', 'register' => ['مقفل ومعتمد', 'Closed and approved'], 'share' => 0.51,
     'y' => 84, 'path' => 'M150 436 C 240 436, 250 320, 330 284'],
];
$img = fn (string $name, int $big, int $small, string $alt_ar, string $alt_en, string $extra = '') =>
    '<img src="/assets/img/landing/' . $name . '-' . $big . '.webp" srcset="/assets/img/landing/' . $name . '-' . $small . '.webp ' . $small . 'w, /assets/img/landing/' . $name . '-' . $big . '.webp ' . $big . 'w"'
    . ' alt="' . escape_html(tx($alt_ar, $alt_en)) . '" data-ar-alt="' . escape_html($alt_ar) . '" data-en-alt="' . escape_html($alt_en) . '"' . $extra . '>';
?>
<!doctype html>
<?= html_open_tag() ?>
<head>
  <?php render_page_head('Musagh | مُصاغ — Gold shop management'); ?>
  <meta name="description" content="Musagh: gold shop management in one place — item tracking with barcodes, live pricing, sales and invoices, customer display, cash register and branches.">
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,400..700;1,400..600&display=swap">
  <link rel="preload" href="/assets/fonts/tajawal/tajawal-arabic-700.woff2" as="font" type="font/woff2" crossorigin>
  <link rel="preload" as="image" href="/assets/img/landing/hero-rings-1300.webp" imagesrcset="/assets/img/landing/hero-rings-720.webp 720w, /assets/img/landing/hero-rings-1300.webp 1300w" imagesizes="(max-width: 860px) 92vw, 52vw">
  <link rel="stylesheet" href="<?= escape_html(versioned_asset('/assets/css/landing.css')) ?>">
  <script>
    document.documentElement.classList.add("lx-js");
    // Open and refresh on the hero (the first screen); a link to a section (#...) still goes to it.
    if (!location.hash && "scrollRestoration" in history) { history.scrollRestoration = "manual"; window.scrollTo(0, 0); }
  </script>
</head>
<body class="landing-body">
  <a class="lx-skip" href="#about"><?= bilingual('تخطَّ إلى المحتوى', 'Skip to content') ?></a>

  <!-- ===================== Navigation ===================== -->
  <header class="lx-nav" data-nav>
    <div class="lx-wrap lx-nav-row">
      <a class="lx-brand" href="/home.php" aria-label="مُصاغ MUSAGH"><img src="/assets/img/brand/musagh-logo_ivory.png" alt="مُصاغ MUSAGH" width="1300" height="400"></a>
      <nav class="lx-links" id="lx-menu" aria-label="<?= escape_html(tx('أقسام الصفحة', 'Page sections')) ?>">
        <a href="#about"><?= bilingual('عن المنصة', 'About') ?></a>
        <a href="#features"><?= bilingual('المزايا', 'Features') ?></a>
        <a href="#journey"><?= bilingual('كيف يعمل', 'How it works') ?></a>
        <a href="#branches"><?= bilingual('الفروع', 'Branches') ?></a>
      </nav>
      <div class="lx-nav-actions">
        <button type="button" class="lx-lang" data-action="toggle-language" data-ar-title="تغيير اللغة إلى الإنجليزية" data-en-title="Switch language to Arabic"
                title="<?= escape_html(tx('تغيير اللغة إلى الإنجليزية', 'Switch language to Arabic')) ?>"><?= bilingual('EN', 'ع') ?></button>
        <?= landing_account_link($home_path, 'lx-btn lx-btn-ivory lx-btn-small') ?>
        <button type="button" class="lx-menu-toggle" aria-controls="lx-menu" aria-expanded="false" data-menu-toggle
                data-ar-title="القائمة" data-en-title="Menu" title="<?= escape_html(tx('القائمة', 'Menu')) ?>"><span></span><span></span></button>
      </div>
    </div>
  </header>

  <main>
    <!-- ===================== Hero: one studio scene ===================== -->
    <section class="lx-hero" data-hero>
      <div class="lx-hero-bg" data-depth="0.15" aria-hidden="true"><i class="lx-hero-light"></i><i class="lx-hero-silk"></i></div>
      <div class="lx-hero-ornament-wrap" data-depth="0.35" aria-hidden="true"><?= landing_ornament('lx-hero-ornament') ?></div>
      <div class="lx-hero-piece" data-depth="0.45" aria-hidden="true">
        <div class="lx-hero-float">
          <?= $img('hero-rings', 1300, 720, 'خاتم سوليتير وخاتم محفور بنقش مصاغ على قاعدة رخام', 'A solitaire and a band engraved with the Musagh pattern on a marble plinth',
              ' width="1300" height="1400" sizes="(max-width: 860px) 92vw, 52vw" fetchpriority="high" decoding="async" data-hero-img') ?>
          <i class="lx-hero-sheen"></i>
          <?php // Hang tag tied to the solitaire: thread drawn in the render's own coordinates, tag mapped onto the plinth face
                // in perspective (landing.js, data-corners in % of the image), real Code 128 of the demo code. ?>
          <svg class="lx-thread" viewBox="0 0 1300 1400" preserveAspectRatio="none" aria-hidden="true" focusable="false">
            <path class="lx-thread-shadow" d="<?= LANDING_THREAD_SHADOW ?>"/><path class="lx-thread-line" d="<?= LANDING_THREAD ?>"/>
          </svg>
          <div class="lx-tag" data-tag data-corners="<?= LANDING_TAG_CORNERS ?>" aria-hidden="true">
            <div class="lx-tag-card">
              <span class="lx-tag-hole"></span>
              <span class="lx-tag-brand">MUSAGH</span>
              <span class="lx-tag-barcode"><?= landing_barcode(34) ?><i class="lx-tag-beam"></i></span>
              <span class="lx-tag-code"><?= LANDING_DEMO_CODE ?></span>
              <span class="lx-tag-meta">21K · 3.900 g</span>
            </div>
          </div>
        </div>
        <div class="lx-scan-card" data-scan-card role="status" aria-live="polite">
          <span class="lx-scan-dot" aria-hidden="true"></span>
          <div>
            <p class="lx-scan-title"><?= bilingual('تم مسح القطعة', 'Piece scanned') ?> <span class="lx-scan-code"><?= LANDING_DEMO_CODE ?></span></p>
            <p class="lx-scan-row"><?= bilingual('خاتم سوليتير', 'Solitaire ring') ?> · <span class="ltr">21K · 3.900 g</span></p>
            <p class="lx-scan-row"><?= bilingual('متاحة في فرع الرفاع', 'Available in Riffa branch') ?></p>
            <span class="lx-scan-barcode"><?= landing_barcode(30) ?></span>
            <p class="lx-scan-note"><?= bilingual('بيانات عرض تجريبية', 'Demo data') ?></p>
          </div>
        </div>
      </div>
      <div class="lx-wrap lx-hero-content" data-depth="0.25">
        <p class="lx-kicker"><?= bilingual('منصة إدارة محلات الذهب', 'Gold shop management platform') ?></p>
        <?= landing_display(['كل قطعة <em>ذهب</em>،', 'تفاصيلها بين يديك'], ['Every piece', 'of <em>gold,</em>', 'every detail', 'in your hands'], 'h1', 'lx-hero-title') ?>
        <?= bilingual('منصة تجمع تتبّع القطع والتسعير والمبيعات وإدارة محلك في مكان واحد', 'One platform for tracking pieces, pricing, sales and running your shop', 'p', 'lx-hero-lead') ?>
        <div class="lx-actions">
          <a class="lx-btn lx-btn-ivory" href="#about"><?= bilingual('استكشف مصاغ', 'Explore Musagh') ?></a>
          <?= landing_account_link($home_path, 'lx-btn lx-btn-line') ?>
        </div>
      </div>
      <div class="lx-wrap lx-hero-foot" aria-hidden="true">
        <span class="lx-scroll"><?= bilingual('مرّر للأسفل', 'Scroll down') ?></span>
        <span class="lx-hero-tags"><?= bilingual('المخزون · التسعير · المبيعات · الصندوق', 'Inventory · Pricing · Sales · Cash register') ?></span>
      </div>
    </section>

    <!-- ===================== About (ivory) ===================== -->
    <section class="lx-section lx-ivory lx-about" id="about">
      <div class="lx-wrap lx-about-grid">
        <div class="lx-about-text">
          <p class="lx-eyebrow lx-reveal"><?= bilingual('عن مصاغ', 'About Musagh') ?></p>
          <?= landing_display(['صُمّمت', 'لكاونتر <em>الذهب</em>'], ['Made for', 'the gold <em>counter</em>'], 'h2', 'lx-display lx-mask') ?>
          <?= bilingual('مصاغ منصة لإدارة محلات الذهب والمجوهرات في البحرين. تحفظ بيانات كل قطعة، وتحسب سعرها من سعر الذهب وقت البيع، وتصدر فاتورتها، وتتابع نقد كل وردية، في كل فروع المحل',
              'Musagh is a management platform for gold and jewellery shops in Bahrain. It keeps the details of every piece, prices it from the gold rate at the moment of sale, issues its invoice and follows the cash of every shift, across all the shop\'s branches', 'p', 'lx-lead lx-reveal') ?>
          <dl class="lx-roles">
            <div class="lx-reveal" style="--i: 1"><dt><?= bilingual('مدير المحل', 'The shop manager') ?></dt>
              <dd><?= bilingual('يرى المخزون والمبيعات والتقارير، ويعتمد الخصومات والمرتجعات وإقفال الصناديق.', 'Sees stock, sales and reports, and approves discounts, returns and register closings.') ?></dd></div>
            <div class="lx-reveal" style="--i: 2"><dt><?= bilingual('حساب الفرع', 'The branch account') ?></dt>
              <dd><?= bilingual('حساب مشترك لموظفي الفرع: يبيع ويسجّل القطع ويحوّل بين الفروع حسب صلاحياته.', 'Shared by the branch staff: sells, registers pieces and transfers between branches as permitted.') ?></dd></div>
          </dl>
        </div>
        <figure class="lx-arch lx-about-figure" data-arch>
          <div class="lx-arch-media" data-speed="-0.06"><?= $img('solitaire-satin', 1000, 620, 'خاتم سوليتير على ساتان ماروني', 'A solitaire ring on maroon satin', ' width="1000" height="1250" sizes="(max-width: 860px) 80vw, 34vw" loading="lazy" decoding="async"') ?></div>
          <?= landing_ornament('lx-arch-ornament') ?>
        </figure>
      </div>
    </section>

    <!-- ===================== Features (maroon) ===================== -->
    <section class="lx-section lx-maroon lx-features" id="features">
      <div class="lx-wrap lx-features-grid">
        <div class="lx-features-aside">
          <p class="lx-eyebrow lx-reveal"><?= bilingual('المزايا', 'Features') ?></p>
          <?= landing_display(['ما يحتاجه المحل', 'كل يوم، في <em>مكان واحد</em>'], ['What the shop', 'needs every day, <em>in one place</em>'], 'h2', 'lx-display lx-mask') ?>
          <figure class="lx-arch lx-arch-small lx-features-figure" data-arch>
            <div class="lx-arch-media" data-speed="-0.05"><?= $img('bands-satin', 1000, 620, 'خاتمان من الذهب على ساتان ماروني، أحدهما محفور', 'Two gold bands on maroon satin, one engraved', ' width="1000" height="1250" sizes="(max-width: 860px) 70vw, 26vw" loading="lazy" decoding="async"') ?></div>
          </figure>
        </div>
        <ol class="lx-feature-list">
          <?php foreach ($features as $i => [$ar, $en, $text_ar, $text_en]): ?>
            <li class="lx-feature lx-reveal" style="--i: <?= $i % 2 ?>">
              <span class="lx-feature-num"><?= sprintf('%02d', $i + 1) ?></span>
              <div><?= bilingual($ar, $en, 'h3', 'lx-feature-title') ?><?= bilingual($text_ar, $text_en, 'p', 'lx-feature-text') ?></div>
            </li>
          <?php endforeach; ?>
        </ol>
      </div>
      <p class="lx-wrap lx-assistant lx-reveal">
        <?= bilingual('وللمدير مساعد أعمال يجيب عن أسئلة محددة من بيانات محله، مثل سعر الذهب لكل عيار، والمخزون، ومبيعات فترة، والطلبات المعلّقة. يعمل بقواعد ثابتة ويذكر مصدر كل رقم.',
            'The manager also has a business assistant that answers set questions from the shop\'s own data, such as the gold price per karat, stock, a period\'s sales and pending requests. It works by fixed rules and cites the source of every figure.') ?></p>
    </section>

    <!-- ===================== Journey + real screens (ivory, pinned on large screens) ===================== -->
    <section class="lx-ivory lx-journey" id="journey" data-journey style="--steps: <?= count($steps) ?>">
      <div class="lx-journey-pin">
        <div class="lx-wrap lx-journey-grid">
          <div class="lx-journey-text">
            <p class="lx-eyebrow"><?= bilingual('كيف يعمل', 'How it works') ?></p>
            <?= landing_display(['رحلة القطعة،', 'كما تراها في <em>مصاغ</em>'], ['The journey of a piece,', 'as you see it in <em>Musagh</em>'], 'h2', 'lx-display lx-display-sm lx-mask') ?>
            <ol class="lx-steps">
              <?php foreach ($steps as $i => [$key, $ar, $en, $text_ar, $text_en]): ?>
                <li class="lx-step<?= $i === 0 ? ' is-active' : '' ?>" data-step="<?= $i ?>">
                  <span class="lx-step-num"><?= sprintf('%02d', $i + 1) ?></span>
                  <div><?= bilingual($ar, $en, 'h3', 'lx-step-title') ?><?= bilingual($text_ar, $text_en, 'p', 'lx-step-text') ?></div>
                  <figure class="lx-step-shot"><img src="/assets/img/landing/screen-<?= $key ?>-<?= $language ?>.webp" data-src-ar="/assets/img/landing/screen-<?= $key ?>-ar.webp" data-src-en="/assets/img/landing/screen-<?= $key ?>-en.webp"
                       width="1100" height="748" loading="lazy" decoding="async" alt="<?= escape_html(tx('شاشة ' . $ar . ' في مصاغ', 'Musagh ' . $en . ' screen')) ?>"
                       data-ar-alt="<?= escape_html('شاشة ' . $ar . ' في مصاغ') ?>" data-en-alt="<?= escape_html('Musagh ' . $en . ' screen') ?>"></figure>
                </li>
              <?php endforeach; ?>
            </ol>
            <?= bilingual('لقطات حقيقية من النظام، ببيانات محل تجريبي.', 'Real captures of the system, with a demo shop\'s data.', 'p', 'lx-note') ?>
          </div>
          <div class="lx-journey-stage" aria-hidden="true">
            <div class="lx-rail"><i></i></div>
            <div class="lx-device">
              <div class="lx-device-bar"><i></i><i></i><i></i></div>
              <div class="lx-device-screens">
                <?php foreach ($steps as $i => [$key]): ?>
                  <img class="lx-screen<?= $i === 0 ? ' is-active' : '' ?>" data-screen="<?= $i ?>" src="/assets/img/landing/screen-<?= $key ?>-<?= $language ?>.webp"
                       data-src-ar="/assets/img/landing/screen-<?= $key ?>-ar.webp" data-src-en="/assets/img/landing/screen-<?= $key ?>-en.webp" width="1100" height="748" alt="" loading="lazy" decoding="async">
                <?php endforeach; ?>
              </div>
            </div>
          </div>
        </div>
      </div>
    </section>

    <!-- ===================== Branches (maroon): one central panel, every branch ===================== -->
    <section class="lx-section lx-maroon lx-branches" id="branches" data-branches>
      <div class="lx-wrap lx-branches-grid">
        <div class="lx-branches-text">
          <p class="lx-eyebrow lx-reveal"><?= bilingual('إدارة الفروع', 'Branch management') ?></p>
          <?= landing_display(['كل فروعك', 'بيد <em>وحدة</em>'], ['All your branches,', '<em>in one hand</em>'], 'h2', 'lx-display lx-mask') ?>
          <?= bilingual('قارن أداء فروعك وتابعها بضغطة زر', 'Compare your branches\' performance and follow them in one click', 'p', 'lx-lead lx-reveal') ?>
          <div class="lx-branch-picker lx-reveal" role="group" aria-label="<?= escape_html(tx('الفروع', 'Branches')) ?>" style="--i: 1">
            <?php foreach ($branches as $i => $b): ?>
              <button type="button" class="lx-branch-btn<?= $i === 0 ? ' is-active' : '' ?>" data-branch="<?= $i ?>" aria-pressed="<?= $i === 0 ? 'true' : 'false' ?>"><?= bilingual($b['ar'], $b['en']) ?></button>
            <?php endforeach; ?>
          </div>
          <?= bilingual('أرقام توضيحية لمحل تجريبي. مقارنة الفروع متاحة حسب باقة الاشتراك.', 'Illustrative figures for a demo shop. Branch comparison depends on the subscription plan.', 'p', 'lx-note lx-note-light lx-reveal') ?>
        </div>
        <div class="lx-hub lx-reveal" style="--i: 1">
          <svg class="lx-hub-links" viewBox="0 0 600 520" preserveAspectRatio="none" aria-hidden="true" focusable="false">
            <?php foreach ($branches as $i => $b): ?>
              <path class="lx-hub-link<?= $i === 0 ? ' is-active' : '' ?>" data-link="<?= $i ?>" d="<?= $b['path'] ?>" pathLength="1"/>
            <?php endforeach; ?>
          </svg>
          <?php foreach ($branches as $i => $b): ?>
            <button type="button" class="lx-node<?= $i === 0 ? ' is-active' : '' ?>" data-branch="<?= $i ?>" style="--y: <?= $b['y'] ?>%" tabindex="-1" aria-hidden="true">
              <span class="lx-node-ring"></span><?= bilingual($b['ar'], $b['en'], 'span', 'lx-node-name') ?>
            </button>
          <?php endforeach; ?>
          <div class="lx-panel" aria-live="polite">
            <div class="lx-panel-head">
              <?= bilingual('لوحة المدير', 'Manager dashboard', 'span', 'lx-panel-label') ?>
              <span class="lx-panel-branch" data-panel-branch data-ar="<?= escape_html($branches[0]['ar']) ?>" data-en="<?= escape_html($branches[0]['en']) ?>"><?= escape_html(tx($branches[0]['ar'], $branches[0]['en'])) ?></span>
            </div>
            <dl class="lx-panel-stats">
              <?php foreach ([['sales', 'صافي المبيعات · هذا الشهر', 'Net sales · this month'], ['invoices', 'الفواتير', 'Invoices'], ['stock', 'القطع في المخزون', 'Pieces in stock'], ['register', 'الصندوق', 'Cash register']] as [$key, $ar, $en]): ?>
                <div><dt><?= bilingual($ar, $en) ?></dt>
                  <dd data-stat="<?= $key ?>"<?= $key === 'register' ? ' data-ar="' . escape_html($branches[0]['register'][0]) . '" data-en="' . escape_html($branches[0]['register'][1]) . '"' : ' class="ltr num"' ?>><?= escape_html($key === 'register' ? tx($branches[0]['register'][0], $branches[0]['register'][1]) : $branches[0][$key]) ?></dd></div>
              <?php endforeach; ?>
            </dl>
            <div class="lx-panel-bars" aria-hidden="true">
              <?= bilingual('صافي المبيعات حسب الفرع', 'Net sales by branch', 'p', 'lx-bars-title') ?>
              <?php foreach ($branches as $i => $b): ?>
                <div class="lx-bar<?= $i === 0 ? ' is-active' : '' ?>" data-bar="<?= $i ?>"><?= bilingual($b['ar'], $b['en'], 'span', 'lx-bar-name') ?><span class="lx-bar-track"><i style="--w: <?= $b['share'] ?>"></i></span></div>
              <?php endforeach; ?>
            </div>
          </div>
        </div>
      </div>
      <script type="application/json" data-branch-data><?= json_encode(array_map(fn ($b) => ['ar' => $b['ar'], 'en' => $b['en'], 'sales' => $b['sales'], 'invoices' => $b['invoices'], 'stock' => $b['stock'], 'register' => $b['register']], $branches), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
    </section>

    <!-- ===================== Call to action (ivory) ===================== -->
    <section class="lx-section lx-ivory lx-cta">
      <div class="lx-wrap lx-cta-grid">
        <figure class="lx-arch lx-cta-figure" data-arch>
          <div class="lx-arch-media lx-arch-plinth" data-speed="-0.05"><?= $img('hero-rings', 1300, 720, 'خاتمان من الذهب على قاعدة رخام', 'Two gold rings on a marble plinth', ' width="1300" height="1400" sizes="(max-width: 860px) 80vw, 36vw" loading="lazy" decoding="async"') ?></div>
        </figure>
        <div class="lx-cta-text">
          <?= landing_display(['أدر محلك بثقة،', '<em>قطعة بقطعة</em>'], ['Run your shop', 'with care, <em>piece by piece</em>'], 'h2', 'lx-display lx-mask') ?>
          <?= bilingual('ادخل إلى حسابك، أو فعّل حسابك الجديد من رابط الدعوة', 'Sign in to your account, or activate your new account from your invitation link', 'p', 'lx-lead lx-reveal') ?>
          <div class="lx-actions lx-reveal" style="--i: 1">
            <?= landing_account_link($home_path, 'lx-btn lx-btn-ivory') ?>
            <?php if ($home_path === null): ?><a class="lx-btn lx-btn-line" href="/activate.php"><?= bilingual('تفعيل الحساب', 'Activate account') ?></a><?php endif; ?>
          </div>
        </div>
      </div>
    </section>
  </main>

  <!-- ===================== Footer ===================== -->
  <footer class="lx-footer">
    <div class="lx-wrap lx-footer-row">
      <img class="lx-footer-logo" src="/assets/img/brand/musagh-logo_ivory.png" alt="مُصاغ MUSAGH" width="1300" height="400" loading="lazy">
      <nav class="lx-footer-links" aria-label="<?= escape_html(tx('روابط', 'Links')) ?>">
        <a href="#about"><?= bilingual('عن المنصة', 'About') ?></a>
        <a href="#features"><?= bilingual('المزايا', 'Features') ?></a>
        <a href="#journey"><?= bilingual('كيف يعمل', 'How it works') ?></a>
        <a href="/index.php"><?= bilingual('تسجيل الدخول', 'Sign in') ?></a>
        <a href="/forgot-password.php"><?= bilingual('نسيت كلمة المرور', 'Forgot password') ?></a>
      </nav>
      <p class="lx-copy">© 2026 Musagh · <?= bilingual('مملكة البحرين', 'Kingdom of Bahrain') ?></p>
    </div>
  </footer>

  <?php render_common_scripts(); ?>
  <script src="<?= escape_html(versioned_asset('/assets/js/landing.js')) ?>" defer></script>
</body>
</html>
