<?php
/*
 * Logo edits (shop and branch logos): the ORIGINAL upload is always kept; what is shown is built from it.
 *
 *   original --crop--> --background removal (optional)--> shown logo file
 *   + a display size (scale, %) that only changes how large the logo appears in the app (never the file).
 *
 * The edits live in the shown file's sidecar (<logo>.json, src/branding.php read_logo_meta / write_logo_meta):
 *   original  file name of the kept original (absent when the shown file IS the original: no crop, no removal)
 *   source    the file edits start from when it is not the original: a logo whose background was removed before
 *             these edits existed (its removal settings are unknown, so that version itself is kept and cropped)
 *   crop      ['x', 'y', 'w', 'h'] as fractions (0..1) of the original's width / height, or absent (whole picture)
 *   bg        ['color' => 0xRRGGBB, 'tolerance' => n] when the background was removed, or absent
 *   scale     display size in % (LOGO_SCALE_MIN..LOGO_SCALE_MAX, 100 = the standard size)
 *   palette   the original's colours (colour suggestions)
 * Every change starts again from the original, so crop, removal and size can each be changed or undone at any time,
 * and nothing is ever stretched: crops and resizes keep the proportions (one scale factor for both sides).
 */

require_once __DIR__ . '/branding.php';

const LOGO_SCALE_MIN = 60;
const LOGO_SCALE_MAX = 140;

/** The edits of a shown logo, normalised: ['original' => name, 'crop' => ?array, 'bg' => ?array, 'scale' => int, 'palette' => array]. */
function logo_edit_state(string $file_name): array
{
    $meta = read_logo_meta($file_name);
    $crop = $meta['crop'] ?? null;
    $bg = $meta['bg'] ?? null;
    $original = is_string($meta['original'] ?? null) ? $meta['original'] : $file_name;
    // Older processed logo (background removed before crop / size existed): keep building from that version
    $legacy = $original !== $file_name && !isset($meta['crop']) && !isset($meta['bg']) && !isset($meta['source']);
    return [
        'original' => $original,
        'source'   => is_string($meta['source'] ?? null) ? $meta['source'] : ($legacy ? $file_name : $original),
        'crop'     => is_array($crop) && logo_crop_valid($crop) ? array_map('floatval', $crop) : null,
        'bg'       => is_array($bg) && isset($bg['color'], $bg['tolerance']) ? ['color' => (int) $bg['color'], 'tolerance' => (int) $bg['tolerance']] : null,
        'scale'    => logo_scale_value($meta['scale'] ?? 100),
        'palette'  => is_array($meta['palette'] ?? null) ? $meta['palette'] : [],
    ];
}

function logo_scale_value(mixed $value): int
{
    $n = is_numeric($value) ? (int) round((float) $value) : 100;
    return max(LOGO_SCALE_MIN, min(LOGO_SCALE_MAX, $n));
}

/** A crop as fractions of the picture: inside it, not empty. */
function logo_crop_valid(array $crop): bool
{
    foreach (['x', 'y', 'w', 'h'] as $key) {
        if (!isset($crop[$key]) || !is_numeric($crop[$key]) || !is_finite((float) $crop[$key])) {
            return false;
        }
    }
    [$x, $y, $w, $h] = [(float) $crop['x'], (float) $crop['y'], (float) $crop['w'], (float) $crop['h']];
    return $x >= 0 && $y >= 0 && $w > 0 && $h > 0 && $x + $w <= 1.000001 && $y + $h <= 1.000001;
}

/** The crop sent by the editor (crop_x, crop_y, crop_w, crop_h as fractions), null = the whole picture, false = invalid. */
function logo_crop_from_request(array $post): array|null|false
{
    if (!isset($post['crop_x'], $post['crop_y'], $post['crop_w'], $post['crop_h'])) {
        return null;
    }
    $crop = ['x' => $post['crop_x'], 'y' => $post['crop_y'], 'w' => $post['crop_w'], 'h' => $post['crop_h']];
    if (!logo_crop_valid($crop)) {
        return false;
    }
    $crop = array_map(fn ($v) => round((float) $v, 6), $crop);
    // The whole picture (within half a percent) is no crop at all
    return $crop['x'] < 0.005 && $crop['y'] < 0.005 && $crop['w'] > 0.995 && $crop['h'] > 0.995 ? null : $crop;
}

/** Pixel box of a fraction crop on a $w x $h picture (at least 1 px, inside the picture). */
function logo_crop_box(array $crop, int $w, int $h): array
{
    $x = max(0, min($w - 1, (int) floor($crop['x'] * $w)));
    $y = max(0, min($h - 1, (int) floor($crop['y'] * $h)));
    $cw = max(1, min($w - $x, (int) round($crop['w'] * $w)));
    $ch = max(1, min($h - $y, (int) round($crop['h'] * $h)));
    return ['x' => $x, 'y' => $y, 'width' => $cw, 'height' => $ch];
}

/** A cropped copy (transparency kept, nothing scaled). Returns the new image or ['error' => code]. */
function logo_apply_crop(GdImage $image, ?array $crop): GdImage|array
{
    if ($crop === null) {
        return $image;
    }
    $box = logo_crop_box($crop, imagesx($image), imagesy($image));
    if ($box['width'] < LOGO_MIN_SIDE || $box['height'] < LOGO_MIN_SIDE
        || max($box['width'], $box['height']) / min($box['width'], $box['height']) > LOGO_MAX_RATIO) {
        return ['error' => 'LOGO_DIMENSIONS'];
    }
    $out = imagecreatetruecolor($box['width'], $box['height']);
    imagealphablending($out, false);
    imagesavealpha($out, true);
    imagefilledrectangle($out, 0, 0, $box['width'] - 1, $box['height'] - 1, imagecolorallocatealpha($out, 0, 0, 0, 127));
    imagecopy($out, $image, 0, 0, $box['x'], $box['y'], $box['width'], $box['height']);
    return $out;
}

/** The original's picture with the crop applied (the background is NOT removed here). GdImage or ['error' => code]. */
function logo_build_cropped(string $original_bytes, ?array $crop): GdImage|array
{
    $image = logo_decode($original_bytes);
    if ($image === null) {
        return ['error' => 'LOGO_PROCESSING_UNAVAILABLE'];
    }
    $cropped = logo_apply_crop($image, $crop);
    if ($cropped !== $image) {
        imagedestroy($image);
    }
    return $cropped;
}

/**
 * Builds and stores the shown logo from the original with these edits, and makes it the logo of the shop / branch.
 * No crop and no removal: the original itself is shown (no extra file). The previous shown file is deleted, never the original.
 * Returns ['saved' => true, 'image' => ['width', 'height']] or ['error' => code]; on an error the current logo stays.
 */
function logo_save_edits(array $account, string $kind, ?int $branch_id, string $current_file, array $state): array
{
    $id = $kind === 'shop' ? (int) $account['shop_id'] : (int) $branch_id;
    $previous_source = logo_edit_state($current_file)['source'];
    $source = read_logo_file($state['source'], $kind);
    if ($source === null || read_logo_file($state['original'], $kind) === null) {
        return ['error' => 'NOT_FOUND'];
    }
    $plain = $state['crop'] === null && $state['bg'] === null;
    if ($plain && $state['source'] !== $state['original']) {
        // An older processed version without crop: it stays the shown file, only its display size changes
        $meta = read_logo_meta($state['source']);
        write_logo_meta($state['source'], ['scale' => $state['scale']] + $meta);
        $file_name = $state['source'];
        $size = logo_file_size($file_name) ?? ['width' => 0, 'height' => 0];
    } elseif ($plain) {
        $file_name = $state['original'];
        write_logo_meta($file_name, ['palette' => $state['palette'], 'scale' => $state['scale']]);
        $size = logo_file_size($file_name) ?? ['width' => 0, 'height' => 0];
    } else {
        $built = logo_build_cropped($source['bytes'], $state['crop']);
        if (is_array($built)) {
            return $built;
        }
        if ($state['bg'] !== null) {
            $removed = logo_remove_background($built, $state['bg']['color'], $state['bg']['tolerance']);
            if (isset($removed['error'])) {
                imagedestroy($built);
                return $removed;
            }
        }
        $alpha = $state['bg'] !== null || $source['type'] !== 'image/jpeg';
        $encoded = logo_encode_best($built, $alpha ? 'image/png' : $source['type'], $alpha);
        if (isset($encoded['error'])) {
            return $encoded;
        }
        $file_name = write_logo_file($kind, $id, $encoded['bytes'], $encoded['ext']);
        if ($file_name === null) {
            return ['error' => 'SERVER_ERROR'];
        }
        write_logo_meta($file_name, array_filter(['palette' => $state['palette'], 'original' => $state['original'],
            'source' => $state['source'] !== $state['original'] ? $state['source'] : null,
            'crop' => $state['crop'], 'bg' => $state['bg'], 'scale' => $state['scale']], fn ($v) => $v !== null));
        $size = ['width' => $encoded['width'], 'height' => $encoded['height']];
    }
    if ($file_name === $current_file) {
        return ['saved' => true, 'image' => $size];   // only the display size changed (sidecar updated above)
    }
    $result = save_logo($account, $kind, $branch_id, $file_name, true);   // keep the original; the old shown file goes below
    if (isset($result['error'])) {
        if (!$plain) {
            @unlink(get_logo_folder() . '/' . $file_name);
            @unlink(get_logo_folder() . '/' . $file_name . '.json');
        }
        return $result;
    }
    if ($current_file !== $state['original'] && $current_file !== $state['source']) {   // the previous edited file: never the original or the source
        @unlink(get_logo_folder() . '/' . $current_file);
        @unlink(get_logo_folder() . '/' . $current_file . '.json');
    }
    // An older processed source that nothing uses any more (its removal was undone): deleted too, never the original
    if ($previous_source !== $state['original'] && $previous_source !== $state['source'] && $previous_source !== $file_name
        && $previous_source !== $current_file && is_logo_file_name($previous_source, $kind)) {
        @unlink(get_logo_folder() . '/' . $previous_source);
        @unlink(get_logo_folder() . '/' . $previous_source . '.json');
    }
    return ['saved' => true, 'image' => $size];
}
