<?php
/*
 * Price calculation (DR01-DR03, FR18). A direct port of the original src/lib/pricing.ts,
 * so prices are calculated exactly the same way.
 *
 * Making charge bases:
 *   per_gram     : making_value = fils per gram
 *   per_item     : making_value = fils for the whole item
 *   percent_gold : making_value = basis points of the gold value
 *
 * Tax bases:
 *   value_add : VAT on making charges + fees, after the discount
 *   full      : VAT on the whole line, after the discount
 */

require_once __DIR__ . '/money.php';

const KARATS = [24, 22, 21, 18];
const MAKING_BASES = ['per_gram', 'per_item', 'percent_gold'];
const TAX_BASES = ['value_add', 'full'];

/** Rate for an item's karat from the 24K rate (DR02): rate x karat / 24, rounded half-up to whole fils. */
function karat_rate_from_24k(int $rate_24k_fils, int $karat): int
{
    return $karat === 24 ? $rate_24k_fils : round_div($rate_24k_fils * $karat, 24);
}

/**
 * Prices one item before discount and tax.
 * $item: weight_mg, making_basis, making_value, fees_fils
 */
function price_item_line(array $item, int $karat_rate_fils): array
{
    $gold_fils = round_div($item['weight_mg'] * $karat_rate_fils, 1000);

    if ($item['making_basis'] === 'per_gram') {
        $making_fils = round_div($item['weight_mg'] * $item['making_value'], 1000);
    } elseif ($item['making_basis'] === 'per_item') {
        $making_fils = $item['making_value'];
    } else {
        $making_fils = round_div($gold_fils * $item['making_value'], 10000);
    }

    return [
        'gold_fils'     => $gold_fils,
        'making_fils'   => $making_fils,
        'fees_fils'     => $item['fees_fils'],
        'subtotal_fils' => $gold_fils + $making_fils + $item['fees_fils'],
    ];
}

/** Largest-remainder allocation: exact total, stable ties, no negative line discounts. */
function allocate_discount(array $subtotals, int $discount_fils): array
{
    $sum = array_sum($subtotals);
    if ($discount_fils < 0 || $discount_fils > $sum) {
        throw new InvalidArgumentException('DISCOUNT_EXCEEDS_SUBTOTAL');
    }
    if ($sum === 0 || $discount_fils === 0) {
        return array_fill(0, count($subtotals), 0);
    }
    $shares = [];
    $remainders = [];
    foreach ($subtotals as $index => $subtotal) {
        $product = $discount_fils * $subtotal;
        if (!is_int($product)) {
            throw new InvalidArgumentException('PRICE_TOO_LARGE');
        }
        $shares[$index] = intdiv($product, $sum);
        $remainders[$index] = $product % $sum;
    }
    $order = array_keys($subtotals);
    usort($order, fn ($a, $b) => ($remainders[$b] <=> $remainders[$a]) ?: ($a <=> $b));
    $remaining = $discount_fils - array_sum($shares);
    for ($i = 0; $i < $remaining; $i++) {
        $shares[$order[$i]]++;
    }
    return $shares;
}

/**
 * Adds discount and VAT to priced lines and returns ['lines' => [...], 'totals' => [...]].
 * $tax: enabled (bool), rate_bp (int), base ('value_add' | 'full')
 */
function price_quote(array $lines, int $discount_fils, array $tax): array
{
    $lines = array_values($lines);
    $subtotal = array_sum(array_column($lines, 'subtotal_fils'));
    if ($discount_fils < 0) {
        throw new InvalidArgumentException('DISCOUNT_NEGATIVE');
    }
    if ($discount_fils > $subtotal) {
        throw new InvalidArgumentException('DISCOUNT_EXCEEDS_SUBTOTAL');
    }

    $shares = allocate_discount(array_column($lines, 'subtotal_fils'), $discount_fils);
    $priced = [];
    foreach ($lines as $index => $line) {
        $discount = $shares[$index];
        $taxable = pricing_taxable($line, $discount, $tax);
        $vat = pricing_vat($taxable, $tax);

        $priced[] = $line + [
            'discount_fils' => $discount,
            'taxable_fils'  => $taxable,
            'vat_fils'      => $vat,
            'total_fils'    => $line['subtotal_fils'] - $discount + $vat,
        ];
    }

    $totals = [
        'gold_fils'     => array_sum(array_column($priced, 'gold_fils')),
        'making_fils'   => array_sum(array_column($priced, 'making_fils')),
        'fees_fils'     => array_sum(array_column($priced, 'fees_fils')),
        'subtotal_fils' => $subtotal,
        'discount_fils' => $discount_fils,
        'vat_fils'      => array_sum(array_column($priced, 'vat_fils')),
        'total_fils'    => array_sum(array_column($priced, 'total_fils')),
    ];
    return ['lines' => $priced, 'totals' => $totals];
}

/** The amount VAT is charged on for one line after its discount (see the tax bases above). */
function pricing_taxable(array $line, int $discount_fils, array $tax): int
{
    return $tax['base'] === 'value_add'
        ? max(0, $line['making_fils'] + $line['fees_fils'] - $discount_fils)
        : $line['subtotal_fils'] - $discount_fils;
}

/** VAT on a taxable amount, rounded half-up to whole fils. */
function pricing_vat(int $taxable, array $tax): int
{
    // Split before multiplying: valid large monetary values must not silently become
    // floats merely because the intermediate basis-point product exceeds PHP_INT_MAX.
    return $tax['enabled']
        ? intdiv($taxable, 10000) * $tax['rate_bp'] + round_div(($taxable % 10000) * $tax['rate_bp'], 10000)
        : 0;
}

/**
 * Like price_quote(), but each line has its OWN discount ($line_discounts[i] for $lines[i]); nothing is
 * spread over other lines. Same tax rules. Each line also gets 'list_total_fils': its price without discount
 * (subtotal + VAT at zero discount), so a discounted price can be shown next to the original one.
 */
function price_quote_line_discounts(array $lines, array $line_discounts, array $tax): array
{
    $lines = array_values($lines);
    $line_discounts = array_values($line_discounts);
    if (count($line_discounts) !== count($lines)) {
        throw new InvalidArgumentException('VALIDATION');
    }
    $priced = [];
    foreach ($lines as $index => $line) {
        $discount = $line_discounts[$index];
        if (!is_int($discount) || $discount < 0) {
            throw new InvalidArgumentException('DISCOUNT_NEGATIVE');
        }
        if ($discount > $line['subtotal_fils']) {
            throw new InvalidArgumentException('DISCOUNT_EXCEEDS_SUBTOTAL');
        }
        $taxable = pricing_taxable($line, $discount, $tax);
        $vat = pricing_vat($taxable, $tax);
        $priced[] = $line + [
            'discount_fils'   => $discount,
            'taxable_fils'    => $taxable,
            'vat_fils'        => $vat,
            'total_fils'      => $line['subtotal_fils'] - $discount + $vat,
            'list_total_fils' => $line['subtotal_fils'] + pricing_vat(pricing_taxable($line, 0, $tax), $tax),
        ];
    }
    $totals = [
        'gold_fils'     => array_sum(array_column($priced, 'gold_fils')),
        'making_fils'   => array_sum(array_column($priced, 'making_fils')),
        'fees_fils'     => array_sum(array_column($priced, 'fees_fils')),
        'subtotal_fils' => array_sum(array_column($priced, 'subtotal_fils')),
        'discount_fils' => array_sum(array_column($priced, 'discount_fils')),
        'vat_fils'      => array_sum(array_column($priced, 'vat_fils')),
        'total_fils'    => array_sum(array_column($priced, 'total_fils')),
    ];
    return ['lines' => $priced, 'totals' => $totals];
}

/** True when the discount is within the branch limit (exact whole-number comparison). */
function is_within_discount_limit(int $discount_fils, int $subtotal_fils, int $limit_bp): bool
{
    if ($discount_fils < 0 || $subtotal_fils < 0 || $limit_bp < 0 || $limit_bp > 10000) {
        return false;
    }
    // Decimal multiplication avoids PHP silently converting an overflowing product to float.
    $left = pricing_scaled_digits($discount_fils, 10000);
    $right = pricing_scaled_digits($subtotal_fils, $limit_bp);
    return strlen($left) === strlen($right) ? strcmp($left, $right) <= 0 : strlen($left) < strlen($right);
}

function pricing_scaled_digits(int $amount, int $scale): string
{
    $digits = (string) $amount;
    $result = '';
    $carry = 0;
    for ($i = strlen($digits) - 1; $i >= 0; $i--) {
        $product = (int) $digits[$i] * $scale + $carry;
        $result = (string) ($product % 10) . $result;
        $carry = intdiv($product, 10);
    }
    return ltrim(($carry === 0 ? '' : (string) $carry) . $result, '0') ?: '0';
}
