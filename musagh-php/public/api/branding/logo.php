<?php
/*
 * Shop and branch logos (shop manager only). The ORIGINAL upload is always kept; the shown logo is built from it
 * (src/logo_edit.php: original -> crop -> background removal) and has a display size. Every edit can be changed or undone.
 *
 * POST multipart: target = shop | branch, branch_id (for a branch), action = one of:
 *   upload           logo = the file; optional crop_x, crop_y, crop_w, crop_h (fractions of the picture) and scale (%)
 *                    from the editor. The original is stored as uploaded (checked and re-drawn), then the crop is applied.
 *   edit             crop_* (absent = the whole picture) and scale for the current logo; a removed background is kept
 *                    (removed again on the new crop).
 *   edit_info        read only: {original_url, crop, scale, background_removed, edited}
 *   restore_original the original becomes the shown logo again (no crop, no removal; the display size stays)
 *   remove           no logo (a branch falls back to the shop logo)
 *   trim_check/trim  empty margins around the shown logo: offered, then applied as a crop of the original
 *   bg_check         read only: {background: {state, color, tolerance, share, spread}, removed, palette}
 *   bg_preview       read only: {preview, removed} for color (#rrggbb) and tolerance; nothing is saved
 *   bg_remove        saves the version without background (a separate file; the original is kept)
 *   bg_restore       undoes the background removal (the crop stays)
 *   A background that is not one solid colour (gradient, photo) is refused for preview and removal (BACKGROUND_COMPLEX):
 *   a distorted result is never offered; a transparent PNG (or an SVG, converted to PNG by the editor) is the better upload.
 *   shop needs "settings" (the manager); branch needs "manage_branches" and the branch must belong to the manager's shop.
 * Errors (422): LOGO_TOO_LARGE, LOGO_TYPE, LOGO_PIXELS, LOGO_DIMENSIONS, LOGO_COMPRESS, LOGO_PROCESSING_UNAVAILABLE,
 *   FILE_MISSING, LOGO_CROP, BACKGROUND_COMPLEX, NOTHING_TO_REMOVE, BACKGROUND_WOULD_DAMAGE, NOTHING_TO_TRIM,
 *   NOTHING_TO_RESTORE; NOT_FOUND (404); FORBIDDEN (403). On any error the current logo stays as it is.
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/branding.php';
require_once __DIR__ . '/../../../src/logo_edit.php';

require_post_method();
$target = ($_POST['target'] ?? '') === 'branch' ? 'branch' : 'shop';
$account = require_capability_api($target === 'shop' ? 'settings' : 'manage_branches');
require_valid_csrf_token();
if (!branding_schema_ready()) {
    send_json(['error' => 'SERVICE_UNAVAILABLE'], 503);   // Migration 010 not applied yet
}
if ($account['role'] !== 'manager' || $account['shop_id'] === null) {
    send_json(['error' => 'FORBIDDEN'], 403);
}
$branch_id = null;
if ($target === 'branch') {
    $raw = (string) ($_POST['branch_id'] ?? '');
    $branch_id = ctype_digit($raw) && strlen($raw) <= 18 ? (int) $raw : 0;
    if ($branch_id < 1) {
        send_json(['error' => 'NOT_FOUND'], 404);
    }
}
$id = $target === 'shop' ? (int) $account['shop_id'] : (int) $branch_id;
$actions = ['upload', 'edit', 'edit_info', 'restore_original', 'remove', 'trim_check', 'trim', 'bg_check', 'bg_preview', 'bg_remove', 'bg_restore'];
$action = in_array($_POST['action'] ?? '', $actions, true) ? $_POST['action'] : 'upload';

/** The answer after a change: the shown logo (url, size, display size) and the stored image size. */
function logo_answer(array $account, string $target, ?int $branch_id, array $extra = []): never
{
    $logo = resolve_logo((int) $account['shop_id'], $target === 'branch' ? $branch_id : null);
    send_json(['saved' => true, 'logo' => $logo === null ? null : ['kind' => $logo['kind'], 'url' => $logo['url'], 'scale' => $logo['scale'] ?? 100]] + $extra);
}

/** Saves edits, or answers the error (the current logo stays). */
function logo_save_or_fail(array $account, string $target, ?int $branch_id, string $current, array $state, array $extra = []): never
{
    $result = logo_save_edits($account, $target, $branch_id, $current, $state);
    if (isset($result['error'])) {
        send_json(['error' => $result['error']], $result['error'] === 'NOT_FOUND' ? 404 : ($result['error'] === 'SERVER_ERROR' ? 500 : 422));
    }
    logo_answer($account, $target, $branch_id, $extra + ['image' => $result['image']]);
}

/* ---------- Upload (from the editor: original + crop + display size) ---------- */
if ($action === 'upload') {
    $crop = logo_crop_from_request($_POST);
    if ($crop === false) {
        send_json(['error' => 'LOGO_CROP'], 422);
    }
    $stored = store_logo_file($_FILES['logo'] ?? ['error' => UPLOAD_ERR_NO_FILE, 'size' => 0, 'tmp_name' => ''], $target, $id);
    if (isset($stored['error'])) {
        send_json(['error' => $stored['error']], $stored['error'] === 'SERVER_ERROR' ? 500 : 422);
    }
    $result = save_logo($account, $target, $branch_id, $stored['file_name']);   // the previous logo (and its files) go
    if (isset($result['error'])) {
        delete_logo_file($stored['file_name'], $target);   // Not attached to anything: never kept
        send_json(['error' => $result['error']], 404);
    }
    $state = logo_edit_state($stored['file_name']);
    $state['crop'] = $crop;
    $state['scale'] = logo_scale_value($_POST['scale'] ?? 100);
    if ($crop === null && $state['scale'] === 100) {
        logo_answer($account, $target, $branch_id, ['image' => $stored['image']]);
    }
    $result = logo_save_edits($account, $target, $branch_id, $stored['file_name'], $state);
    if (isset($result['error'])) {
        // The original is saved; only the crop could not be applied (e.g. too small): say so, the logo is the original
        logo_answer($account, $target, $branch_id, ['image' => $stored['image'], 'crop_error' => $result['error']]);
    }
    logo_answer($account, $target, $branch_id, ['image' => $result['image'] + ['original_width' => $stored['image']['original_width'],
        'original_height' => $stored['image']['original_height'], 'resized' => $stored['image']['resized']]]);
}

if ($action === 'remove') {
    $result = save_logo($account, $target, $branch_id, null);
    if (isset($result['error'])) {
        send_json(['error' => $result['error']], 404);
    }
    logo_answer($account, $target, $branch_id);
}

/* ---------- Everything else works on the logo set on this shop / branch itself ---------- */
$own = read_logo_for_account($account, $target, $id);
if ($own === null) {
    send_json(['error' => 'NOT_FOUND'], 404);
}
$current = $own['file_name'];
$state = logo_edit_state($current);

if ($action === 'edit_info') {
    $param = $target === 'shop' ? 'shop' : 'branch';
    send_json(['original_url' => '/logo.php?' . $param . '=' . $id . '&original=1&v=' . substr(md5($state['original']), 0, 8),
        'crop' => $state['crop'], 'scale' => $state['scale'], 'background_removed' => $state['bg'] !== null || $state['source'] !== $state['original'],
        'edited' => $current !== $state['original']]);
}

if ($action === 'edit') {
    $crop = logo_crop_from_request($_POST);
    if ($crop === false) {
        send_json(['error' => 'LOGO_CROP'], 422);
    }
    $state['crop'] = $crop;
    $state['scale'] = logo_scale_value($_POST['scale'] ?? $state['scale']);
    logo_save_or_fail($account, $target, $branch_id, $current, $state);
}

if ($action === 'restore_original') {
    if ($current === $state['original']) {
        send_json(['error' => 'NOTHING_TO_RESTORE'], 422);
    }
    $state = ['crop' => null, 'bg' => null, 'source' => $state['original']] + $state;
    logo_save_or_fail($account, $target, $branch_id, $current, $state);
}

if ($action === 'trim_check' || $action === 'trim') {
    // Margins of the SHOWN logo, applied as a crop of the source (so the original stays untouched)
    $box = logo_trim_check($own['bytes']);
    if ($action === 'trim_check') {
        send_json(['trim' => $box]);
    }
    if ($box === null) {
        send_json(['error' => 'NOTHING_TO_TRIM'], 422);
    }
    $base = $state['crop'] ?? ['x' => 0.0, 'y' => 0.0, 'w' => 1.0, 'h' => 1.0];
    $state['crop'] = [
        'x' => $base['x'] + $base['w'] * $box['box']['x'] / $box['width'],
        'y' => $base['y'] + $base['h'] * $box['box']['y'] / $box['height'],
        'w' => $base['w'] * $box['box']['width'] / $box['width'],
        'h' => $base['h'] * $box['box']['height'] / $box['height'],
    ];
    logo_save_or_fail($account, $target, $branch_id, $current, $state, ['trimmed' => true]);
}

if ($action === 'bg_restore') {
    if ($state['bg'] === null && $state['source'] === $state['original']) {
        send_json(['error' => 'NOTHING_TO_RESTORE'], 422);
    }
    // An older processed version (unknown settings) is undone by going back to the original, keeping the crop
    $state = ['bg' => null, 'source' => $state['original']] + $state;
    logo_save_or_fail($account, $target, $branch_id, $current, $state);
}

/* ---------- Background: checked and previewed on the original with the crop (before any removal) ---------- */
$source = read_logo_file($state['source'], $target);
$image = $source === null ? null : logo_build_cropped($source['bytes'], $state['crop']);
if (!$image instanceof GdImage) {
    send_json(['error' => is_array($image) ? $image['error'] : 'NOT_FOUND'], is_array($image) ? 422 : 404);
}
$check = logo_background_check($image);
if ($action === 'bg_check') {
    imagedestroy($image);
    send_json(['background' => $check, 'removed' => $state['bg'] !== null || $state['source'] !== $state['original'], 'palette' => $state['palette']]);
}
if ($check['state'] === 'transparent') {
    imagedestroy($image);
    send_json(['error' => 'NOTHING_TO_REMOVE'], 422);   // Already transparent around the logo
}
if ($check['state'] === 'complex') {
    imagedestroy($image);
    send_json(['error' => 'BACKGROUND_COMPLEX'], 422);   // never offer a distorted result
}
$color_text = (string) ($_POST['color'] ?? '');
$color = preg_match('/^#[0-9a-fA-F]{6}$/', $color_text) === 1 ? (int) hexdec(substr($color_text, 1)) : (int) hexdec(substr($check['color'], 1));
$tolerance = ctype_digit((string) ($_POST['tolerance'] ?? '')) ? max(1, min(LOGO_BG_MAX_TOLERANCE, (int) $_POST['tolerance'])) : LOGO_BG_DEFAULT_TOLERANCE;
if ($action === 'bg_preview') {
    $work = logo_preview_copy($image);
    $removed = logo_remove_background($work, $color, $tolerance);
    if (isset($removed['error'])) {
        send_json(['error' => $removed['error']], 422);   // The logo stays as it is
    }
    send_json(['preview' => logo_preview_data_url($removed['image']), 'removed' => $removed['removed']]);
}
// bg_remove: a separate file built from the original (+ crop); the original is kept and the removal can be undone
imagedestroy($image);
$state['bg'] = ['color' => $color, 'tolerance' => $tolerance];
logo_save_or_fail($account, $target, $branch_id, $current, $state);
