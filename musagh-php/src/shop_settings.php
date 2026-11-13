<?php
/*
 * Shop pricing settings (FR07): default making charges, default fees, VAT and the gold rate age limit.
 * The return period is fixed at 72 hours (three days) by the shop policy in DR08.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/activity.php';
require_once __DIR__ . '/money.php';

function get_shop_settings(int $shop_id): array
{
    $statement = get_database_connection()->prepare('SELECT * FROM shop_settings WHERE shop_id = :shop_id');
    $statement->execute(['shop_id' => $shop_id]);
    $row = $statement->fetch();
    if ($row !== false) {
        return $row;
    }
    // Every shop gets a settings row when it is registered; this is only a safety net.
    get_database_connection()->prepare('INSERT INTO shop_settings (shop_id) VALUES (:shop_id) ON CONFLICT DO NOTHING')
        ->execute(['shop_id' => $shop_id]);
    return get_shop_settings($shop_id);
}

/** $input has already been validated by the API endpoint. */
function save_pricing_settings(array $manager, array $input): void
{
    $statement = get_database_connection()->prepare(
        'UPDATE shop_settings
            SET making_basis = :making_basis, making_value = :making_value, fees_default_fils = :fees_default_fils,
                tax_enabled = :tax_enabled, tax_rate_bp = :tax_rate_bp, tax_base = :tax_base,
                rate_max_age_hours = :rate_max_age_hours, updated_at = now()
          WHERE shop_id = :shop_id'
    );
    $statement->execute([
        'making_basis'       => $input['making_basis'],
        'making_value'       => $input['making_value'],
        'fees_default_fils'  => $input['fees_default_fils'],
        'tax_enabled'        => $input['tax_enabled'] ? 't' : 'f',
        'tax_rate_bp'        => $input['tax_rate_bp'],
        'tax_base'           => $input['tax_base'],
        'rate_max_age_hours' => $input['rate_max_age_hours'],
        'shop_id'            => $manager['shop_id'],
    ]);

    log_activity($manager, 'settings_changed', 'shop_settings', (string) $manager['shop_id'], sprintf(
        'making %s %d · fees %s · VAT %s %s%% (%s) · max rate age %dh',
        $input['making_basis'], $input['making_value'], format_fils_as_bhd($input['fees_default_fils']),
        $input['tax_enabled'] ? 'on' : 'off', format_bp_as_percent($input['tax_rate_bp']), $input['tax_base'],
        $input['rate_max_age_hours']
    ));
}

/** The making value as the manager typed it: BHD (per gram / per item) or percent. */
function format_making_value_for_input(string $basis, int $value): string
{
    return $basis === 'percent_gold' ? format_bp_as_percent($value) : format_fils_as_bhd($value);
}

/** Tax settings in the shape price_quote() expects. */
function get_tax_rule(array $settings): array
{
    return [
        'enabled' => (bool) $settings['tax_enabled'],
        'rate_bp' => (int) $settings['tax_rate_bp'],
        'base'    => $settings['tax_base'],
    ];
}
