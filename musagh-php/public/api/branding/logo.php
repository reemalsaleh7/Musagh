<?php
/*
 * Upload, replace or remove a logo (shop manager only).
 * POST multipart: target = shop | branch, branch_id (for a branch), action = upload | remove | trim_check | trim,
 *   logo = the file (upload only).
 *   trim_check: read-only; answers {trim: null} or {trim: {box, width, height}} when the stored logo has empty margins.
 *   trim: removes those margins (the box is computed again on the server; artwork and coloured backgrounds are kept).
 *   shop   needs the "settings" capability (the manager);
 *   branch needs "manage_branches" (the manager) and the branch must belong to the manager's own shop.
 * Errors (422): LOGO_TOO_LARGE (over 10 MB), LOGO_TYPE, LOGO_PIXELS (too many pixels to process safely), LOGO_DIMENSIONS
 *   (under 32 px or wider/taller than 10:1), LOGO_COMPRESS, LOGO_PROCESSING_UNAVAILABLE, FILE_MISSING; NOT_FOUND (404);
 *   FORBIDDEN (403). On any error the current logo (and theme) stay as they are.
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/branding.php';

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
$action = in_array($_POST['action'] ?? '', ['remove', 'trim_check', 'trim', 'bg_check', 'bg_preview', 'bg_remove', 'bg_restore'], true) ? $_POST['action'] : 'upload';
$stored = null;

if (in_array($action, ['bg_check', 'bg_preview', 'bg_remove', 'bg_restore'], true)) {
    // Background removal (src/logo_background.php): only the logo set on this shop / branch itself.
    //   bg_check: read only -> {background: {state, color, tolerance}, can_restore, palette}
    //   bg_preview: read only -> {preview: data URL, removed} for color (#rrggbb) and tolerance; nothing is saved
    //   bg_remove: saves the transparent version as a NEW file; the original file is kept for bg_restore
    //   bg_restore: the kept original becomes the logo again (the processed file is deleted)
    // The theme is never changed here.
    $id = $target === 'shop' ? (int) $account['shop_id'] : (int) $branch_id;
    $own = read_logo_for_account($account, $target, $id);
    if ($own === null) {
        send_json(['error' => 'NOT_FOUND'], 404);
    }
    $meta = read_logo_meta($own['file_name']);
    if ($action === 'bg_restore') {
        $original = $meta['original'] ?? null;
        if ($original === null || read_logo_file($original, $target) === null) {
            send_json(['error' => 'NOTHING_TO_RESTORE'], 422);
        }
        if (!isset(read_logo_meta($original)['palette']) && isset($meta['palette'])) {
            write_logo_meta($original, ['palette' => $meta['palette']]);
        }
        $result = save_logo($account, $target, $branch_id, $original);   // deletes the processed file, keeps the original
        if (isset($result['error'])) {
            send_json(['error' => $result['error']], 404);
        }
        $logo = resolve_logo((int) $account['shop_id'], $target === 'branch' ? $branch_id : null);
        send_json(['saved' => true, 'logo' => $logo, 'image' => $logo['size'] ?? null]);
    }
    $image = logo_decode($own['bytes']);
    if ($image === null) {
        send_json(['error' => 'LOGO_PROCESSING_UNAVAILABLE'], 422);
    }
    $check = logo_background_check($image);
    if ($action === 'bg_check') {
        imagedestroy($image);
        send_json(['background' => $check, 'can_restore' => isset($meta['original']), 'palette' => $meta['palette'] ?? []]);
    }
    $color_text = (string) ($_POST['color'] ?? '');
    $color = preg_match('/^#[0-9a-fA-F]{6}$/', $color_text) === 1 ? hexdec(substr($color_text, 1)) : ($check['color'] !== null ? hexdec(substr($check['color'], 1)) : null);
    $tolerance = ctype_digit((string) ($_POST['tolerance'] ?? '')) ? (int) $_POST['tolerance'] : LOGO_BG_DEFAULT_TOLERANCE;
    if ($color === null) {
        imagedestroy($image);
        send_json(['error' => 'NOTHING_TO_REMOVE'], 422);   // Already transparent around the logo
    }
    $work = $action === 'bg_preview' ? logo_preview_copy($image) : $image;
    $removed = logo_remove_background($work, (int) $color, $tolerance);
    if (isset($removed['error'])) {
        send_json(['error' => $removed['error']], 422);   // The logo stays as it is
    }
    if ($action === 'bg_preview') {
        send_json(['preview' => logo_preview_data_url($removed['image']), 'removed' => $removed['removed']]);
    }
    $encoded = logo_encode_best($removed['image'], 'image/png', true);
    if (isset($encoded['error'])) {
        send_json(['error' => $encoded['error']], 422);
    }
    $file_name = write_logo_file($target, $id, $encoded['bytes'], $encoded['ext']);
    if ($file_name === null) {
        send_json(['error' => 'SERVER_ERROR'], 500);
    }
    // The very first upload stays the original (removing again starts from the processed file, the original is kept)
    $original = $meta['original'] ?? $own['file_name'];
    write_logo_meta($file_name, ['palette' => $meta['palette'] ?? [], 'original' => $original]);
    $result = save_logo($account, $target, $branch_id, $file_name, true);
    if (isset($result['error'])) {
        delete_logo_file($file_name, $target, $original);
        send_json(['error' => $result['error']], 404);
    }
    if (isset($meta['original'])) {   // a previous processed version is replaced: delete it, never the original
        @unlink(get_logo_folder() . '/' . $own['file_name']);
        @unlink(get_logo_folder() . '/' . $own['file_name'] . '.json');
    }
    $logo = resolve_logo((int) $account['shop_id'], $target === 'branch' ? $branch_id : null);
    send_json(['saved' => true, 'removed' => $removed['removed'], 'logo' => $logo, 'image' => ['width' => $encoded['width'], 'height' => $encoded['height']]]);
}

if ($action === 'trim_check' || $action === 'trim') {
    // Only the logo set on this shop / branch itself (a branch without its own logo has nothing to trim here)
    $own = read_logo_for_account($account, $target, $target === 'shop' ? (int) $account['shop_id'] : (int) $branch_id);
    if ($own === null) {
        send_json(['error' => 'NOT_FOUND'], 404);
    }
    if ($action === 'trim_check') {
        send_json(['trim' => logo_trim_check($own['bytes'])]);
    }
    $trimmed = logo_trim($own['bytes'], $own['type']);
    if (isset($trimmed['error'])) {
        send_json(['error' => $trimmed['error']], 422);   // The current logo stays as it is
    }
    $file_name = write_logo_file($target, $target === 'shop' ? (int) $account['shop_id'] : (int) $branch_id, $trimmed['bytes'], $trimmed['ext']);
    if ($file_name === null) {
        send_json(['error' => 'SERVER_ERROR'], 500);
    }
    write_logo_meta($file_name, read_logo_meta($own['file_name']));   // same palette (and kept original, if any)
    $result = save_logo($account, $target, $branch_id, $file_name);
    if (isset($result['error'])) {
        delete_logo_file($file_name, $target);
    }
    $stored = ['image' => ['width' => $trimmed['width'], 'height' => $trimmed['height'], 'trimmed' => true]];
} elseif ($action === 'remove') {
    $result = save_logo($account, $target, $branch_id, null);
} else {
    // The file name uses the shop or branch id; the branch is checked again (same shop) inside save_logo
    $stored = store_logo_file($_FILES['logo'] ?? ['error' => UPLOAD_ERR_NO_FILE, 'size' => 0, 'tmp_name' => ''], $target,
        $target === 'shop' ? (int) $account['shop_id'] : (int) $branch_id);
    if (isset($stored['error'])) {
        send_json(['error' => $stored['error']], $stored['error'] === 'SERVER_ERROR' ? 500 : 422);
    }
    $result = save_logo($account, $target, $branch_id, $stored['file_name']);
    if (isset($result['error'])) {
        delete_logo_file($stored['file_name'], $target);   // Not attached to anything: never kept
    }
}
if (isset($result['error'])) {
    send_json(['error' => $result['error']], 404);
}
$image = $stored['image'] ?? null;
$logo = $target === 'shop' ? resolve_logo((int) $account['shop_id'], null) : resolve_logo((int) $account['shop_id'], $branch_id);
send_json(['saved' => true, 'logo' => $logo === null ? null : ['kind' => $logo['kind'], 'url' => $logo['url']], 'image' => $image]);
