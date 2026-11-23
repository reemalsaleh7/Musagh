<?php
/*
 * Small reusable pieces of HTML (same look as the original React components).
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/icons.php';

/** Badge colour for each status (copied from the original StatusBadge). */
const STATUS_BADGE_COLOURS = [
    'active' => 'success', 'available' => 'success', 'received' => 'success', 'completed' => 'success',
    'pending' => 'warning', 'pending_activation' => 'warning', 'invited' => 'warning', 'expiring' => 'warning',
    'open' => 'warning', 'pending_inspection' => 'warning',
    'in_transit' => 'info', 'approved' => 'info', 'in_progress' => 'info', 'in_review' => 'info',
    'rejected' => 'danger', 'expired' => 'danger', 'issue_reported' => 'danger', 'suspended' => 'danger',
    'valid' => 'success', 'upcoming' => 'info', 'resolved' => 'success',
    'used' => 'success', 'refunded' => 'success', 'released' => 'success',
];

/** e.g. status_badge('acc', 'invited') shows "مدعو / Invited" in amber. */
function status_badge(string $prefix, string $status): string
{
    $colour = STATUS_BADGE_COLOURS[$status] ?? 'neutral';
    return translated($prefix . '.' . $status, 'span', 'badge badge-' . $colour);
}

function render_page_header(string $title_ar, string $title_en, string $description_ar = '', string $description_en = '', string $actions_html = ''): void
{
    ?>
    <div class="page-header">
      <div class="page-header-text">
        <?= bilingual($title_ar, $title_en, 'h1', 'page-title') ?>
        <?php if ($description_ar !== ''): ?>
          <?= bilingual($description_ar, $description_en, 'p', 'page-description') ?>
        <?php endif; ?>
      </div>
      <?php if ($actions_html !== ''): ?>
        <div class="page-header-actions"><?= $actions_html ?></div>
      <?php endif; ?>
    </div>
    <?php
}

function render_empty_state(string $icon_name, string $title_ar, string $title_en, string $text_ar = '', string $text_en = ''): void
{
    ?>
    <div class="empty-state">
      <div class="empty-state-icon"><?= icon($icon_name) ?></div>
      <?= bilingual($title_ar, $title_en, 'p', 'empty-state-title') ?>
      <?php if ($text_ar !== ''): ?>
        <?= bilingual($text_ar, $text_en, 'p', 'empty-state-text') ?>
      <?php endif; ?>
    </div>
    <?php
}

/** A stat tile: label and value. */
function render_stat(string $label_ar, string $label_en, string $value): void
{
    ?>
    <div class="panel stat">
      <?= bilingual($label_ar, $label_en, 'div', 'stat-label') ?>
      <div class="stat-value num"><?= escape_html($value) ?></div>
    </div>
    <?php
}

/**
 * A labelled form input with a place for its error message.
 * $type: text, email, tel, date, number ... ; $extra_attributes e.g. 'dir="ltr" required'
 */
function render_form_field(string $name, string $label_ar, string $label_en, string $type = 'text', string $extra_attributes = ''): void
{
    $id = 'field-' . $name;
    ?>
    <div class="form-field">
      <label class="form-label" for="<?= $id ?>" data-ar="<?= escape_html($label_ar) ?>" data-en="<?= escape_html($label_en) ?>"><?= escape_html(tx($label_ar, $label_en)) ?></label>
      <input class="form-input" id="<?= $id ?>" name="<?= escape_html($name) ?>" type="<?= escape_html($type) ?>" <?= $extra_attributes ?>>
      <p class="field-error" role="alert"></p>
    </div>
    <?php
}

/** A labelled switch (checkbox styled as a toggle). */
function render_switch(string $name, string $label_ar, string $label_en, bool $checked = false): void
{
    ?>
    <label class="switch-row">
      <?= bilingual($label_ar, $label_en) ?>
      <span class="switch-control">
        <?php // The state in words next to the switch (not colour alone); the checkbox itself carries the state for assistive tech ?>
        <input type="checkbox" class="switch" name="<?= escape_html($name) ?>" <?= $checked ? 'checked' : '' ?>>
        <?= bilingual('مفعّلة', 'On', 'span', 'switch-on') ?><?= bilingual('مطفأة', 'Off', 'span', 'switch-off') ?>
      </span>
    </label>
    <?php
}

/** Item photo (served by photo.php with a permission check), or a gold placeholder. */
function render_item_thumbnail(array $item, int $size = 44): void
{
    ?>
    <div class="item-thumb" style="width: <?= $size ?>px; height: <?= $size ?>px">
      <?php if ($item['photo_path'] !== null): ?>
        <img src="/photo.php?item=<?= (int) $item['id'] ?>" alt="" loading="lazy" width="<?= $size ?>" height="<?= $size ?>">
      <?php else: ?>
        <?= icon('package') ?>
      <?php endif; ?>
    </div>
    <?php
}

/**
 * A dashboard stat card: icon, label, main value and an optional hint line.
 * $value_html and $hint_html are HTML built by the caller (already escaped).
 * $tone: '' | 'success' | 'warning' | 'danger' colours the hint line.
 */
function render_stat_card(string $icon_name, string $label_ar, string $label_en, string $value_html,
                          string $hint_html = '', string $tone = '', string $id = ''): void
{
    $id_attribute = $id === '' ? '' : ' id="' . escape_html($id) . '"';
    ?>
    <div class="panel stat-card"<?= $id_attribute ?>>
      <div class="stat-card-icon" aria-hidden="true"><?= icon($icon_name) ?></div>
      <div class="stat-card-body">
        <?= bilingual($label_ar, $label_en, 'div', 'stat-label') ?>
        <div class="stat-card-value num"><?= $value_html ?></div>
        <?php if ($hint_html !== ''): ?>
          <div class="stat-card-hint<?= $tone === '' ? '' : ' stat-card-hint-' . escape_html($tone) ?>"><?= $hint_html ?></div>
        <?php endif; ?>
      </div>
    </div>
    <?php
}

/** A date and time (Bahrain time) as YYYY-MM-DD HH:MM, left-to-right even inside Arabic text. */
function format_date_time(?string $time): string
{
    if ($time === null) {
        return '—';
    }
    $moment = (new DateTimeImmutable($time))->setTimezone(new DateTimeZone('Asia/Bahrain'));
    return '<span class="ltr num">' . $moment->format('Y-m-d H:i') . '</span>';
}

/** Dates are shown as YYYY-MM-DD, left-to-right even inside Arabic text. */
function format_date(?string $date): string
{
    return $date === null ? '—' : '<span class="ltr num">' . escape_html(substr($date, 0, 10)) . '</span>';
}

/** Text that stays left-to-right inside Arabic text: CR numbers, ticket numbers, dates (see .isolate-ltr). */
function ltr_text(string $text): string
{
    return '<bdi class="isolate-ltr">' . escape_html($text) . '</bdi>';
}

/** Basis points as a percentage, e.g. 750 -> "7.5%". */
function format_percent(int $basis_points): string
{
    $text = rtrim(rtrim(number_format($basis_points / 100, 2, '.', ''), '0'), '.');
    return '<span class="ltr num">' . $text . '%</span>';
}
