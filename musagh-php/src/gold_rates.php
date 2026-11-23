<?php
/*
 * Live gold rate (FR17, DR02).
 *
 * Two providers are supported; config.local.php chooses one ('gold_price_api' => 'provider'):
 *
 * 1. goldapi.dev  (needs an API key, sent as the X-API-Key header from the server only)
 *      GET https://goldapi.dev/api/v1/karat?currency=BHD
 *        -> {"currency":"BHD","karats":[{"karat":24,"gram":46.9382},{"karat":22,...},...,{"karat":14,...}],
 *            "updatedAt":"2026-11-16T13:36:27+02:00"}
 *      GET https://goldapi.dev/api/v1/price/XAU/USD
 *        -> {"symbol":"XAU","currency":"USD","unit":"oz","price":3877.15,"gram":124.6532,"karat":24,...}
 *      The provider converts to BHD itself and returns BHD per gram for 24K, 22K, 21K, 18K and 14K.
 *      The USD spot price is used to double-check the BHD prices against the official peg
 *      (1 USD = 0.376 BHD) before anything is saved, and is shown as the source of the price.
 *      Free plan: 100 requests per hour for the whole account (refused requests count too),
 *      and a visible link to goldapi.dev must be shown near the prices.
 *      Errors: 400 / 401 / 403 / 404 / 429 (Retry-After header) / 503, JSON {"error": "..."}.
 *
 * 2. gold-api.com (free, no API key) - the original provider, still available:
 *      GET https://api.gold-api.com/price/XAU
 *        -> {"currency":"USD","price":3883.89,"symbol":"XAU","updatedAt":"2026-11-12T23:55:41Z", ...}
 *      Only the 24K price: BHD per gram = USD per ounce x 0.376 / 31.1034768.
 *
 * Calculations (unchanged): items are always priced from the saved 24K rate as
 * rate x karat / 24 (DR02, src/pricing.php). The provider's own 22K/21K/18K/14K prices are saved
 * and shown on the Gold Prices page; 14K is display only.
 *
 * Rules:
 *   - A price is only ever saved from a real provider response that passed every check.
 *     If the provider fails, nothing is invented: the last real price stays, clearly marked.
 *   - The API key stays in config.local.php on the server and is never sent to the browser.
 *   - Rate limits: a new price at most every 'refresh_minutes' (10) unless someone presses
 *     "Refresh" (at most every 30 seconds), never before a Retry-After time, and never more than
 *     'max_requests_per_hour' calls in one clock hour. Every call is recorded in
 *     gold_price_fetch_attempts.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/pricing.php';

const GRAMS_PER_TROY_OUNCE = 31.1034768;
const DEFAULT_GOLD_PRICE_URL = 'https://api.gold-api.com/price/XAU';
const DEFAULT_GOLDAPI_DEV_BASE_URL = 'https://goldapi.dev/api/v1';
const GOLDAPI_DEV_ATTRIBUTION_URL = 'https://goldapi.dev';
const DEFAULT_USD_TO_BHD = '0.376';
const DEFAULT_REFRESH_MINUTES = 10;
const DEFAULT_MAX_REQUESTS_PER_HOUR = 80;          // goldapi.dev free plan allows 100; keep a margin
const MIN_SECONDS_BETWEEN_FETCHES = 30;            // Also the "Refresh" button limit
const PLAUSIBLE_USD_PER_OUNCE = [500, 20000];      // Reject obviously broken responses
const PLAUSIBLE_BHD_FILS_PER_GRAM_24K = [5000, 250000];
const KARAT_PURITY_TOLERANCE = 0.005;              // Each karat must be within 0.5% of 24K x karat / 24
const BHD_CROSS_CHECK_TOLERANCE = 0.005;           // Provider BHD vs USD x peg must agree within 0.5%
const MAX_RETRY_AFTER_SECONDS = 3600;

/** Karats shown on the Gold Prices page. Items can only be 24/22/21/18 (KARATS in pricing.php). */
const DISPLAY_KARATS = [24, 22, 21, 18, 14];

/** How long to wait before calling the provider again after each kind of failure (seconds). */
const GOLD_PRICE_BACKOFF_SECONDS = [
    'PROVIDER_UNREACHABLE'     => 60,
    'PROVIDER_UNAVAILABLE'     => 120,
    'PROVIDER_RATE_LIMITED'    => 300,     // Used when the provider gives no Retry-After
    'PROVIDER_AUTH_FAILED'     => 1800,    // Wrong / disabled key: retrying only wastes the quota
    'PROVIDER_REQUEST_REJECTED'=> 1800,
    'INVALID_RESPONSE'         => 120,
    'NOT_CONFIGURED'           => 600,
];

function get_gold_price_settings(): array
{
    $config = load_config()['gold_price_api'] ?? [];
    // An empty value (older config files had 'provider' => '') means "not set": use the default provider
    $provider = trim((string) ($config['provider'] ?? ''));
    if ($provider === '') {
        $provider = trim((string) ($config['provider_name'] ?? '')) ?: 'gold-api.com';
    }
    return [
        'provider'              => $provider,
        'provider_name'         => $provider,
        'url'                   => $config['url'] ?? DEFAULT_GOLD_PRICE_URL,                // gold-api.com
        'base_url'              => rtrim((string) ($config['base_url'] ?? DEFAULT_GOLDAPI_DEV_BASE_URL), '/'),   // goldapi.dev
        'api_key'               => (string) ($config['api_key'] ?? ''),
        'refresh_minutes'       => max(1, (int) ($config['refresh_minutes'] ?? DEFAULT_REFRESH_MINUTES)),
        'usd_to_bhd'            => (string) ($config['usd_to_bhd'] ?? DEFAULT_USD_TO_BHD),
        'max_requests_per_hour' => max(1, (int) ($config['max_requests_per_hour'] ?? DEFAULT_MAX_REQUESTS_PER_HOUR)),
    ];
}

/* ---------- HTTP ---------- */

/**
 * GET request used for every provider call.
 * Returns ['status' => int (0 = no answer), 'headers' => [lowercase name => value], 'body' => string, 'error' => ?string].
 */
function gold_price_http_get(string $url, array $headers): array
{
    $response_headers = [];
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_USERAGENT      => 'Musagh/1.0',
        CURLOPT_HEADERFUNCTION => function ($curl, string $line) use (&$response_headers) {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $response_headers[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return strlen($line);
        },
    ]);
    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $curl_error = curl_error($curl);
    curl_close($curl);

    if ($body === false) {
        return ['status' => 0, 'headers' => [], 'body' => '', 'error' => $curl_error];
    }
    return ['status' => $status, 'headers' => $response_headers, 'body' => (string) $body, 'error' => null];
}

/* ---------- gold-api.com (original provider) ---------- */

/**
 * Asks gold-api.com for the current gold price.
 * Returns ['usd_per_ounce' => float, 'updated_at' => 'ISO time'] or ['error' => message].
 */
function fetch_gold_price_from_provider(string $url, string $api_key = ''): array
{
    $headers = ['Accept: application/json'];
    if ($api_key !== '') {
        $headers[] = 'x-api-key: ' . $api_key;   // Sent from the server only, never to the browser
    }
    $response = gold_price_http_get($url, $headers);
    if ($response['status'] === 0) {
        return ['error' => 'Connection failed: ' . $response['error']];
    }
    if ($response['status'] !== 200) {
        return ['error' => 'Provider answered HTTP ' . $response['status'], 'http_status' => $response['status']];
    }
    return read_provider_response($response['body']);
}

/** Checks gold-api.com's JSON carefully before trusting it. */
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

/* ---------- goldapi.dev ---------- */

/**
 * Turns a refused or failed goldapi.dev call into an error code and a back-off time.
 * Returns ['error_code', 'http_status', 'retry_after_seconds', 'detail'].
 */
function classify_goldapi_dev_failure(array $response): array
{
    $status = $response['status'];
    $data = json_decode($response['body'], true);
    $detail = is_array($data) && is_string($data['error'] ?? null) ? substr($data['error'], 0, 60) : '';

    if ($status === 0) {
        $code = 'PROVIDER_UNREACHABLE';
        $detail = substr((string) $response['error'], 0, 120);
    } elseif ($status === 429) {
        $code = 'PROVIDER_RATE_LIMITED';
    } elseif ($status === 401 || $status === 403) {
        $code = 'PROVIDER_AUTH_FAILED';
    } elseif ($status === 400 || $status === 404) {
        $code = 'PROVIDER_REQUEST_REJECTED';
    } else {
        $code = 'PROVIDER_UNAVAILABLE';   // 5xx (e.g. 503 prices_unavailable) or anything unexpected
    }

    $retry_after = GOLD_PRICE_BACKOFF_SECONDS[$code];
    if ($code === 'PROVIDER_RATE_LIMITED') {
        $retry_after = read_retry_after_seconds($response['headers']) ?? $retry_after;
    }
    return [
        'error_code'          => $code,
        'http_status'         => $status === 0 ? null : $status,
        'retry_after_seconds' => min(MAX_RETRY_AFTER_SECONDS, max(MIN_SECONDS_BETWEEN_FETCHES, $retry_after)),
        'detail'              => $detail,
    ];
}

/** Seconds to wait from a Retry-After header (seconds or HTTP date) or X-RateLimit-Reset (Unix time). */
function read_retry_after_seconds(array $headers): ?int
{
    $retry_after = $headers['retry-after'] ?? null;
    if ($retry_after !== null) {
        if (ctype_digit($retry_after)) {
            return (int) $retry_after;
        }
        $time = strtotime($retry_after);
        if ($time !== false) {
            return max(0, $time - time());
        }
    }
    $reset = $headers['x-ratelimit-reset'] ?? null;
    if ($reset !== null && ctype_digit($reset)) {
        return max(0, (int) $reset - time());
    }
    return null;
}

/** A JSON number (int or float) that is greater than zero, or null. */
function read_positive_number($value): ?float
{
    return (is_int($value) || is_float($value)) && $value > 0 ? (float) $value : null;
}

/**
 * Checks the /karat?currency=BHD answer.
 * Returns ['fils_per_gram' => [24 => int, 22 => ..., 14 => ...], 'updated_at' => ISO] or ['error' => message].
 */
function read_goldapi_dev_karat_response(string $body): array
{
    $data = json_decode($body, true);
    if (!is_array($data)) {
        return ['error' => 'Response is not JSON'];
    }
    if (($data['currency'] ?? '') !== 'BHD') {
        return ['error' => 'Response is not in BHD'];
    }
    if (!is_array($data['karats'] ?? null)) {
        return ['error' => 'Karat list is missing'];
    }

    $fils_per_gram = [];
    foreach ($data['karats'] as $entry) {
        $karat = is_array($entry) ? ($entry['karat'] ?? null) : null;
        $gram = is_array($entry) ? read_positive_number($entry['gram'] ?? null) : null;
        if (is_int($karat) && in_array($karat, DISPLAY_KARATS, true) && $gram !== null) {
            $fils_per_gram[$karat] = (int) round($gram * 1000);
        }
    }
    foreach (DISPLAY_KARATS as $karat) {
        if (!isset($fils_per_gram[$karat])) {
            return ['error' => "Price for {$karat}K is missing"];
        }
    }

    $rate_24k = $fils_per_gram[24];
    if ($rate_24k < PLAUSIBLE_BHD_FILS_PER_GRAM_24K[0] || $rate_24k > PLAUSIBLE_BHD_FILS_PER_GRAM_24K[1]) {
        return ['error' => '24K price is outside the plausible range'];
    }
    foreach (DISPLAY_KARATS as $karat) {
        $expected = $rate_24k * $karat / 24;
        if (abs($fils_per_gram[$karat] - $expected) > $expected * KARAT_PURITY_TOLERANCE) {
            return ['error' => "{$karat}K price does not match its purity"];
        }
    }

    $updated_at = strtotime((string) ($data['updatedAt'] ?? ''));
    if ($updated_at === false) {
        return ['error' => 'Update time is missing'];
    }
    if ($updated_at > time() + 600) {
        return ['error' => 'Update time is in the future'];
    }

    $ordered = [];
    foreach (DISPLAY_KARATS as $karat) {
        $ordered[$karat] = $fils_per_gram[$karat];
    }
    return ['fils_per_gram' => $ordered, 'updated_at' => gmdate('c', $updated_at)];
}

/** Checks the /price/XAU/USD answer. Returns ['usd_per_ounce' => float] or ['error' => message]. */
function read_goldapi_dev_usd_response(string $body): array
{
    $data = json_decode($body, true);
    if (!is_array($data)) {
        return ['error' => 'Response is not JSON'];
    }
    if (($data['symbol'] ?? '') !== 'XAU' || ($data['currency'] ?? '') !== 'USD' || ($data['unit'] ?? '') !== 'oz') {
        return ['error' => 'Response is not XAU in USD per ounce'];
    }
    $price = read_positive_number($data['price'] ?? null);
    if ($price === null) {
        return ['error' => 'Price is missing'];
    }
    if ($price < PLAUSIBLE_USD_PER_OUNCE[0] || $price > PLAUSIBLE_USD_PER_OUNCE[1]) {
        return ['error' => 'Price is outside the plausible range'];
    }
    return ['usd_per_ounce' => $price];
}

/**
 * BHD conversion check: the provider's 24K BHD price must agree with USD x the official peg.
 * Returns null when they agree, or an error message.
 */
function check_bhd_conversion(int $fils_per_gram_24k, float $usd_per_ounce, string $usd_to_bhd): ?string
{
    $expected = convert_usd_per_ounce_to_fils_per_gram($usd_per_ounce, $usd_to_bhd);
    if ($expected <= 0 || abs($fils_per_gram_24k - $expected) > $expected * BHD_CROSS_CHECK_TOLERANCE) {
        return "BHD price {$fils_per_gram_24k} fils/g does not match USD {$usd_per_ounce}/oz x {$usd_to_bhd} ({$expected} fils/g)";
    }
    return null;
}

/** The USD -> BHD rate the provider actually used (for display), from its own two answers. */
function implied_usd_to_bhd(int $fils_per_gram_24k, float $usd_per_ounce): string
{
    return number_format($fils_per_gram_24k * GRAMS_PER_TROY_OUNCE / ($usd_per_ounce * 1000), 6, '.', '');
}

/**
 * Asks goldapi.dev for BHD per gram (5 karats) and the USD spot price, and checks both.
 * $http_get: function (string $url, array $headers): array, like gold_price_http_get (tests pass a fake one).
 *
 * Returns an outcome:
 *   success: ['ok' => true,  'requests_made', 'http_status', 'requests_remaining', 'prices' => [...]]
 *   failure: ['ok' => false, 'requests_made', 'http_status', 'requests_remaining', 'error_code', 'retry_after_seconds', 'detail']
 */
function fetch_goldapi_dev_prices(array $settings, callable $http_get): array
{
    $outcome = ['ok' => false, 'requests_made' => 0, 'http_status' => null, 'requests_remaining' => null];
    if ($settings['api_key'] === '') {
        return $outcome + ['error_code' => 'NOT_CONFIGURED', 'retry_after_seconds' => GOLD_PRICE_BACKOFF_SECONDS['NOT_CONFIGURED'],
                           'detail' => 'api_key is empty in config.local.php'];
    }
    $headers = ['Accept: application/json', 'X-API-Key: ' . $settings['api_key']];   // Server-side only

    $answers = [];
    foreach (['karat' => $settings['base_url'] . '/karat?currency=BHD', 'usd' => $settings['base_url'] . '/price/XAU/USD'] as $name => $url) {
        $response = $http_get($url, $headers);
        $outcome['requests_made']++;
        $outcome['http_status'] = $response['status'] === 0 ? null : $response['status'];
        $remaining = $response['headers']['x-ratelimit-remaining'] ?? null;
        if ($remaining !== null && ctype_digit($remaining)) {
            $outcome['requests_remaining'] = (int) $remaining;
        }
        if ($response['status'] !== 200) {
            $failure = classify_goldapi_dev_failure($response);
            return array_merge($outcome, $failure, ['http_status' => $failure['http_status']]);
        }
        $answers[$name] = $response['body'];
    }

    $karats = read_goldapi_dev_karat_response($answers['karat']);
    $usd = isset($karats['error']) ? [] : read_goldapi_dev_usd_response($answers['usd']);
    $problem = $karats['error'] ?? $usd['error']
        ?? check_bhd_conversion($karats['fils_per_gram'][24], $usd['usd_per_ounce'], $settings['usd_to_bhd']);
    if ($problem !== null) {
        return $outcome + ['error_code' => 'INVALID_RESPONSE', 'retry_after_seconds' => GOLD_PRICE_BACKOFF_SECONDS['INVALID_RESPONSE'],
                           'detail' => $problem];
    }

    $outcome['ok'] = true;
    $outcome['prices'] = [
        'fils_per_gram' => $karats['fils_per_gram'],
        'usd_per_ounce' => $usd['usd_per_ounce'],
        'usd_to_bhd'    => implied_usd_to_bhd($karats['fils_per_gram'][24], $usd['usd_per_ounce']),
        'updated_at'    => $karats['updated_at'],
    ];
    return $outcome;
}

/** gold-api.com wrapped in the same outcome format (24K only, converted at the peg). */
function fetch_gold_api_com_prices(array $settings): array
{
    $price = fetch_gold_price_from_provider($settings['url'], $settings['api_key']);
    $outcome = ['ok' => false, 'requests_made' => 1, 'http_status' => $price['http_status'] ?? null, 'requests_remaining' => null];
    if (isset($price['error'])) {
        return $outcome + ['error_code' => 'PROVIDER_UNAVAILABLE', 'retry_after_seconds' => MIN_SECONDS_BETWEEN_FETCHES,
                           'detail' => $price['error']];
    }
    $outcome['ok'] = true;
    $outcome['http_status'] = 200;
    $outcome['prices'] = [
        'fils_per_gram' => [24 => convert_usd_per_ounce_to_fils_per_gram($price['usd_per_ounce'], $settings['usd_to_bhd'])],
        'usd_per_ounce' => $price['usd_per_ounce'],
        'usd_to_bhd'    => $settings['usd_to_bhd'],
        'updated_at'    => $price['updated_at'],
    ];
    return $outcome;
}

/* ---------- Saving and reading rates ---------- */

/** Runs $work inside a transaction, unless the caller already opened one (then it is part of that). */
function run_in_gold_rate_transaction(PDO $database, callable $work)
{
    if ($database->inTransaction()) {
        return $work();
    }
    $database->beginTransaction();
    try {
        $result = $work();
        $database->commit();
        return $result;
    } catch (Throwable $error) {
        $database->rollBack();
        throw $error;
    }
}

/** Records one provider call (successful or not). Returns the attempt id. */
function record_fetch_attempt(PDO $database, array $settings, array $outcome, int $now): int
{
    $statement = $database->prepare(
        'INSERT INTO gold_price_fetch_attempts
             (attempted_at, provider, requests_made, succeeded, http_status, error_code, next_allowed_at, requests_remaining)
         VALUES (:attempted_at, :provider, :requests_made, :succeeded, :http_status, :error_code, :next_allowed_at, :requests_remaining)
         RETURNING id'
    );
    $statement->execute([
        'attempted_at'       => gmdate('c', $now),
        'provider'           => $settings['provider_name'],
        'requests_made'      => $outcome['requests_made'],
        'succeeded'          => $outcome['ok'] ? 'true' : 'false',
        'http_status'        => $outcome['http_status'],
        'error_code'         => $outcome['ok'] ? null : $outcome['error_code'],
        'next_allowed_at'    => $outcome['ok'] ? null : gmdate('c', $now + $outcome['retry_after_seconds']),
        'requests_remaining' => $outcome['requests_remaining'],
    ]);
    return (int) $statement->fetchColumn();
}

/** Saves one row per karat from one checked provider answer. */
function save_gold_prices(PDO $database, array $prices, array $settings, ?int $fetch_attempt_id): void
{
    $statement = $database->prepare(
        "INSERT INTO gold_rates (karat, currency, unit, price_per_unit_fils, source,
                                 spot_usd_per_ounce, usd_to_bhd, provider_updated_at, fetch_attempt_id)
         VALUES (:karat, 'BHD', 'g', :fils, :source, :usd, :usd_to_bhd, :provider_updated_at, :fetch_attempt_id)"
    );
    // 24K last, so it is the newest row (get_latest_gold_rate() reads the 24K row)
    $karats = array_reverse(array_keys($prices['fils_per_gram']));
    foreach ($karats as $karat) {
        $statement->execute([
            'karat'               => $karat,
            'fils'                => $prices['fils_per_gram'][$karat],
            'source'              => $settings['provider_name'],
            'usd'                 => number_format($prices['usd_per_ounce'], 4, '.', ''),
            'usd_to_bhd'          => $prices['usd_to_bhd'],
            'provider_updated_at' => $prices['updated_at'],
            'fetch_attempt_id'    => $fetch_attempt_id,
        ]);
    }
}

/** Original single-rate save (24K from gold-api.com), kept for compatibility. */
function save_gold_rate(PDO $database, array $price, array $settings): void
{
    save_gold_prices($database, [
        'fils_per_gram' => [24 => convert_usd_per_ounce_to_fils_per_gram($price['usd_per_ounce'], $settings['usd_to_bhd'])],
        'usd_per_ounce' => $price['usd_per_ounce'],
        'usd_to_bhd'    => $settings['usd_to_bhd'],
        'updated_at'    => $price['updated_at'],
    ], $settings, null);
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

/** The provider's own per-karat prices saved together with this 24K rate: [karat => fils]. */
function get_provider_karat_prices(?array $rate): array
{
    if ($rate === null || $rate['fetch_attempt_id'] === null) {
        return [(int) ($rate['karat'] ?? 24) => (int) ($rate['price_per_unit_fils'] ?? 0)];
    }
    $statement = get_database_connection()->prepare(
        "SELECT karat, price_per_unit_fils FROM gold_rates
          WHERE fetch_attempt_id = :id AND currency = 'BHD' AND unit = 'g'"
    );
    $statement->execute(['id' => $rate['fetch_attempt_id']]);
    $prices = [];
    foreach ($statement->fetchAll() as $row) {
        $prices[(int) $row['karat']] = (int) $row['price_per_unit_fils'];
    }
    return $prices;
}

function get_latest_fetch_attempt(): ?array
{
    $row = get_database_connection()->query(
        'SELECT * FROM gold_price_fetch_attempts ORDER BY attempted_at DESC, id DESC LIMIT 1'
    )->fetch();
    return $row === false ? null : $row;
}

/** Provider calls made since the start of the current clock hour (the provider's quota window). */
function count_requests_this_hour(int $now): int
{
    $statement = get_database_connection()->prepare(
        'SELECT COALESCE(SUM(requests_made), 0) FROM gold_price_fetch_attempts WHERE attempted_at >= :hour_start'
    );
    $statement->execute(['hour_start' => gmdate('Y-m-d\TH:00:00\Z', $now)]);
    return (int) $statement->fetchColumn();
}

/** Provider calls one refresh makes. */
function requests_per_refresh(array $settings): int
{
    return $settings['provider'] === 'goldapi.dev' ? 2 : 1;
}

/**
 * Why a provider call is not allowed right now (null = allowed).
 * 'TOO_SOON' | 'BACKING_OFF' (Retry-After or error back-off) | 'HOURLY_LIMIT'
 */
function get_fetch_block_reason(array $settings, int $now): ?string
{
    $last = get_latest_fetch_attempt();
    if ($last !== null) {
        if ($now - strtotime($last['attempted_at']) < MIN_SECONDS_BETWEEN_FETCHES) {
            return 'TOO_SOON';
        }
        if ($last['next_allowed_at'] !== null && $now < strtotime($last['next_allowed_at'])) {
            return 'BACKING_OFF';
        }
    }
    if (count_requests_this_hour($now) + requests_per_refresh($settings) > $settings['max_requests_per_hour']) {
        return 'HOURLY_LIMIT';
    }
    return null;
}

/**
 * Fetches a new rate when the saved one is older than the refresh interval (or when $force is true).
 * $slack_seconds lets the scheduled task (every 10 minutes) fetch a rate that is a few seconds short of due.
 * $settings and $http_get are only passed by tests.
 * Returns null on success / nothing to do, or an error code when the provider failed.
 */
function refresh_gold_rate_if_due(bool $force = false, int $slack_seconds = 0, ?array $settings = null, ?callable $http_get = null): ?string
{
    $settings ??= get_gold_price_settings();
    $http_get ??= 'gold_price_http_get';
    $database = get_database_connection();

    $latest = get_latest_gold_rate();
    $age_seconds = $latest === null ? PHP_INT_MAX : time() - strtotime($latest['fetched_at']);
    $minimum_age = $force ? MIN_SECONDS_BETWEEN_FETCHES : max(0, $settings['refresh_minutes'] * 60 - $slack_seconds);
    if ($age_seconds < $minimum_age) {
        return null;
    }

    // Only one request at a time talks to the provider (others simply use the saved rate).
    $got_lock = (bool) $database->query('SELECT pg_try_advisory_lock(424242)')->fetchColumn();
    if (!$got_lock) {
        return null;
    }
    try {
        $now = time();
        if (get_fetch_block_reason($settings, $now) !== null) {
            return null;
        }

        $outcome = $settings['provider'] === 'goldapi.dev'
            ? fetch_goldapi_dev_prices($settings, $http_get)
            : fetch_gold_api_com_prices($settings);

        if (!$outcome['ok']) {
            // Never log the API key: only the error code, HTTP status and the provider's short error text.
            error_log('Gold price fetch failed (' . $settings['provider_name'] . '): ' . $outcome['error_code']
                . ' HTTP ' . ($outcome['http_status'] ?? '-') . ' ' . $outcome['detail']);
            record_fetch_attempt($database, $settings, $outcome, $now);
            return $outcome['error_code'];
        }

        run_in_gold_rate_transaction($database, function () use ($database, $settings, $outcome, $now) {
            $attempt_id = record_fetch_attempt($database, $settings, $outcome, $now);
            save_gold_prices($database, $outcome['prices'], $settings, $attempt_id);
        });
        return null;
    } finally {
        $database->query('SELECT pg_advisory_unlock(424242)');
    }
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

/**
 * True when the provider's latest call failed after the shown price was saved,
 * i.e. the shown price is the last good one and may not be current.
 */
function is_provider_failing(?array $rate, ?array $last_attempt): bool
{
    if ($last_attempt === null || $last_attempt['succeeded']) {
        return false;
    }
    return $rate === null || strtotime($last_attempt['attempted_at']) >= strtotime($rate['fetched_at']);
}

/** Everything the browser needs to show the rate panel (no secrets). */
function describe_gold_rate(?array $rate, int $max_age_hours, ?string $last_error = null): array
{
    $settings = get_gold_price_settings();
    $provider_failing = is_provider_failing($rate, get_latest_fetch_attempt());
    $status = get_gold_rate_status($rate, $max_age_hours);

    // "Current" = refreshed on schedule (allowing one missed refresh) and the provider is answering.
    $is_current = $rate !== null && $status === 'fresh' && !$provider_failing && $last_error === null
        && time() - strtotime($rate['fetched_at']) <= ($settings['refresh_minutes'] * 2 + 1) * 60;

    $description = [
        'status'          => $status,
        'is_current'      => $is_current,
        'max_age_hours'   => $max_age_hours,
        'refresh_minutes' => $settings['refresh_minutes'],
        'last_error'      => $last_error === null && !$provider_failing ? null : 'PROVIDER_UNAVAILABLE',
        'karats'          => DISPLAY_KARATS,
        'rate'            => null,
    ];
    if ($rate === null) {
        return $description;
    }

    // Used by every price calculation: 24K x karat / 24 (unchanged).
    $rate_24k = (int) $rate['price_per_unit_fils'];
    $per_karat = [];
    foreach (KARATS as $karat) {
        $per_karat[(string) $karat] = karat_rate_from_24k($rate_24k, $karat);
    }

    // Shown on the Gold Prices page: the provider's own price per karat when it gave one.
    $provider_prices = get_provider_karat_prices($rate);
    $display = [];
    $display_derived = [];
    foreach (DISPLAY_KARATS as $karat) {
        $from_provider = isset($provider_prices[$karat]);
        $display[(string) $karat] = $from_provider ? $provider_prices[$karat] : round_div($rate_24k * $karat, 24);
        $display_derived[(string) $karat] = !$from_provider;
    }

    $description['rate'] = [
        'fils_per_gram'         => $per_karat,
        'display_fils_per_gram' => $display,
        'display_derived'       => $display_derived,
        'spot_usd_per_ounce'    => $rate['spot_usd_per_ounce'],
        'usd_to_bhd'            => $rate['usd_to_bhd'],
        'source'                => $rate['source'],
        'attribution_url'       => $rate['source'] === 'goldapi.dev' ? GOLDAPI_DEV_ATTRIBUTION_URL : null,
        'provider_updated_at'   => $rate['provider_updated_at'] === null ? null : gmdate('c', strtotime($rate['provider_updated_at'])),
        'fetched_at'            => gmdate('c', strtotime($rate['fetched_at'])),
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

/**
 * Recorded price history for the Gold Prices chart (read only): the last SAVED price of each hour, per karat, for the
 * last $days days, as [karat => [[ISO time, fils per gram], ...]] oldest first. Only karats with saved rows appear;
 * nothing is estimated or filled in (the page derives other karats from 24K with the same display rule, and says so).
 */
function list_gold_rate_history(int $days = 30): array
{
    $statement = get_database_connection()->prepare(
        "SELECT DISTINCT ON (karat, date_trunc('hour', fetched_at)) karat, fetched_at, price_per_unit_fils
           FROM gold_rates
          WHERE currency = 'BHD' AND unit = 'g' AND fetched_at >= now() - make_interval(days => :days)
          ORDER BY karat, date_trunc('hour', fetched_at), fetched_at DESC, id DESC"
    );
    $statement->execute(['days' => max(1, min(365, $days))]);
    $history = [];
    foreach ($statement->fetchAll() as $row) {
        $history[(int) $row['karat']][] = [gmdate('c', strtotime($row['fetched_at'])), (int) $row['price_per_unit_fils']];
    }
    return $history;
}
