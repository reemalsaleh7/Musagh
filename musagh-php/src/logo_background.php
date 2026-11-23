<?php
/*
 * Logo colours and background removal (GD, on the server; nothing is sent anywhere).
 *
 * logo_palette():   the logo's dominant colours, read from the ORIGINAL image (before any background removal), so a
 *                   coloured background stays available as a colour suggestion. Up to 6 colours with their share.
 * logo_background_check(): looks at the image border. "simple" = one solid colour around the logo (>= 90% of the border
 *                   within the tolerance of one colour) -> removal can be previewed automatically; "complex" = the
 *                   border has several colours (photo, gradient...) -> automatic removal is not suitable, the manager may
 *                   still pick a colour and tolerance and see a preview; "transparent" = nothing to remove.
 * logo_remove_background(): removes ONLY the background connected to the image edge (scan-line flood fill from the
 *                   border): enclosed areas of the same colour (inside letters, details) and similar colours elsewhere in
 *                   the artwork are kept. Edge pixels close to the background colour get a soft partial transparency.
 *                   Refused when it would remove almost nothing (< 1%) or almost everything (> 95%: it would damage the logo).
 */

require_once __DIR__ . '/logo_image.php';

const LOGO_BG_DEFAULT_TOLERANCE = 28;   // colour distance (0-441) treated as "the same" background colour
const LOGO_BG_MAX_TOLERANCE = 120;
const LOGO_BG_MIN_REMOVED = 0.01;
const LOGO_BG_MAX_REMOVED = 0.95;
const LOGO_PREVIEW_SIDE = 480;

function logo_rgb_hex(int $rgb): string
{
    return sprintf('#%06x', $rgb & 0xFFFFFF);
}

function logo_color_distance(int $a, int $b): float
{
    $dr = (($a >> 16) & 255) - (($b >> 16) & 255);
    $dg = (($a >> 8) & 255) - (($b >> 8) & 255);
    $db = ($a & 255) - ($b & 255);
    return sqrt($dr * $dr + $dg * $dg + $db * $db);
}

/** Dominant colours: [['hex' => '#rrggbb', 'share' => 0..1], ...] (opaque pixels only, most present first). */
function logo_palette(GdImage $image, int $limit = 6): array
{
    $w = imagesx($image);
    $h = imagesy($image);
    $step = max(1, (int) floor(sqrt(($w * $h) / 40000)));   // about 40 000 samples at most
    $buckets = [];
    $used = 0;
    for ($y = 0; $y < $h; $y += $step) {
        for ($x = 0; $x < $w; $x += $step) {
            $c = imagecolorat($image, $x, $y);
            if ((($c >> 24) & 127) > 60) {
                continue;   // transparent
            }
            $r = ($c >> 16) & 255; $g = ($c >> 8) & 255; $b = $c & 255;
            $key = ($r >> 4) << 8 | ($g >> 4) << 4 | ($b >> 4);
            $buckets[$key] ??= [0, 0, 0, 0];
            $buckets[$key][0]++; $buckets[$key][1] += $r; $buckets[$key][2] += $g; $buckets[$key][3] += $b;
            $used++;
        }
    }
    if ($used === 0) {
        return [];
    }
    uasort($buckets, fn ($a, $b) => $b[0] <=> $a[0]);
    $colours = [];
    foreach ($buckets as [$n, $r, $g, $b]) {
        $rgb = ((int) round($r / $n) << 16) | ((int) round($g / $n) << 8) | (int) round($b / $n);
        foreach ($colours as &$known) {   // merge colours that look the same
            if (logo_color_distance($known['rgb'], $rgb) < 40) {
                $known['n'] += $n;
                continue 2;
            }
        }
        unset($known);
        $colours[] = ['rgb' => $rgb, 'n' => $n];
    }
    usort($colours, fn ($a, $b) => $b['n'] <=> $a['n']);
    $out = [];
    foreach ($colours as $colour) {
        if ($colour['n'] / $used < 0.01 || count($out) >= $limit) {
            continue;
        }
        $out[] = ['hex' => logo_rgb_hex($colour['rgb']), 'share' => round($colour['n'] / $used, 3)];
    }
    return $out;
}

/** The border pixels (every edge pixel, sampled to about 2 000). */
function logo_border_pixels(GdImage $image): array
{
    $w = imagesx($image);
    $h = imagesy($image);
    $step = max(1, (int) floor((2 * ($w + $h)) / 2000));
    $pixels = [];
    for ($x = 0; $x < $w; $x += $step) {
        $pixels[] = imagecolorat($image, $x, 0);
        $pixels[] = imagecolorat($image, $x, $h - 1);
    }
    for ($y = 0; $y < $h; $y += $step) {
        $pixels[] = imagecolorat($image, 0, $y);
        $pixels[] = imagecolorat($image, $w - 1, $y);
    }
    return $pixels;
}

/** ['state' => simple|complex|transparent, 'color' => '#rrggbb'|null, 'tolerance' => int, 'share' => border share]. */
function logo_background_check(GdImage $image): array
{
    $border = logo_border_pixels($image);
    $transparent = count(array_filter($border, fn ($c) => (($c >> 24) & 127) > 100));
    if ($transparent >= count($border) * 0.5) {
        return ['state' => 'transparent', 'color' => null, 'tolerance' => LOGO_BG_DEFAULT_TOLERANCE, 'share' => 0];
    }
    $opaque = array_values(array_filter($border, fn ($c) => (($c >> 24) & 127) <= 100));
    $counts = [];
    foreach ($opaque as $c) {
        $key = ((($c >> 16) & 255) >> 3) << 10 | ((($c >> 8) & 255) >> 3) << 5 | (($c & 255) >> 3);
        $counts[$key] = ($counts[$key] ?? 0) + 1;
    }
    arsort($counts);
    $key = array_key_first($counts);
    // The average of the most common border colour
    $sum = [0, 0, 0]; $n = 0;
    foreach ($opaque as $c) {
        if (((((($c >> 16) & 255) >> 3) << 10) | (((($c >> 8) & 255) >> 3) << 5) | (($c & 255) >> 3)) === $key) {
            $sum[0] += ($c >> 16) & 255; $sum[1] += ($c >> 8) & 255; $sum[2] += $c & 255; $n++;
        }
    }
    $colour = ((int) round($sum[0] / $n) << 16) | ((int) round($sum[1] / $n) << 8) | (int) round($sum[2] / $n);
    $close = count(array_filter($opaque, fn ($c) => logo_color_distance($c & 0xFFFFFF, $colour) <= LOGO_BG_DEFAULT_TOLERANCE));
    $share = $close / max(1, count($border));
    return ['state' => $share >= 0.9 ? 'simple' : 'complex', 'color' => logo_rgb_hex($colour), 'tolerance' => LOGO_BG_DEFAULT_TOLERANCE, 'share' => round($share, 3)];
}

/**
 * Removes the background connected to the edge. $color: 0xRRGGBB; $tolerance: 1..LOGO_BG_MAX_TOLERANCE.
 * Returns ['image' => GdImage (the same image, changed), 'removed' => share] or ['error' => code]. $image is changed in place.
 */
function logo_remove_background(GdImage $image, int $color, int $tolerance): array
{
    $tolerance = max(1, min(LOGO_BG_MAX_TOLERANCE, $tolerance));
    $w = imagesx($image);
    $h = imagesy($image);
    $total = $w * $h;
    $limit = $tolerance * $tolerance;
    $matches = function (int $x, int $y) use ($image, $color, $limit): bool {
        $c = imagecolorat($image, $x, $y);
        if ((($c >> 24) & 127) > 100) {
            return true;   // already transparent: part of the background
        }
        $dr = (($c >> 16) & 255) - (($color >> 16) & 255);
        $dg = (($c >> 8) & 255) - (($color >> 8) & 255);
        $db = ($c & 255) - ($color & 255);
        return $dr * $dr + $dg * $dg + $db * $db <= $limit;
    };
    $removed = str_repeat("\0", $total);   // one byte per pixel: 1 = background
    $count = 0;
    $stack = [];
    for ($x = 0; $x < $w; $x++) { $stack[] = [$x, 0]; $stack[] = [$x, $h - 1]; }
    for ($y = 0; $y < $h; $y++) { $stack[] = [0, $y]; $stack[] = [$w - 1, $y]; }
    // Scan-line flood fill: only pixels reachable from the border through background-coloured pixels
    while ($stack !== []) {
        [$x, $y] = array_pop($stack);
        if ($removed[$y * $w + $x] !== "\0" || !$matches($x, $y)) {
            continue;
        }
        $left = $x;
        while ($left > 0 && $removed[$y * $w + $left - 1] === "\0" && $matches($left - 1, $y)) {
            $left--;
        }
        $right = $x;
        while ($right < $w - 1 && $removed[$y * $w + $right + 1] === "\0" && $matches($right + 1, $y)) {
            $right++;
        }
        for ($i = $left; $i <= $right; $i++) {
            $removed[$y * $w + $i] = "\1";
            $count++;
        }
        foreach ([$y - 1, $y + 1] as $ny) {
            if ($ny < 0 || $ny >= $h) {
                continue;
            }
            $in_run = false;
            for ($i = $left; $i <= $right; $i++) {
                $free = $removed[$ny * $w + $i] === "\0" && $matches($i, $ny);
                if ($free && !$in_run) {
                    $stack[] = [$i, $ny];
                }
                $in_run = $free;
            }
        }
    }
    $share = $count / max(1, $total);
    if ($share < LOGO_BG_MIN_REMOVED) {
        return ['error' => 'NOTHING_TO_REMOVE'];
    }
    if ($share > LOGO_BG_MAX_REMOVED) {
        return ['error' => 'BACKGROUND_WOULD_DAMAGE'];
    }
    imagealphablending($image, false);
    imagesavealpha($image, true);
    $clear = imagecolorallocatealpha($image, 0, 0, 0, 127);
    $soft = [];
    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            if ($removed[$y * $w + $x] === "\1") {
                imagesetpixel($image, $x, $y, $clear);
                continue;
            }
            // A soft edge: an artwork pixel next to the removed background, still close to its colour, fades a little
            $next = ($x > 0 && $removed[$y * $w + $x - 1] === "\1") || ($x < $w - 1 && $removed[$y * $w + $x + 1] === "\1")
                || ($y > 0 && $removed[($y - 1) * $w + $x] === "\1") || ($y < $h - 1 && $removed[($y + 1) * $w + $x] === "\1");
            if ($next) {
                $c = imagecolorat($image, $x, $y);
                $d = logo_color_distance($c & 0xFFFFFF, $color);
                if ($d < $tolerance * 2) {
                    $soft[] = [$x, $y, $c, (int) round(127 * (1 - ($d - $tolerance) / $tolerance) * 0.6)];
                }
            }
        }
    }
    foreach ($soft as [$x, $y, $c, $alpha]) {
        $alpha = max(($c >> 24) & 127, min(110, $alpha));
        imagesetpixel($image, $x, $y, imagecolorallocatealpha($image, ($c >> 16) & 255, ($c >> 8) & 255, $c & 255, $alpha));
    }
    return ['image' => $image, 'removed' => round($share, 3)];
}

/** A small PNG preview (data URL) of a GD image, at most LOGO_PREVIEW_SIDE px on its longer side. */
function logo_preview_data_url(GdImage $image): string
{
    $w = imagesx($image);
    $h = imagesy($image);
    $scale = min(1, LOGO_PREVIEW_SIDE / max($w, $h));
    $small = $scale < 1 ? logo_redraw($image, $w, $h, $scale) : $image;
    ob_start();
    imagesavealpha($small, true);
    imagepng($small, null, 6);
    $png = (string) ob_get_clean();
    if ($small !== $image) {
        imagedestroy($small);
    }
    return 'data:image/png;base64,' . base64_encode($png);
}

/** A smaller working copy for previews (the result is shown, never stored). */
function logo_preview_copy(GdImage $image): GdImage
{
    $w = imagesx($image);
    $h = imagesy($image);
    $scale = min(1, LOGO_PREVIEW_SIDE / max($w, $h));
    return $scale < 1 ? (logo_redraw($image, $w, $h, $scale) ?? $image) : $image;
}
