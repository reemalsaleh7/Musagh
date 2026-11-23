<?php
/*
 * Shop colour themes (migration 012): a brand colour (frame, sidebar, table headers, primary buttons) and an optional
 * accent (badges). Platform administrators always see Musagh (#591A23); shops without a saved theme too.
 *
 * Readability (WCAG AA), checked here on save (the browser preview uses the same rules, assets/js/shop-theme.js):
 *   R1  brand vs the content surface #F7F8FA >= 3:1   (frame / active item edge: an essential UI boundary)
 *   R2  text on the brand (white or near-black, the better one) >= 4.5:1   (navigation, buttons, table headers)
 *   R3  accent vs the brand >= 3:1, and text on the accent >= 4.5:1        (badges on the sidebar)
 * Brand-coloured text on light surfaces uses "brand ink": the brand darkened until it reaches 4.5:1 on #F7F8FA and white.
 * A failing colour is refused with the nearest colour (same hue, adjusted lightness) that passes. Content backgrounds
 * stay neutral, cards white, and status colours (green / red / amber / blue) never change.
 */

const MUSAGH_BRAND = '#591a23';
const MUSAGH_ACCENT = '#c09652';
const THEME_SURFACE = '#f7f8fa';
const THEME_DARK_TEXT = '#111827';

function theme_hex_ok(?string $hex): bool
{
    return $hex !== null && preg_match('/^#[0-9a-f]{6}$/', $hex) === 1;
}

function theme_rgb(string $hex): array
{
    return [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];
}

function theme_hex(array $rgb): string
{
    return sprintf('#%02x%02x%02x', ...array_map(fn ($v) => max(0, min(255, (int) round($v))), $rgb));
}

function theme_luminance(string $hex): float
{
    $c = array_map(function ($v) {
        $v /= 255;
        return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
    }, theme_rgb($hex));
    return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
}

function theme_contrast(string $a, string $b): float
{
    [$x, $y] = [theme_luminance($a), theme_luminance($b)];
    return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
}

/** RGB <-> HSL (h 0-360, s and l 0-1). */
function theme_hsl(string $hex): array
{
    [$r, $g, $b] = array_map(fn ($v) => $v / 255, theme_rgb($hex));
    $max = max($r, $g, $b);
    $min = min($r, $g, $b);
    $l = ($max + $min) / 2;
    if ($max === $min) {
        return [0.0, 0.0, $l];
    }
    $d = $max - $min;
    $s = $l > 0.5 ? $d / (2 - $max - $min) : $d / ($max + $min);
    $h = match ($max) { $r => ($g - $b) / $d + ($g < $b ? 6 : 0), $g => ($b - $r) / $d + 2, default => ($r - $g) / $d + 4 };
    return [$h * 60, $s, $l];
}

function theme_from_hsl(float $h, float $s, float $l): string
{
    $l = max(0, min(1, $l));
    if ($s == 0.0) {
        return theme_hex([$l * 255, $l * 255, $l * 255]);
    }
    $q = $l < 0.5 ? $l * (1 + $s) : $l + $s - $l * $s;
    $p = 2 * $l - $q;
    $f = function ($t) use ($p, $q) {
        $t = $t < 0 ? $t + 1 : ($t > 1 ? $t - 1 : $t);
        return $t < 1 / 6 ? $p + ($q - $p) * 6 * $t : ($t < 1 / 2 ? $q : ($t < 2 / 3 ? $p + ($q - $p) * (2 / 3 - $t) * 6 : $p));
    };
    $h /= 360;
    return theme_hex([$f($h + 1 / 3) * 255, $f($h) * 255, $f($h - 1 / 3) * 255]);
}

/** Moves the lightness in steps (darker: -1, lighter: +1) until $ok passes; returns null if it never does. */
function theme_adjust(string $hex, int $direction, callable $ok): ?string
{
    [$h, $s, $l] = theme_hsl($hex);
    for ($i = 0; $i <= 100; $i++) {
        $candidate = theme_from_hsl($h, $s, $l + $direction * $i / 100);
        if ($ok($candidate)) {
            return $candidate;
        }
    }
    return null;
}

function theme_text_on(string $bg): string
{
    return theme_contrast($bg, '#ffffff') >= theme_contrast($bg, THEME_DARK_TEXT) ? '#ffffff' : THEME_DARK_TEXT;
}

function theme_brand_ok(string $brand): bool
{
    return theme_contrast($brand, THEME_SURFACE) >= 3 && theme_contrast($brand, theme_text_on($brand)) >= 4.5;
}

function theme_accent_ok(string $accent, string $brand): bool
{
    return theme_contrast($accent, $brand) >= 3 && theme_contrast($accent, theme_text_on($accent)) >= 4.5;
}

/**
 * Checks a theme. Returns [] when it is accessible, else ['primary' => suggestion|null, 'accent' => suggestion|null]
 * (only the failing ones), each suggestion being the nearest accessible colour.
 */
function theme_problems(string $primary, ?string $accent): array
{
    $problems = [];
    if (!theme_brand_ok($primary)) {
        $problems['primary'] = theme_adjust($primary, -1, 'theme_brand_ok');   // darker keeps it a frame colour
    }
    $brand = $problems['primary'] ?? $primary;
    if ($accent !== null && !theme_accent_ok($accent, $brand)) {
        $lighter = theme_luminance($accent) >= theme_luminance($brand);
        $problems['accent'] = theme_adjust($accent, $lighter ? 1 : -1, fn ($c) => theme_accent_ok($c, $brand))
            ?? theme_adjust($accent, $lighter ? -1 : 1, fn ($c) => theme_accent_ok($c, $brand));
    }
    return $problems;
}

/** CSS custom properties for a saved (valid) theme; [] for Musagh's default. */
function theme_tokens(?string $primary, ?string $accent): array
{
    if (!theme_hex_ok($primary) || theme_problems($primary, theme_hex_ok($accent) ? $accent : null) !== []) {
        return [];
    }
    $on = theme_text_on($primary);
    [$h, $s, $l] = theme_hsl($primary);
    $ink = theme_adjust($primary, -1, fn ($c) => theme_contrast($c, THEME_SURFACE) >= 4.5 && theme_contrast($c, '#ffffff') >= 4.5) ?? THEME_DARK_TEXT;
    $hover = theme_from_hsl($h, $s, $l < 0.12 ? $l + 0.08 : $l - 0.07);
    $mix = fn (string $a, string $b, float $t) => theme_hex(array_map(fn ($x, $y) => $x + ($y - $x) * $t, theme_rgb($a), theme_rgb($b)));
    $muted = $mix($on, $primary, 0.18);
    if (theme_contrast($muted, $primary) < 3) {
        $muted = $on;
    }
    $accent = theme_hex_ok($accent) ? $accent : (theme_accent_ok(MUSAGH_ACCENT, $primary) ? MUSAGH_ACCENT : $on);
    $veil = $on === '#ffffff' ? 'rgb(255 255 255 / 0.10)' : 'rgb(17 24 39 / 0.08)';
    return [
        '--brand' => $primary, '--on-brand' => $on, '--brand-hover' => $hover, '--brand-ink' => $ink, '--brand-soft' => $mix($ink, '#ffffff', 0.92),
        '--on-frame' => $on, '--on-frame-muted' => $muted, '--on-frame-strong' => $on, '--frame-veil' => $veil,
        '--accent-color' => $accent, '--on-accent' => theme_text_on($accent),
    ];
}

/** The saved theme of a shop: ['primary' => ..., 'accent' => ...] or null (Musagh). Needs migration 012. */
function get_shop_theme(int $shop_id): ?array
{
    static $ready = null;
    $database = get_database_connection();
    if ($ready === null) {
        $ready = $database->query("SELECT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'shops' AND column_name = 'theme_primary')")->fetchColumn() === true;
    }
    if (!$ready) {
        return null;
    }
    $statement = $database->prepare('SELECT theme_primary, theme_accent FROM shops WHERE id = :id');
    $statement->execute(['id' => $shop_id]);
    $row = $statement->fetch();
    return $row && theme_hex_ok($row['theme_primary']) ? ['primary' => $row['theme_primary'], 'accent' => theme_hex_ok($row['theme_accent']) ? $row['theme_accent'] : null] : null;
}

function theme_schema_ready(): bool
{
    return get_database_connection()->query("SELECT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'shops' AND column_name = 'theme_primary')")->fetchColumn() === true;
}

/** The style attribute value for the signed-in account's page ('' = Musagh). Admins never get a shop theme. */
function account_theme_style(array $account): string
{
    if ($account['role'] === 'admin' || $account['shop_id'] === null) {
        return '';
    }
    $theme = get_shop_theme((int) $account['shop_id']);
    $tokens = $theme ? theme_tokens($theme['primary'], $theme['accent']) : [];
    return implode(' ', array_map(fn ($k, $v) => $k . ': ' . $v . ';', array_keys($tokens), $tokens));
}
