<?php
/*
 * Logo control (shop logo in Settings, optional branch logo in Branches), managed by the shop manager.
 * Preview shows the logo as it appears on the sidebar (same size rules, on the frame colour, backing only when needed).
 * Empty margins embedded in the image are detected on the server and offered as a before/after preview (branding.js). Upload / replace /
 * remove go to /api/branding/logo.php (branding.js); the server checks the file and the shop ownership again.
 */

require_once __DIR__ . '/../branding.php';

/**
 * $own: the logo set for this shop / branch (or null). $inherited: what is shown without it (a branch: the shop
 * logo, or null = Musagh). The preview shows $own ?? $inherited ?? the Musagh logo.
 */
function render_logo_control(string $target, ?int $branch_id, ?array $own, ?array $inherited, string $title_ar, string $title_en): void
{
    $shown = $own ?? $inherited;
    $state = $own !== null
        ? ($target === 'shop' ? ['شعار المحل مفعّل.', 'The shop logo is in use.'] : ['لهذا الفرع شعار خاص.', 'This branch has its own logo.'])
        : ($target === 'branch' && $inherited !== null ? ['يستخدم شعار المحل.', 'Uses the shop logo.'] : ['يظهر شعار مُصاغ (لا يوجد شعار).', 'Shows the Musagh logo (no logo set).']);
    $id_suffix = $target . ($branch_id !== null ? '-' . $branch_id : '');
    ?>
    <div class="logo-control" data-logo-control data-target="<?= $target ?>" <?= $branch_id !== null ? 'data-branch-id="' . $branch_id . '"' : '' ?>
         data-has-own="<?= $own !== null ? '1' : '0' ?>" data-inherited-url="<?= escape_html($inherited['url'] ?? '') ?>">
      <div class="logo-control-text">
        <h3 class="logo-control-title"><?= bilingual($title_ar, $title_en) ?></h3>
        <p class="logo-control-state" data-logo-state><?= bilingual(...$state) ?></p>
        <p class="logo-control-hint"><?= bilingual('PNG أو JPEG أو WebP حتى 10 ميغابايت. الصور الكبيرة تُصغَّر تلقائيًا بنفس النسبة دون قص.', 'PNG, JPEG or WebP up to 10 MB. Large pictures are scaled down automatically, keeping their proportions, nothing cropped.') ?></p>
      </div>
      <div class="logo-control-preview" aria-hidden="true">
        <span class="logo-preview-strip">
          <span class="logo-preview-box shop-logo-box" data-logo-preview data-logo-visibility style="--logo-ratio: <?= logo_ratio_css($shown) ?>" <?= $shown === null ? 'hidden' : '' ?>><img src="<?= escape_html($shown['url'] ?? '') ?>" alt=""></span>
          <img class="logo-preview-musagh" data-logo-musagh src="/assets/img/brand/musagh-logo_ivory.png" alt="" <?= $shown !== null ? 'hidden' : '' ?>>
        </span>
      </div>
      <div class="logo-control-actions">
        <label class="button button-outline button-small logo-upload" for="logo-file-<?= $id_suffix ?>">
          <?= icon('download', 'icon logo-upload-icon') ?><span data-logo-upload-label><?= $own !== null ? bilingual('استبدال الشعار', 'Replace logo') : bilingual('رفع شعار', 'Upload logo') ?></span>
        </label>
        <input class="visually-hidden" type="file" id="logo-file-<?= $id_suffix ?>" accept="image/png,image/jpeg,image/webp" data-logo-file>
        <button type="button" class="button button-ghost button-small danger-text" data-logo-remove <?= $own === null ? 'hidden' : '' ?>>
          <?= icon('x') ?><?= $target === 'shop' ? bilingual('إزالة الشعار', 'Remove logo') : bilingual('إزالة شعار الفرع', 'Remove branch logo') ?></button>
      </div>
      <div class="logo-trim" data-logo-trim hidden>
        <p class="logo-trim-text"><?= bilingual('في الصورة هوامش فارغة حول الشعار تصغّر ظهوره. هذه معاينة بعد إزالتها فقط (لا يُقص شيء من الشعار نفسه):',
            'The picture has empty margins around the logo that make it look small. Preview with only those margins removed (nothing of the logo itself is cut):') ?></p>
        <div class="logo-trim-compare">
          <figure><span class="logo-preview-strip"><span class="shop-logo-box" data-logo-visibility data-trim-before><img alt=""></span></span>
            <figcaption><?= bilingual('الآن', 'Now') ?></figcaption></figure>
          <figure><span class="logo-preview-strip"><span class="shop-logo-box" data-logo-visibility data-trim-after><img alt=""></span></span>
            <figcaption><?= bilingual('بعد إزالة الهوامش', 'Margins removed') ?></figcaption></figure>
        </div>
        <div class="logo-trim-actions">
          <button type="button" class="button button-primary button-small" data-trim-apply><?= bilingual('إزالة الهوامش', 'Remove the margins') ?></button>
          <button type="button" class="button button-ghost button-small" data-trim-dismiss><?= bilingual('إبقاء كما هو', 'Keep as it is') ?></button>
        </div>
      </div>
      <?php // Background removal (assets/js/branding.js + api action bg_*): previewed first, saved as a separate transparent
            // file; the original is kept and can be restored. A solid background is previewed automatically; any other
            // background needs the manager's colour and tolerance, and is explained as not suitable for automatic removal. ?>
      <div class="logo-bg" data-logo-bg hidden>
        <h4 class="logo-bg-title"><?= bilingual('إزالة خلفية الشعار', 'Remove the logo background') ?></h4>
        <p class="logo-trim-text" data-bg-text></p>
        <div class="logo-trim-compare">
          <figure><span class="logo-preview-strip"><span class="shop-logo-box" data-bg-before><img alt=""></span></span>
            <figcaption><?= bilingual('الأصل', 'Original') ?></figcaption></figure>
          <figure><span class="logo-preview-strip logo-bg-checker"><span class="shop-logo-box" data-bg-after><img alt=""></span></span>
            <figcaption><?= bilingual('بخلفية شفافة', 'Transparent background') ?></figcaption></figure>
        </div>
        <div class="logo-bg-controls" data-bg-controls hidden>
          <label class="logo-bg-field"><?= bilingual('لون الخلفية', 'Background colour') ?> <input type="color" data-bg-color></label>
          <label class="logo-bg-field"><?= bilingual('درجة التسامح', 'Tolerance') ?> <input type="range" min="4" max="120" step="2" value="28" data-bg-tolerance>
            <output class="num" data-bg-tolerance-value>28</output></label>
          <button type="button" class="button button-outline button-small" data-bg-preview><?= bilingual('معاينة', 'Preview') ?></button>
        </div>
        <div class="logo-trim-actions">
          <button type="button" class="button button-primary button-small" data-bg-apply disabled><?= bilingual('حفظ النسخة الشفافة', 'Save the transparent version') ?></button>
          <button type="button" class="button button-ghost button-small" data-bg-dismiss><?= bilingual('إبقاء كما هو', 'Keep as it is') ?></button>
        </div>
      </div>
      <div class="logo-bg-entry">
        <button type="button" class="button button-ghost button-small" data-bg-open hidden><?= icon('sparkles') ?><?= bilingual('إزالة خلفية الشعار', 'Remove the logo background') ?></button>
        <button type="button" class="button button-ghost button-small" data-bg-restore hidden><?= icon('refresh-ccw') ?><?= bilingual('استعادة الشعار الأصلي', 'Restore the original logo') ?></button>
      </div>
      <p class="msg logo-control-message" data-logo-message role="status"></p>
    </div>
    <?php
}

/** The logo set on one branch (not the shop fallback), or null. */
function branch_own_logo(int $shop_id, int $branch_id): ?array
{
    $logo = resolve_logo($shop_id, $branch_id);
    return $logo !== null && $logo['kind'] === 'branch' ? $logo : null;
}
