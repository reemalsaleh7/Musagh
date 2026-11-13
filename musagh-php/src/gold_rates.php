<?php
/*
 * Live gold rate (FR17, DR02).
 *
 * Provider: gold-api.com  — free, no API key, commercial use allowed.
 *   GET https://api.gold-api.com/price/XAU
 *   -> {"currency":"USD","price":3883.89,"symbol":"XAU","updatedAt":"2026-11-12T23:55:41Z", ...}
 *   The price is the international SPOT price in US dollars per troy ounce.
 *
 * Conversion to Bahraini dinars per gram (24K):
 *   BHD per gram = USD per ounce x 0.376 / 31.1034768
 *   - 0.376 BHD per USD is the Central Bank of Bahrain's fixed peg (unchanged since 1980).
 *   - 1 troy ounce = 31.1034768 grams (exact definition).
 * Other karats are calculated from the 24K rate: rate x karat / 24 (DR02).
 *
 * Rules:
 *   - A price is only ever saved from a real provider response. If the provider fails,
 *     nothing is invented: the last real price stays, marked as outdated when too old.
 *   - The API key (if a provider needs one) stays in config.local.php on the server.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/pricing.php';

const GRAMS_PER_TROY_OUNCE = 31.1034768;
const DEFAULT_GOLD_PRICE_URL = 'https://api.gold-api.com/price/XAU';
const DEFAULT_USD_TO_BHD = '0.376';
const DEFAULT_REFRESH_MINUTES = 10;
const MIN_SECONDS_BETWEEN_FETCHES = 30;          // The provider asks clients to cache for 30 seconds
const PLAUSIBLE_USD_PER_OUNCE = [500, 20000];    // Reject obviously broken responses

function get_gold_price_settings(): array
{
    $config = load_config()['gold_price_api'] ?? [];
    return [
        'provider_name'   => $config['provider_name'] ?? 'gold-api.com',
        'url'             => $config['url'] ?? DEFAULT_GOLD_PRICE_URL,
        'api_key'         => $config['api_key'] ?? '',
        'refresh_minutes' => (int) ($config['refresh_minutes'] ?? DEFAULT_REFRESH_MINUTES),
        'usd_to_bhd'      => (string) ($config['usd_to_bhd'] ?? DEFAULT_USD_TO_BHD),
    ];
}

/* ---------- Talking to the provider ---------- */

/**
 * Asks the provider for the current gold price.
 * Returns ['usd_per_ounce' => float, 'updated_at' => 'ISO time'] or ['error' => message].
 */
function fetch_gold_price_from_provider(string $url, string $api_key = ''): array
{
    $curl = curl_init($url);
    $headers = ['Accept: application/json'];
    if ($api_key !== '') {
        $headers[] = 'x-api-key: ' . $api_key;   // Sent from the server only, never to the browser
    }
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_USERAGENT      => 'Musagh/1.0',
    ]);
    $body = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $curl_error = curl_error($curl);
    curl_close($curl);

    if ($body === false) {
        return ['error' => 'Connection failed: ' . $curl_error];
    }
    if ($status !== 200) {
        return ['error' => 'Provider answered HTTP ' . $status];
    }
    return read_provider_response($body);
}

/** Checks the provider's JSON carefully before trusting it. */
function read_provider_response(string $body): array
{
    $data = json_decode($body, true);
    if (!is_array($data)) {
        return ['error' => 'Response is not JSON'];
    }
    if (($data['symbol'] ?? '') !== 'XAU' || ($data['currency'] ?? '') !== 'USD') {
        return ['error' => 'Response is not XAU in USD'];
    }
    $price = $data['price'] ?? null;
    if (!is_int($price) && !is_float($price)) {
        return ['error' => 'Price is missing'];
    }
    if ($price < PLAUSIBLE_USD_PER_OUNCE[0] || $price > PLAUSIBLE_USD_PER_OUNCE[1]) {
        return ['error' => 'Price is outside the plausible range'];
    }
    $updated_at = strtotime((string) ($data['updatedAt'] ?? ''));
    if ($updated_at === false) {
        return ['error' => 'Update time is missing'];
    }
    return ['usd_per_ounce' => (float) $price, 'updated_at' => gmdate('c', $updated_at)];
}

/** USD per troy ounce -> whole fils per gram of 24K gold, rounded to the nearest fils. */
function convert_usd_per_ounce_to_fils_per_gram(float $usd_per_ounce, string $usd_to_bhd): int
{
    return (int) round($usd_per_ounce * (float) $usd_to_bhd * 1000 / GRAMS_PER_TROY_OUNCE);
}

/* ---------- Saving and reading rates ---------- */

function save_gold_rate(PDO $database, array $price, array $settings): void
{
    $statement = $database->prepare(
        "INSERT INTO gold_rates (karat, currency, unit, price_per_unit_fils, source,
                                 spot_usd_per_ounce, usd_to_bhd, provider_updated_at)
         VALUES (24, 'BHD', 'g', :fils, :source, :usd, :usd_to_bhd, :provider_updated_at)"
    );
    $statement->execute([
        'fils'                => convert_usd_per_ounce_to_fils_per_gram($price['usd_per_ounce'], $settings['usd_to_bhd']),
        'source'              => $settings['provider_name'],
        'usd'                 => number_format($price['usd_per_ounce'], 4, '.', ''),
        'usd_to_bhd'          => $settings['usd_to_bhd'],
        'provider_updated_at' => $price['updated_at'],
    ]);
}

/** The most recent real 24K rate in BHD per gram, or null when none was ever fetched. */
function get_latest_gold_rate(): ?array
{
    $row = get_database_connection()->query(
        "SELECT * FROM gold_rates WHERE karat = 24 AND currency = 'BHD' AND unit = 'g'
          ORDER BY fetched_at DESC, id DESC LIMIT 1"
    )->fetch();
    return $row === false ? null : $row;
}

/**
 * Fetches a new rate when the saved one is older than the refresh interval (or when $force is true).
 * Returns null on success / nothing to do, or an error message when the provider failed.
 */
function refresh_gold_rate_if_due(bool $force = false): ?string
{
    $settings = get_gold_price_settings();
    $database = get_database_connection();
    $latest = get_latest_gold_rate();
    $age_seconds = $latest === null ? PHP_INT_MAX : time() - strtotime($latest['fetched_at']);

    $minimum_age = $force ? MIN_SECONDS_BETWEEN_FETCHES : $settings['refresh_minutes'] * 60;
    if ($age_seconds < $minimum_age || seconds_since_last_attempt() < MIN_SECONDS_BETWEEN_FETCHES) {
        return null;
    }

    // Only one request at a time talks to the provider (others simply use the saved rate).
    $got_lock = (bool) $database->query('SELECT pg_try_advisory_lock(424242)')->fetchColumn();
    if (!$got_lock) {
        return null;
    }
    try {
        remember_fetch_attempt();
        $price = fetch_gold_price_from_provider($settings['url'], $settings['api_key']);
        if (isset($price['error'])) {
            error_log('Gold price fetch failed: ' . $price['error']);
            return $price['error'];
        }
        save_gold_rate($database, $price, $settings);
        return null;
    } finally {
        $database->query('SELECT pg_advisory_unlock(424242)');
    }
}

function get_fetch_attempt_file(): string
{
    return __DIR__ . '/../storage/gold-rate-last-attempt.txt';
}

function seconds_since_last_attempt(): int
{
    $file = get_fetch_attempt_file();
    return file_exists($file) ? time() - (int) file_get_contents($file) : PHP_INT_MAX;
}

function remember_fetch_attempt(): void
{
    $folder = dirname(get_fetch_attempt_file());
    if (!is_dir($folder)) {
        mkdir($folder, 0700, true);
    }
    file_put_contents(get_fetch_attempt_file(), (string) time());
}

/* ---------- What the pages show ---------- */

/**
 * 'fresh'       : price updated by the provider within the shop's maximum age
 * 'stale'       : a real price exists but it is older than the maximum age (do not sell on it)
 * 'unavailable' : no price has ever been fetched
 */
function get_gold_rate_status(?array $rate, int $max_age_hours): string
{
    if ($rate === null) {
        return 'unavailable';
    }
    $price_time = strtotime($rate['provider_updated_at'] ?? $rate['fetched_at']);
    return time() - $price_time <= $max_age_hours * 3600 ? 'fresh' : 'stale';
}

/** Everything the browser needs to show the rate panel (no secrets). */
function describe_gold_rate(?array $rate, int $max_age_hours, ?string $last_error = null): array
{
    $description = [
        'status'        => get_gold_rate_status($rate, $max_age_hours),
        'max_age_hours' => $max_age_hours,
        'last_error'    => $last_error === null ? null : 'PROVIDER_UNAVAILABLE',
        'rate'          => null,
    ];
    if ($rate === null) {
        return $description;
    }

    $rate_24k = (int) $rate['price_per_unit_fils'];
    $per_karat = [];
    foreach (KARATS as $karat) {
        $per_karat[(string) $karat] = karat_rate_from_24k($rate_24k, $karat);
    }
    $description['rate'] = [
        'fils_per_gram'       => $per_karat,
        'spot_usd_per_ounce'  => $rate['spot_usd_per_ounce'],
        'usd_to_bhd'          => $rate['usd_to_bhd'],
        'source'              => $rate['source'],
        'provider_updated_at' => $rate['provider_updated_at'] === null ? null : gmdate('c', strtotime($rate['provider_updated_at'])),
        'fetched_at'          => gmdate('c', strtotime($rate['fetched_at'])),
    ];
    return $description;
}

/** The shop's "maximum rate age" setting (24 hours when the shop has no settings row). */
function get_shop_rate_max_age_hours(?int $shop_id): int
{
    if ($shop_id === null) {
        return 24;
    }
    $statement = get_database_connection()->prepare('SELECT rate_max_age_hours FROM shop_settings WHERE shop_id = :id');
    $statement->execute(['id' => $shop_id]);
    $hours = $statement->fetchColumn();
    return $hours === false ? 24 : (int) $hours;
}
