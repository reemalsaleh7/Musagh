<?php
/*
 * Money and weight helpers (same rules as the original src/lib/money.ts).
 *
 *   Money  : whole fils      (1 BHD = 1000 fils)
 *   Weight : whole milligrams (1 g = 1000 mg)
 *   Rates  : basis points     (1% = 100 bp)
 *
 * All arithmetic stays in whole numbers. Divisions round half-up (away from zero).
 */

/** Integer division rounded half-up, e.g. round_div(5, 2) = 3, round_div(-5, 2) = -3. */
function round_div(int $numerator, int $denominator): int
{
    if ($denominator <= 0) {
        throw new InvalidArgumentException('round_div: denominator must be positive');
    }
    // Avoid doubling large valid monetary products (which silently converts an integer to float).
    $quotient = intdiv($numerator, $denominator);
    $remainder = $numerator % $denominator;
    $half = intdiv($denominator, 2) + ($denominator % 2);
    return abs($remainder) >= $half ? $quotient + ($numerator < 0 ? -1 : 1) : $quotient;
}

/**
 * Reads a decimal text with at most $decimals digits after the point as a whole number,
 * without using floating point. Examples (decimals = 3): "12.5" -> 12500, "0.075" -> 75.
 * Returns null when the text is not a valid non-negative number.
 */
function parse_decimal_to_integer(string $text, int $decimals, int $max_whole_digits = 9): ?int
{
    $text = trim($text);
    $pattern = '/^\d{1,' . $max_whole_digits . '}(\.\d{1,' . $decimals . '})?$/';
    if (!preg_match($pattern, $text)) {
        return null;
    }
    [$whole, $fraction] = array_pad(explode('.', $text), 2, '');
    return (int) $whole * (10 ** $decimals) + (int) str_pad($fraction, $decimals, '0');
}

/** "12.345" BHD -> 12345 fils. */
function parse_bhd_to_fils(string $text): ?int
{
    return parse_decimal_to_integer($text, 3);
}

/** "5.250" g -> 5250 mg. */
function parse_grams_to_mg(string $text): ?int
{
    return parse_decimal_to_integer($text, 3, 5);
}

/** 12345 fils -> "12.345" */
function format_fils_as_bhd(int $fils): string
{
    $sign = $fils < 0 ? '-' : '';
    $fils = abs($fils);
    return $sign . intdiv($fils, 1000) . '.' . str_pad((string) ($fils % 1000), 3, '0', STR_PAD_LEFT);
}

/**
 * 1234567 fils -> "1,234.567": for amounts READ on a page or PDF only (thousands separator, whole numbers, no rounding).
 * Form values, data attributes, JSON (API) and CSV keep format_fils_as_bhd(), which parse_bhd_to_fils() accepts.
 */
function format_fils_as_bhd_display(int $fils): string
{
    $sign = $fils < 0 ? '-' : '';
    $fils = abs($fils);
    return $sign . number_format(intdiv($fils, 1000), 0, '.', ',') . '.' . str_pad((string) ($fils % 1000), 3, '0', STR_PAD_LEFT);
}

/** 5250 mg -> "5.250" */
function format_mg_as_grams(int $mg): string
{
    return intdiv($mg, 1000) . '.' . str_pad((string) ($mg % 1000), 3, '0', STR_PAD_LEFT);
}

/** 750 bp -> "7.5" */
function format_bp_as_percent(int $basis_points): string
{
    return rtrim(rtrim(intdiv($basis_points, 100) . '.' . str_pad((string) ($basis_points % 100), 2, '0', STR_PAD_LEFT), '0'), '.');
}
