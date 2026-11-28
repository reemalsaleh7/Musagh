<?php
/*
 * Logo control (shop logo in Settings, optional branch logo in Branches), managed by the shop manager.
 * Preview shows the logo as it appears on the sidebar (same size rules, on the frame colour, backing only when needed).
 * Empty margins embedded in the image are detected on the server and offered as a before/after preview (branding.js). Upload / replace /
 * remove go to /api/branding/logo.php (branding.js); the server checks the file and the shop ownership again.
 * Choosing a file (or "Edit logo") opens the logo editor (logo-editor.js): crop (free / square), zoom and display size,
 * previewed on the shop colour before saving. The original is always kept (src/logo_edit.php).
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
    static $editor_rendered = false;
    if (!$editor_rendered) {
        $editor_rendered = true;
        render_logo_editor();
    }
    ?>
    <div class="logo-control" data-logo-control data-target="<?= $target ?>" <?= $branch_id !== null ? 'data-branch-id="' . $branch_id . '"' : '' ?>
         data-has-own="<?= $own !== null ? '1' : '0' ?>" data-inherited-url="<?= escape_html($inherited['url'] ?? '') ?>">
      <div class="logo-control-text">
        <h3 class="logo-control-title"><?= bilingual($title_ar, $title_en) ?></h3>
        <p class="logo-control-state" data-logo-state><?= bilingual(...$state) ?></p>
        <p class="logo-control-hint"><?= bilingual('PNG أو JPEG أو WebP أو SVG حتى 10 ميغابايت. يُفتح محرّر للقص والحجم قبل الحفظ، ويُحفظ الأصل دائمًا. الأفضل PNG بخلفية شفافة أو SVG.', 'PNG, JPEG, WebP or SVG up to 10 MB. An editor for crop and size opens before saving, and the original is always kept. A transparent PNG or an SVG works best.') ?></p>
      </div>
      <div class="logo-control-preview" aria-hidden="true">
        <span class="logo-preview-strip">
          <span class="logo-preview-box shop-logo-box" data-logo-preview data-logo-visibility style="<?= logo_style_css($shown) ?>" <?= $shown === null ? 'hidden' : '' ?>><img src="<?= escape_html($shown['url'] ?? '') ?>" alt=""></span>
          <img class="logo-preview-musagh" data-logo-musagh src="/assets/img/brand/musagh-logo_ivory.png" alt="" <?= $shown !== null ? 'hidden' : '' ?>>
        </span>
      </div>
      <div class="logo-control-actions">
        <label class="button button-outline button-small logo-upload" for="logo-file-<?= $id_suffix ?>">
          <?= icon('download', 'icon logo-upload-icon') ?><span data-logo-upload-label><?= $own !== null ? bilingual('استبدال الشعار', 'Replace logo') : bilingual('رفع شعار', 'Upload logo') ?></span>
        </label>
        <input class="visually-hidden" type="file" id="logo-file-<?= $id_suffix ?>" accept="image/png,image/jpeg,image/webp,image/svg+xml" data-logo-file>
        <button type="button" class="button button-outline button-small" data-logo-edit <?= $own === null ? 'hidden' : '' ?>>
          <?= icon('crop') ?><?= bilingual('تعديل الشعار', 'Edit logo') ?></button>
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
          <figure><span class="logo-preview-strip"><span class="shop-logo-box" data-bg-after-brand><img alt=""></span></span>
            <figcaption><?= bilingual('على لون المحل', 'On the shop colour') ?></figcaption></figure>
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
        <button type="button" class="button button-ghost button-small" data-bg-restore hidden><?= icon('refresh-ccw') ?><?= bilingual('التراجع عن إزالة الخلفية', 'Undo the background removal') ?></button>
        <button type="button" class="button button-ghost button-small" data-logo-original hidden><?= icon('refresh-ccw') ?><?= bilingual('استعادة الشعار الأصلي', 'Restore the original logo') ?></button>
      </div>
      <p class="msg logo-control-message" data-logo-message role="status"></p>
    </div>
    <?php
}

/**
 * The logo editor dialog (once per page; assets/js/logo-editor.js). Crop, zoom and display size are separate controls.
 */
function render_logo_editor(): void
{
    ?>
    <dialog class="logo-editor" data-logo-editor aria-labelledby="logo-editor-title">
      <div class="logo-editor-head">
        <h2 class="logo-editor-title" id="logo-editor-title"><?= bilingual('قص الشعار وحجمه', 'Crop and size the logo') ?></h2>
        <p class="logo-editor-hint"><?= bilingual('اسحب الصورة لتحريكها تحت الإطار، واسحب زوايا الإطار للقص. لا يُمدَّد الشعار أبدًا.', 'Drag the picture to move it under the frame; drag the frame corners to crop. The logo is never stretched.') ?></p>
      </div>
      <div class="logo-editor-body">
        <div class="logo-editor-stage logo-bg-checker" data-le-stage tabindex="0" aria-label="<?= escape_html(tx('منطقة القص: الأسهم للتحريك، + و - للتكبير', 'Crop area: arrows to move, + and - to zoom')) ?>">
          <img class="logo-editor-image" data-le-image alt="" draggable="false">
          <div class="logo-editor-frame" data-le-frame>
            <span class="logo-editor-handle" data-le-handle="nw"></span><span class="logo-editor-handle" data-le-handle="ne"></span>
            <span class="logo-editor-handle" data-le-handle="sw"></span><span class="logo-editor-handle" data-le-handle="se"></span>
          </div>
        </div>
        <div class="logo-editor-side">
          <fieldset class="logo-editor-group">
            <legend><?= bilingual('١. القص', '1. Crop') ?></legend>
            <div class="logo-editor-shapes">
              <label><input type="radio" name="logo-editor-shape" data-le-shape="free" checked> <?= bilingual('قص حر', 'Free') ?></label>
              <label><input type="radio" name="logo-editor-shape" data-le-shape="square"> <?= bilingual('مربع', 'Square') ?></label>
            </div>
            <p class="logo-editor-size" data-le-size></p>
          </fieldset>
          <fieldset class="logo-editor-group">
            <legend><?= bilingual('٢. تكبير الصورة', '2. Zoom the picture') ?></legend>
            <div class="logo-editor-zoom">
              <button type="button" class="button button-outline button-small" data-le-zoom-out aria-label="<?= escape_html(tx('تصغير', 'Zoom out')) ?>">−</button>
              <input type="range" min="100" max="800" step="5" value="100" data-le-zoom aria-label="<?= escape_html(tx('تكبير الصورة', 'Zoom')) ?>">
              <button type="button" class="button button-outline button-small" data-le-zoom-in aria-label="<?= escape_html(tx('تكبير', 'Zoom in')) ?>">+</button>
              <output class="num" data-le-zoom-value>100%</output>
            </div>
          </fieldset>
          <fieldset class="logo-editor-group">
            <legend><?= bilingual('٣. حجم ظهور الشعار في الموقع', '3. Logo size in the app') ?></legend>
            <div class="logo-editor-zoom">
              <input type="range" min="60" max="140" step="5" value="100" data-le-scale aria-label="<?= escape_html(tx('حجم ظهور الشعار', 'Logo display size')) ?>">
              <output class="num" data-le-scale-value>100%</output>
            </div>
            <p class="logo-editor-note"><?= bilingual('لا يغيّر الصورة، فقط حجم ظهورها في القائمة.', 'It does not change the picture, only how large it appears in the menu.') ?></p>
          </fieldset>
          <div class="logo-editor-group">
            <p class="logo-editor-legend"><?= bilingual('المعاينة على لون المحل', 'Preview on the shop colour') ?></p>
            <span class="logo-editor-preview"><span class="shop-logo-box" data-le-preview data-logo-visibility><img alt=""></span></span>
          </div>
        </div>
      </div>
      <p class="msg logo-editor-message" data-le-message role="status"></p>
      <div class="logo-editor-actions">
        <button type="button" class="button button-primary" data-le-save><?= bilingual('حفظ', 'Save') ?></button>
        <button type="button" class="button button-outline" data-le-cancel><?= bilingual('إلغاء', 'Cancel') ?></button>
        <button type="button" class="button button-ghost" data-le-restore><?= icon('refresh-ccw') ?><?= bilingual('استعادة الأصل', 'Restore original') ?></button>
      </div>
    </dialog>
    <?php
}

/** The logo set on one branch (not the shop fallback), or null. */
function branch_own_logo(int $shop_id, int $branch_id): ?array
{
    $logo = resolve_logo($shop_id, $branch_id);
    return $logo !== null && $logo['kind'] === 'branch' ? $logo : null;
}
