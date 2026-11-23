<?php
/*
 * Server-side processing of an uploaded logo (the authoritative check; the browser check is only a quick hint).
 *
 * - Accepted: PNG, JPEG or WebP (by real content, never by name), at most LOGO_MAX_UPLOAD_BYTES.
 * - The size in the file header is checked BEFORE the picture is decoded: at most LOGO_MAX_PIXELS pixels and
 *   LOGO_MAX_DECODE_SIDE per side, so a small file claiming a huge picture never fills the memory.
 * - The picture is always re-drawn by GD (nothing of the original file is kept: no metadata, no hidden data).
 *   Larger than LOGO_MAX_SIDE x LOGO_MAX_SIDE: scaled down proportionally (never stretched, never cropped).
 *   A JPEG taken sideways by a phone is turned upright (EXIF orientation).
 * - Transparency is kept (PNG or WebP output). The stored file is under LOGO_MAX_STORED_BYTES: lossless first
 *   (PNG / lossless WebP), then high-quality WebP / JPEG, and only as a last resort a slightly smaller picture.
 * - Without the GD extension: a logo that already fits (size, pixels) is kept with its metadata cut out (as before);
 *   anything larger is refused with LOGO_PROCESSING_UNAVAILABLE.
 * Returns ['bytes', 'ext', 'width', 'height', 'original_width', 'original_height', 'resized'] or ['error' => code].
 */

require_once __DIR__ . '/image_metadata.php';

const LOGO_MAX_UPLOAD_BYTES = 10 * 1024 * 1024;   // 10 MB uploaded
const LOGO_MAX_STORED_BYTES = 1024 * 1024;        // 1 MB stored
const LOGO_MAX_PIXELS = 30_000_000;               // decoded pixels (about 120 MB of memory while drawing)
const LOGO_MAX_DECODE_SIDE = 12000;               // pixels per side before decoding
const LOGO_MIN_SIDE = 32;                         // pixels
const LOGO_MAX_SIDE = 2000;                       // pixels per side after processing
const LOGO_MAX_RATIO = 10;                        // width / height (or the reverse) at most 10:1
const LOGO_TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

function logo_processing_available(): bool
{
    return function_exists('imagecreatetruecolor') && function_exists('imagewebp') && function_exists('imagecreatefromwebp');
}

/** $path: the uploaded temporary file; $type: its real type (finfo). */
function process_logo_image(string $path, string $type): array
{
    $size = @getimagesize($path);
    if (!isset(LOGO_TYPES[$type]) || $size === false || ($size['mime'] ?? '') !== $type) {
        return ['error' => 'LOGO_TYPE'];
    }
    [$width, $height] = $size;
    if ($width < 1 || $height < 1 || $width > LOGO_MAX_DECODE_SIDE || $height > LOGO_MAX_DECODE_SIDE || $width * $height > LOGO_MAX_PIXELS) {
        return ['error' => 'LOGO_PIXELS'];
    }
    if ($width < LOGO_MIN_SIDE || $height < LOGO_MIN_SIDE || max($width, $height) / min($width, $height) > LOGO_MAX_RATIO) {
        return ['error' => 'LOGO_DIMENSIONS'];
    }
    if (!logo_processing_available()) {
        return keep_logo_without_processing($path, $type, $width, $height);
    }
    // Enough memory for the decoded picture, its scaled copy and the encoders
    $limit = logo_memory_bytes((string) ini_get('memory_limit'));
    $need = memory_get_usage() + $width * $height * 5 + LOGO_MAX_SIDE * LOGO_MAX_SIDE * 10 + 64 * 1024 * 1024;
    if ($limit !== -1 && $limit < $need) {
        ini_set('memory_limit', (string) $need);
    }
    @set_time_limit(60);

    $source = match ($type) {
        'image/png' => @imagecreatefrompng($path),
        'image/jpeg' => @imagecreatefromjpeg($path),
        'image/webp' => @imagecreatefromwebp($path),
    };
    if (!$source instanceof GdImage || imagesx($source) !== $width || imagesy($source) !== $height) {
        return ['error' => 'LOGO_TYPE'];   // Damaged, truncated or animated picture
    }
    $alpha = $type !== 'image/jpeg' && logo_file_may_have_alpha($path, $type);
    $orientation = $type === 'image/jpeg' ? logo_jpeg_orientation($path) : 1;

    // Proportional fit inside LOGO_MAX_SIDE x LOGO_MAX_SIDE (the box is square, so rotation does not change it)
    $scale = min(1, LOGO_MAX_SIDE / max($width, $height));
    $image = logo_redraw($source, $width, $height, $scale);
    imagedestroy($source);
    if ($image === null) {
        return ['error' => 'SERVER_ERROR'];
    }
    $image = logo_apply_orientation($image, $orientation);

    $stored = logo_encode_best($image, $type, $alpha);
    if (isset($stored['error'])) {
        return $stored;
    }
    return $stored + ['original_width' => $width, 'original_height' => $height, 'resized' => $scale < 1 || $stored['shrunk']];
}

/**
 * Encodes $image (destroyed afterwards) under LOGO_MAX_STORED_BYTES, best quality first.
 * Returns ['bytes', 'ext', 'width', 'height', 'shrunk'] or ['error' => code].
 */
function logo_encode_best(GdImage $image, string $type, bool $alpha): array
{
    // Lossless results far over the limit will not fit at a lower quality or a slightly smaller size either: skip them
    // (keeps noisy, photo-like pictures fast). A lossy result far over the limit goes straight to a smaller size.
    $lossless_hopeless = false;
    $shrunk = false;
    for ($round = 0; $round < 5; $round++) {
        $smallest = PHP_INT_MAX;
        foreach (logo_encodings($type, $alpha) as [$format, $quality]) {
            $lossless = $format === 'png' || $quality === 'lossless';
            if ($lossless && $lossless_hopeless) {
                continue;
            }
            $bytes = logo_encode($image, $format, $quality);
            $length = $bytes === null ? PHP_INT_MAX : strlen($bytes);
            $smallest = min($smallest, $length);
            if ($length > 2 * LOGO_MAX_STORED_BYTES) {
                if ($lossless) {
                    $lossless_hopeless = true;
                    continue;
                }
                if ($length !== PHP_INT_MAX && $length > 3 * LOGO_MAX_STORED_BYTES) {
                    break;
                }
            }
            if ($bytes !== null && $length <= LOGO_MAX_STORED_BYTES) {
                $check = @getimagesizefromstring($bytes);
                if ($check === false || ($check['mime'] ?? '') !== array_search($format, LOGO_TYPES, true)) {
                    continue;
                }
                imagedestroy($image);
                return ['bytes' => $bytes, 'ext' => $format, 'width' => $check[0], 'height' => $check[1], 'shrunk' => $shrunk];
            }
        }
        // Last resort: a smaller picture (still proportional), sized from how far over the limit it was,
        // never below a useful size
        $factor = $smallest === PHP_INT_MAX ? 0.8 : max(0.5, min(0.9, sqrt(LOGO_MAX_STORED_BYTES / $smallest) * 0.95));
        $w = imagesx($image);
        $h = imagesy($image);
        if (min($w, $h) * $factor < LOGO_MIN_SIDE || max($w, $h) * $factor < 256) {
            break;
        }
        $smaller = logo_redraw($image, $w, $h, $factor);
        imagedestroy($image);
        $shrunk = true;
        if ($smaller === null) {
            return ['error' => 'SERVER_ERROR'];
        }
        $image = $smaller;
    }
    imagedestroy($image);
    return ['error' => 'LOGO_COMPRESS'];
}

/*
 * Empty margins embedded in a logo (offered as a preview, applied only when the manager confirms).
 * Only margins count as "empty": fully transparent pixels, or - when all four corners are near-white and opaque
 * (a white page around the logo) - near-white pixels. A coloured background is the logo's own design and is never
 * trimmed. A safety border is kept around the artwork, so nothing of the logo itself is cut.
 * Returns ['x', 'y', 'width', 'height'] of the part to keep, or null when the margins are too small to matter.
 */
function logo_trim_box(GdImage $image): ?array
{
    $w = imagesx($image);
    $h = imagesy($image);
    $near_white = static fn (int $c): bool => (($c >> 24) & 127) <= 8 && (($c >> 16) & 255) >= 246 && (($c >> 8) & 255) >= 246 && ($c & 255) >= 246;
    $white_page = true;
    foreach ([[0, 0], [$w - 1, 0], [0, $h - 1], [$w - 1, $h - 1]] as [$x, $y]) {
        $white_page = $white_page && $near_white(imagecolorat($image, $x, $y));
    }
    $empty = static fn (int $c): bool => (($c >> 24) & 127) >= 120 || ($white_page && $near_white($c));
    $row_empty = static function (int $y, int $x0, int $x1) use ($image, $empty): bool {
        for ($x = $x0; $x <= $x1; $x++) {
            if (!$empty(imagecolorat($image, $x, $y))) {
                return false;
            }
        }
        return true;
    };
    $column_empty = static function (int $x, int $y0, int $y1) use ($image, $empty): bool {
        for ($y = $y0; $y <= $y1; $y++) {
            if (!$empty(imagecolorat($image, $x, $y))) {
                return false;
            }
        }
        return true;
    };
    $top = 0;
    while ($top < $h && $row_empty($top, 0, $w - 1)) {
        $top++;
    }
    if ($top === $h) {
        return null;   // Nothing visible at all: leave it as it is
    }
    $bottom = $h - 1;
    while ($bottom > $top && $row_empty($bottom, 0, $w - 1)) {
        $bottom--;
    }
    $left = 0;
    while ($left < $w - 1 && $column_empty($left, $top, $bottom)) {
        $left++;
    }
    $right = $w - 1;
    while ($right > $left && $column_empty($right, $top, $bottom)) {
        $right--;
    }
    // Safety border: 3 % of the artwork's longer side (at least 2 pixels)
    $pad = max(2, (int) round(max($right - $left + 1, $bottom - $top + 1) * 0.03));
    $x0 = max(0, $left - $pad);
    $y0 = max(0, $top - $pad);
    $x1 = min($w - 1, $right + $pad);
    $y1 = min($h - 1, $bottom + $pad);
    $keep_w = $x1 - $x0 + 1;
    $keep_h = $y1 - $y0 + 1;
    // Worth offering only when it clearly changes the shown size (8 % or more removed in width or height)
    if ($keep_w > $w * 0.92 && $keep_h > $h * 0.92) {
        return null;
    }
    if ($keep_w < LOGO_MIN_SIDE || $keep_h < LOGO_MIN_SIDE || max($keep_w, $keep_h) / min($keep_w, $keep_h) > LOGO_MAX_RATIO) {
        return null;   // The result would not be a valid logo: keep it as it is
    }
    return ['x' => $x0, 'y' => $y0, 'width' => $keep_w, 'height' => $keep_h];
}

/** Decodes stored logo bytes (already checked when stored), or null (no GD or unreadable). */
function logo_decode(string $bytes): ?GdImage
{
    if (!logo_processing_available()) {
        return null;
    }
    $image = @imagecreatefromstring($bytes);
    if (!$image instanceof GdImage) {
        return null;
    }
    if (!imageistruecolor($image)) {
        imagepalettetotruecolor($image);
    }
    imagealphablending($image, false);
    imagesavealpha($image, true);
    return $image;
}

/** The margins check for a stored logo: ['box' => ..., 'width', 'height'] or null (nothing to offer). */
function logo_trim_check(string $bytes): ?array
{
    $image = logo_decode($bytes);
    if ($image === null) {
        return null;
    }
    $box = logo_trim_box($image);
    $result = $box === null ? null : ['box' => $box, 'width' => imagesx($image), 'height' => imagesy($image)];
    imagedestroy($image);
    return $result;
}

/** The stored logo without its empty margins (the box is computed again here, never taken from the browser). */
function logo_trim(string $bytes, string $type): array
{
    $image = logo_decode($bytes);
    if ($image === null) {
        return ['error' => 'LOGO_PROCESSING_UNAVAILABLE'];
    }
    $box = logo_trim_box($image);
    if ($box === null) {
        imagedestroy($image);
        return ['error' => 'NOTHING_TO_TRIM'];
    }
    $crop = imagecreatetruecolor($box['width'], $box['height']);
    imagealphablending($crop, false);
    imagesavealpha($crop, true);
    imagefilledrectangle($crop, 0, 0, $box['width'] - 1, $box['height'] - 1, imagecolorallocatealpha($crop, 0, 0, 0, 127));
    imagecopy($crop, $image, 0, 0, $box['x'], $box['y'], $box['width'], $box['height']);
    imagedestroy($image);
    $stored = logo_encode_best($crop, $type, $type !== 'image/jpeg');
    return isset($stored['error']) ? $stored : $stored + ['box' => $box];
}

/** A transparent true-colour copy of $source, scaled by $scale (1 = same size, copied pixel for pixel). */
function logo_redraw(GdImage $source, int $width, int $height, float $scale): ?GdImage
{
    $w = max(1, (int) round($width * $scale));
    $h = max(1, (int) round($height * $scale));
    $canvas = imagecreatetruecolor($w, $h);
    if ($canvas === false) {
        return null;
    }
    imagealphablending($canvas, false);
    imagesavealpha($canvas, true);
    imagefilledrectangle($canvas, 0, 0, $w - 1, $h - 1, imagecolorallocatealpha($canvas, 0, 0, 0, 127));
    if (!imageistruecolor($source)) {
        imagepalettetotruecolor($source);
    }
    imagealphablending($source, false);
    imagesavealpha($source, true);
    $done = $w === $width && $h === $height
        ? imagecopy($canvas, $source, 0, 0, 0, 0, $width, $height)
        : imagecopyresampled($canvas, $source, 0, 0, 0, 0, $w, $h, $width, $height);
    return $done ? $canvas : null;
}

/** Formats to try, best quality first. */
function logo_encodings(string $type, bool $alpha): array
{
    if ($alpha) {
        return [['png', 9], ['webp', 'lossless'], ['webp', 92], ['webp', 86], ['webp', 80]];
    }
    if ($type === 'image/jpeg') {
        return [['jpg', 92], ['webp', 90], ['jpg', 86], ['webp', 84], ['jpg', 80]];
    }
    return [['png', 9], ['webp', 'lossless'], ['webp', 92], ['jpg', 92], ['webp', 86], ['jpg', 86], ['jpg', 80]];
}

function logo_encode(GdImage $image, string $format, int|string $quality): ?string
{
    ob_start();
    $done = match ($format) {
        'png' => imagepng($image, null, (int) $quality),
        'webp' => imagewebp($image, null, $quality === 'lossless' ? IMG_WEBP_LOSSLESS : (int) $quality),
        'jpg' => imagejpeg($image, null, (int) $quality),
    };
    $bytes = (string) ob_get_clean();
    return $done && $bytes !== '' ? $bytes : null;
}

/** True when the file header allows transparency (PNG alpha / tRNS, WebP alpha or lossless). */
function logo_file_may_have_alpha(string $path, string $type): bool
{
    $head = (string) file_get_contents($path, false, null, 0, 64);
    if ($type === 'image/png') {
        $color_type = ord($head[25] ?? "\0");
        if ($color_type === 4 || $color_type === 6) {
            return true;
        }
        $handle = fopen($path, 'rb');
        $found = false;
        if ($handle !== false) {
            fseek($handle, 8);
            while (!$found && ($chunk = fread($handle, 8)) !== false && strlen($chunk) === 8) {
                $length = unpack('N', substr($chunk, 0, 4))[1];
                $name = substr($chunk, 4, 4);
                if ($name === 'tRNS') {
                    $found = true;
                } elseif ($name === 'IDAT' || $name === 'IEND' || $length > 0x7fffffff) {
                    break;   // tRNS always comes before the picture data
                }
                fseek($handle, $length + 4, SEEK_CUR);
            }
            fclose($handle);
        }
        return $found;
    }
    $chunk = substr($head, 12, 4);
    if ($chunk === 'VP8X') {
        return (ord($head[20] ?? "\0") & 0x10) !== 0;
    }
    return $chunk === 'VP8L';   // Lossless WebP: treat as possibly transparent
}

function logo_jpeg_orientation(string $path): int
{
    if (!function_exists('exif_read_data')) {
        return 1;
    }
    $exif = @exif_read_data($path);
    $value = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
    return $value >= 1 && $value <= 8 ? $value : 1;
}

function logo_apply_orientation(GdImage $image, int $orientation): GdImage
{
    if ($orientation === 1) {
        return $image;
    }
    if (in_array($orientation, [2, 4, 5, 7], true)) {
        imageflip($image, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
    }
    $angle = match ($orientation) { 3, 4 => 180, 5, 6 => 270, 7, 8 => 90, default => 0 };
    if ($angle !== 0) {
        $rotated = imagerotate($image, $angle, 0);
        if ($rotated !== false) {
            imagedestroy($image);
            $image = $rotated;
        }
    }
    return $image;
}

/** Without GD: only a logo that already fits is kept (metadata cut out, as before). */
function keep_logo_without_processing(string $path, string $type, int $width, int $height): array
{
    if (filesize($path) > LOGO_MAX_STORED_BYTES || $width > LOGO_MAX_SIDE || $height > LOGO_MAX_SIDE) {
        return ['error' => 'LOGO_PROCESSING_UNAVAILABLE'];
    }
    $bytes = remove_image_metadata((string) file_get_contents($path), $type);
    if ($bytes === null) {
        return ['error' => 'LOGO_TYPE'];
    }
    return ['bytes' => $bytes, 'ext' => LOGO_TYPES[$type], 'width' => $width, 'height' => $height,
        'original_width' => $width, 'original_height' => $height, 'resized' => false];
}

function logo_memory_bytes(string $value): int
{
    $value = trim($value);
    if ($value === '' || $value === '-1') {
        return -1;
    }
    $number = (int) $value;
    return match (strtolower(substr($value, -1))) { 'g' => $number * 1024 ** 3, 'm' => $number * 1024 ** 2, 'k' => $number * 1024, default => $number };
}
