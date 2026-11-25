<?php
/*
 * Shared by the item page and the inventory side panel: the item's price at the latest REAL gold rate (for information
 * only; the sale recalculates it) and the making charge as text. Moved here unchanged from public/item.php.
 */

require_once __DIR__ . '/pricing.php';
require_once __DIR__ . '/shop_settings.php';
require_once __DIR__ . '/gold_rates.php';
require_once __DIR__ . '/money.php';

/** Price with the current rate and shop tax, or null when there is no fresh real rate. */
function estimate_item_price(array $item, ?array $rate, string $rate_status, array $settings): ?array
{
    if ($rate_status !== 'fresh') {
        return null;
    }
    $line = price_item_line([
        'weight_mg'    => (int) $item['weight_mg'],
        'making_basis' => $item['making_basis'],
        'making_value' => (int) $item['making_value'],
        'fees_fils'    => (int) $item['fees_fils'],
    ], karat_rate_from_24k((int) $rate['price_per_unit_fils'], (int) $item['karat']));
    return price_quote([$line], 0, get_tax_rule($settings))['totals'];
}

function describe_making(array $item): string
{
    $value = (int) $item['making_value'];
    if ($item['making_basis'] === 'percent_gold') {
        return format_bp_as_percent($value) . '% ' . tx('من قيمة الذهب', 'of gold value');
    }
    $unit = $item['making_basis'] === 'per_gram' ? tx('د.ب / غ', 'BHD / g') : tx('د.ب للقطعة', 'BHD per item');
    return format_fils_as_bhd($value) . ' ' . $unit;
}
