<?php
/*
 * Live gold prices (goldapi.dev): response checks, all karats, BHD conversion, storage and
 * retrieval, the automatic update rules, rate limits and the fallback when the provider is down.
 *
 * Run:  C:\xampp\php\php.exe musagh-php/tests/gold_prices_test.php
 * (Needs the database; the web server is not needed.)
 *
 * - Parts 1-2 use made-up provider answers and never touch the network.
 * - Part 3 saves made-up prices INSIDE A TRANSACTION THAT IS ROLLED BACK, so no invented price is
 *   ever left in the database (the app must only use real prices).
 * - Part 4 talks to the real goldapi.dev: a call with a wrong key (expects 401), and, when an API key
 *   is set in config.local.php, a real fetch of all karats in BHD (2 requests, nothing saved).
 */

require_once __DIR__ . '/test_helpers.php';
require_once __DIR__ . '/../src/gold_rates.php';

const TEST_KEY = 'test-key-must-never-leak';

/* ---------- Made-up provider answers ---------- */

function fake_settings(array $changes = []): array
{
    return $changes + [
        'provider' => 'goldapi.dev', 'provider_name' => 'goldapi.dev', 'url' => '', 'base_url' => 'https://goldapi.dev/api/v1',
        'api_key' => TEST_KEY, 'refresh_minutes' => 10, 'usd_to_bhd' => '0.376', 'max_requests_per_hour' => 80,
    ];
}

/** BHD per gram for each karat, from a USD price per ounce, the way the provider would answer. */
function fake_karat_body(float $usd_per_ounce = 4000.0, array $override = [], array $drop = []): string
{
    $gram_24k = $usd_per_ounce * 0.376 / GRAMS_PER_TROY_OUNCE;
    $purity = [24 => 1, 22 => 0.9166, 21 => 0.875, 18 => 0.75, 14 => 0.5833];
    $karats = [];
    foreach ($purity as $karat => $ratio) {
        if (!in_array($karat, $drop, true)) {
            $karats[] = ['karat' => $karat, 'gram' => $override[$karat] ?? round($gram_24k * $ratio, 4)];
        }
    }
    return json_encode(['currency' => 'BHD', 'karats' => $karats, 'updatedAt' => date('c', time() - 60)]);
}

function fake_usd_body(float $usd_per_ounce = 4000.0, array $changes = []): string
{
    return json_encode($changes + ['symbol' => 'XAU', 'name' => 'Gold', 'currency' => 'USD', 'unit' => 'oz',
        'price' => $usd_per_ounce, 'gram' => round($usd_per_ounce / GRAMS_PER_TROY_OUNCE, 4), 'karat' => 24, 'updatedAt' => date('c')]);
}

/**
 * A fake HTTP client. $answers: list of [status, body, headers] returned in order.
 * Records every call in $calls (url and headers) so tests can check what was sent.
 */
function fake_http(array $answers, ?array &$calls)
{
    $calls = [];
    return function (string $url, array $headers) use (&$answers, &$calls) {
        $calls[] = ['url' => $url, 'headers' => $headers];
        [$status, $body, $response_headers] = array_shift($answers) ?? [0, '', []];
        return ['status' => $status, 'headers' => $response_headers, 'body' => $body, 'error' => $status === 0 ? 'Could not connect' : null];
    };
}

function good_answers(float $usd = 4000.0): array
{
    return [[200, fake_karat_body($usd), ['x-ratelimit-remaining' => '97']], [200, fake_usd_body($usd), ['x-ratelimit-remaining' => '96']]];
}

/* ---------- 1. Reading and checking provider answers ---------- */

echo "1. Provider answers, all karats and BHD conversion\n";

$outcome = fetch_goldapi_dev_prices(fake_settings(), fake_http(good_answers(), $calls));
check('a valid answer is accepted', $outcome['ok'] === true);
check('prices are returned for 24K, 22K, 21K, 18K and 14K', $outcome['ok'] && array_keys($outcome['prices']['fils_per_gram']) === [24, 22, 21, 18, 14]);
$expected_24k = convert_usd_per_ounce_to_fils_per_gram(4000.0, '0.376');
check("24K = USD 4000/oz x 0.376 / 31.1034768 = {$expected_24k} fils/g", $outcome['prices']['fils_per_gram'][24] === $expected_24k);
check('21K = the provider\'s own 21K price (87.5%)', $outcome['prices']['fils_per_gram'][21] === (int) round(round(4000 * 0.376 / GRAMS_PER_TROY_OUNCE * 0.875, 4) * 1000));
check('14K = the provider\'s own 14K price (58.33%)', $outcome['prices']['fils_per_gram'][14] === (int) round(round(4000 * 0.376 / GRAMS_PER_TROY_OUNCE * 0.5833, 4) * 1000));
check('the USD -> BHD rate the provider used is about 0.376', abs((float) $outcome['prices']['usd_to_bhd'] - 0.376) < 0.0005);
check('two requests: /karat?currency=BHD and /price/XAU/USD', count($calls) === 2
    && $calls[0]['url'] === 'https://goldapi.dev/api/v1/karat?currency=BHD' && $calls[1]['url'] === 'https://goldapi.dev/api/v1/price/XAU/USD');
check('the API key is sent in the X-API-Key header (server to provider only)', in_array('X-API-Key: ' . TEST_KEY, $calls[0]['headers'], true));
check('the X-RateLimit-Remaining header is recorded', $outcome['requests_remaining'] === 96);

check('BHD check: provider BHD that matches USD x 0.376 is accepted', check_bhd_conversion($expected_24k, 4000.0, '0.376') === null);
check('BHD check: a price 1% away from USD x 0.376 is rejected', check_bhd_conversion((int) round($expected_24k * 1.01), 4000.0, '0.376') !== null);
check('BHD check: a price in USD instead of BHD is rejected', check_bhd_conversion((int) round(4000 / GRAMS_PER_TROY_OUNCE * 1000), 4000.0, '0.376') !== null);

$invalid = [
    'a missing 14K price'                => [fake_karat_body(4000, [], [14]), fake_usd_body()],
    'a missing 24K price'                => [fake_karat_body(4000, [], [24]), fake_usd_body()],
    'prices in another currency'         => [str_replace('"BHD"', '"USD"', fake_karat_body()), fake_usd_body()],
    'a 21K price that does not match its purity' => [fake_karat_body(4000, [21 => 50.0]), fake_usd_body()],
    'a zero price'                       => [fake_karat_body(4000, [18 => 0]), fake_usd_body()],
    'a price given as text'              => [fake_karat_body(4000, [22 => '44.1']), fake_usd_body()],
    'an implausible 24K price'           => [fake_karat_body(40), fake_usd_body(40)],
    'a broken (HTML) answer'             => ['<html>error</html>', fake_usd_body()],
    'an update time in the future'       => [str_replace(date('c', time() - 60), date('c', time() + 86400), fake_karat_body()), fake_usd_body()],
    'a USD answer in another unit'       => [fake_karat_body(), fake_usd_body(4000, ['unit' => 'lb'])],
    'BHD prices that do not match the USD price' => [fake_karat_body(4000), fake_usd_body(4400)],
];
foreach ($invalid as $what => [$karat_body, $usd_body]) {
    $outcome = fetch_goldapi_dev_prices(fake_settings(), fake_http([[200, $karat_body, []], [200, $usd_body, []]], $calls));
    check("{$what} is rejected (INVALID_RESPONSE)", $outcome['ok'] === false && $outcome['error_code'] === 'INVALID_RESPONSE');
}

/* ---------- 2. Provider errors and rate limits ---------- */

echo "\n2. Provider errors and rate limits\n";

$cases = [
    ['401 invalid key',        [401, '{"error":"invalid_api_key"}', []],                    'PROVIDER_AUTH_FAILED', 1800],
    ['403 key disabled',       [403, '{"error":"key_disabled"}', []],                       'PROVIDER_AUTH_FAILED', 1800],
    ['400 unknown currency',   [400, '{"error":"unknown_currency_or_unavailable"}', []],    'PROVIDER_REQUEST_REJECTED', 1800],
    ['429 with Retry-After',   [429, '{"error":"rate_limit_exceeded"}', ['retry-after' => '120']], 'PROVIDER_RATE_LIMITED', 120],
    ['429 with only X-RateLimit-Reset', [429, '{"error":"rate_limit_exceeded"}', ['x-ratelimit-reset' => (string) (time() + 900)]], 'PROVIDER_RATE_LIMITED', 900],
    ['429 without headers',    [429, 'Too Many Requests', []],                              'PROVIDER_RATE_LIMITED', 300],
    ['503 prices unavailable', [503, '{"error":"prices_unavailable"}', []],                 'PROVIDER_UNAVAILABLE', 120],
    ['no answer (network)',    [0, '', []],                                                 'PROVIDER_UNREACHABLE', 60],
];
foreach ($cases as [$what, $answer, $code, $wait]) {
    $outcome = fetch_goldapi_dev_prices(fake_settings(), fake_http([$answer], $calls));
    check("{$what} -> {$code}, wait {$wait}s", $outcome['ok'] === false && $outcome['error_code'] === $code
        && abs($outcome['retry_after_seconds'] - $wait) <= 2 && count($calls) === 1);
    check("{$what}: the error details never contain the API key", !str_contains(json_encode($outcome), TEST_KEY));
}
$outcome = fetch_goldapi_dev_prices(fake_settings(), fake_http([[429, '', ['retry-after' => '86400']]], $calls));
check('a very long Retry-After is capped at 1 hour', $outcome['retry_after_seconds'] === MAX_RETRY_AFTER_SECONDS);
$outcome = fetch_goldapi_dev_prices(fake_settings(['api_key' => '']), fake_http(good_answers(), $calls));
check('without an API key nothing is sent to the provider (NOT_CONFIGURED)', $outcome['error_code'] === 'NOT_CONFIGURED' && $calls === []);

/* ---------- 3. Storage, automatic updates and fallback (rolled back) ---------- */

echo "\n3. Storage, automatic updates and fallback (inside a transaction that is rolled back)\n";

$database = get_database_connection();
$counts_before = $database->query('SELECT (SELECT COUNT(*) FROM gold_rates) || \'/\' || (SELECT COUNT(*) FROM gold_price_fetch_attempts)')->fetchColumn();
$real_latest = get_latest_gold_rate();

/** Moves every saved rate and provider call back in time (inside the test transaction only). */
function move_back_in_time(PDO $database, int $seconds, bool $clear_back_off = true): void
{
    $database->exec("UPDATE gold_rates SET fetched_at = fetched_at - interval '{$seconds} seconds'");
    $database->exec("UPDATE gold_price_fetch_attempts SET attempted_at = attempted_at - interval '{$seconds} seconds'"
        . ($clear_back_off ? ', next_allowed_at = NULL' : ", next_allowed_at = next_allowed_at - interval '{$seconds} seconds'"));
}

$database->beginTransaction();
try {
    move_back_in_time($database, 7200);   // Older real data must not block the test

    // Storage and retrieval
    $error = refresh_gold_rate_if_due(true, 0, fake_settings(), fake_http(good_answers(4100.0), $calls));
    $latest = get_latest_gold_rate();
    $saved = get_provider_karat_prices($latest);
    check('a forced refresh saves the new price', $error === null && count($calls) === 2
        && (int) $latest['price_per_unit_fils'] === convert_usd_per_ounce_to_fils_per_gram(4100.0, '0.376'));
    check('one row per karat is stored (24K, 22K, 21K, 18K, 14K), linked to one provider call', count($saved) === 5
        && array_diff(DISPLAY_KARATS, array_keys($saved)) === []);
    check('the source, USD spot price, conversion rate and update time are stored', $latest['source'] === 'goldapi.dev'
        && abs((float) $latest['spot_usd_per_ounce'] - 4100.0) < 0.001 && abs((float) $latest['usd_to_bhd'] - 0.376) < 0.0005
        && $latest['provider_updated_at'] !== null);
    $attempt = get_latest_fetch_attempt();
    check('the provider call is recorded as successful (2 requests)', $attempt['succeeded'] === true && (int) $attempt['requests_made'] === 2
        && (int) $attempt['id'] === (int) $latest['fetch_attempt_id']);

    $shown = describe_gold_rate($latest, 24);
    check('the page shows the provider\'s price for all 5 karats', array_keys($shown['rate']['display_fils_per_gram']) === [24, 22, 21, 18, 14]
        && $shown['rate']['display_fils_per_gram']['14'] === $saved[14] && !in_array(true, $shown['rate']['display_derived'], true));
    check('calculations still use 24K x karat / 24 (unchanged), 4 item karats only',
        array_keys($shown['rate']['fils_per_gram']) === [24, 22, 21, 18]
        && $shown['rate']['fils_per_gram']['21'] === karat_rate_from_24k((int) $latest['price_per_unit_fils'], 21));
    check('the new price is fresh and current', $shown['status'] === 'fresh' && $shown['is_current'] === true && $shown['last_error'] === null);
    check('the goldapi.dev link is given for the attribution', $shown['rate']['attribution_url'] === 'https://goldapi.dev');
    check('nothing secret is in what the browser gets', !str_contains(json_encode($shown), TEST_KEY) && !str_contains(json_encode($shown), '/api/v1'));

    // Automatic update rules
    $error = refresh_gold_rate_if_due(false, 0, fake_settings(), fake_http(good_answers(), $calls));
    check('a fresh price is not fetched again (no provider call)', $error === null && $calls === []);
    $error = refresh_gold_rate_if_due(true, 0, fake_settings(), fake_http(good_answers(), $calls));
    check('"Refresh" right after a call is ignored (at most every 30 seconds)', $error === null && $calls === []);

    move_back_in_time($database, 9 * 60 + 30);
    refresh_gold_rate_if_due(false, 0, fake_settings(), fake_http(good_answers(), $calls));
    check('9.5 minutes old: not due yet for page requests', $calls === []);
    $before_id = get_latest_gold_rate()['id'];
    refresh_gold_rate_if_due(false, 60, fake_settings(), fake_http(good_answers(4050.0), $calls));
    check('9.5 minutes old: the 10-minute scheduled task (60 s tolerance) fetches it', count($calls) === 2 && get_latest_gold_rate()['id'] !== $before_id);

    move_back_in_time($database, 10 * 60 + 5);
    $before_id = get_latest_gold_rate()['id'];
    refresh_gold_rate_if_due(false, 0, fake_settings(), fake_http(good_answers(4060.0), $calls));
    check('10 minutes old: the next page request fetches a new price automatically', count($calls) === 2 && get_latest_gold_rate()['id'] !== $before_id);

    // Fallback when the provider is unavailable
    move_back_in_time($database, 10 * 60 + 5);
    $last_good = get_latest_gold_rate();
    $error = refresh_gold_rate_if_due(false, 0, fake_settings(), fake_http([[503, '{"error":"prices_unavailable"}', []]], $calls));
    check('provider down: the error is reported (PROVIDER_UNAVAILABLE)', $error === 'PROVIDER_UNAVAILABLE');
    check('provider down: nothing is saved and the last good price stays', get_latest_gold_rate()['id'] === $last_good['id']);
    $attempt = get_latest_fetch_attempt();
    check('provider down: the failed call is recorded with a back-off time', $attempt['succeeded'] === false
        && $attempt['error_code'] === 'PROVIDER_UNAVAILABLE' && (int) $attempt['http_status'] === 503 && $attempt['next_allowed_at'] !== null);
    $shown = describe_gold_rate(get_latest_gold_rate(), 24);
    check('provider down: the last stored prices are still shown', $shown['rate'] !== null
        && $shown['rate']['display_fils_per_gram']['24'] === (int) $last_good['price_per_unit_fils']);
    check('provider down: the page is told the prices may not be current', $shown['last_error'] === 'PROVIDER_UNAVAILABLE' && $shown['is_current'] === false);
    $shown_later = describe_gold_rate(get_latest_gold_rate(), 24, null);
    check('...also on later requests that do not call the provider', $shown_later['last_error'] === 'PROVIDER_UNAVAILABLE');

    move_back_in_time($database, 40, false);
    refresh_gold_rate_if_due(true, 0, fake_settings(), fake_http(good_answers(), $calls));
    check('during the back-off time even "Refresh" does not call the provider', $calls === []);

    // Retry-After from a 429
    move_back_in_time($database, 7200);
    refresh_gold_rate_if_due(true, 0, fake_settings(), fake_http([[429, '{"error":"rate_limit_exceeded"}', ['retry-after' => '600']]], $calls));
    move_back_in_time($database, 120, false);
    refresh_gold_rate_if_due(true, 0, fake_settings(), fake_http(good_answers(), $calls));
    check('after a 429 with Retry-After: 600, no call is made 2 minutes later', $calls === []);
    move_back_in_time($database, 500, false);
    refresh_gold_rate_if_due(true, 0, fake_settings(), fake_http(good_answers(4070.0), $calls));
    check('...and the provider is called again once the Retry-After time has passed', count($calls) === 2);

    // Recovery clears the warning
    $shown = describe_gold_rate(get_latest_gold_rate(), 24);
    check('after the provider recovers, the price is current again', $shown['is_current'] === true && $shown['last_error'] === null);

    // Hourly request limit
    move_back_in_time($database, 7200);
    if (time() % 3600 < 35) {
        sleep(36);   // The recorded call below must fall inside the current clock hour
    }
    record_fetch_attempt($database, fake_settings(), ['ok' => true, 'requests_made' => 79, 'http_status' => 200, 'requests_remaining' => null], time() - 31);
    refresh_gold_rate_if_due(true, 0, fake_settings(), fake_http(good_answers(), $calls));
    check('the hourly limit (80 requests) is never exceeded', $calls === [] && get_fetch_block_reason(fake_settings(), time()) === 'HOURLY_LIMIT');

    // A provider with no per-karat answer (gold-api.com): 14K is calculated and marked as such
    $database->exec("INSERT INTO gold_rates (karat, currency, unit, price_per_unit_fils, source, spot_usd_per_ounce, usd_to_bhd, provider_updated_at)
                     VALUES (24, 'BHD', 'g', 48000, 'gold-api.com', 3970.5, 0.376, now())");
    $shown = describe_gold_rate(get_latest_gold_rate(), 24);
    check('24K-only rates: 14K is shown as 24K x 14 / 24 and marked "calculated"', $shown['rate']['display_fils_per_gram']['14'] === 28000
        && $shown['rate']['display_derived']['14'] === true && $shown['rate']['display_derived']['24'] === false && $shown['rate']['attribution_url'] === null);
} finally {
    $database->rollBack();
}

$counts_after = $database->query('SELECT (SELECT COUNT(*) FROM gold_rates) || \'/\' || (SELECT COUNT(*) FROM gold_price_fetch_attempts)')->fetchColumn();
$latest_after = get_latest_gold_rate();
check('all test prices were rolled back (real data untouched)', $counts_after === $counts_before
    && ($latest_after['id'] ?? null) === ($real_latest['id'] ?? null));

/* ---------- 4. The real goldapi.dev ---------- */

echo "\n4. Connection to the real goldapi.dev\n";

$real = get_gold_price_settings();
$outcome = fetch_goldapi_dev_prices(fake_settings(['api_key' => 'musagh-invalid-test-key']), 'gold_price_http_get');
check('goldapi.dev is reachable and refuses a wrong key (401 -> PROVIDER_AUTH_FAILED)',
    $outcome['ok'] === false && $outcome['error_code'] === 'PROVIDER_AUTH_FAILED' && $outcome['http_status'] === 401);

if ($real['provider'] !== 'goldapi.dev' || $real['api_key'] === '') {
    echo "  SKIP  live prices: set 'provider' => 'goldapi.dev' and your 'api_key' in config/config.local.php\n";
} else {
    $outcome = fetch_goldapi_dev_prices($real, 'gold_price_http_get');
    check('with the configured key, goldapi.dev answers with valid prices', $outcome['ok'] === true);
    if ($outcome['ok']) {
        check('live: prices for 24K, 22K, 21K, 18K and 14K in BHD', array_keys($outcome['prices']['fils_per_gram']) === [24, 22, 21, 18, 14]);
        check('live: the BHD price matches USD x 0.376 (checked within 0.5%)',
            check_bhd_conversion($outcome['prices']['fils_per_gram'][24], $outcome['prices']['usd_per_ounce'], '0.376') === null);
        echo '        24K = ' . format_fils_as_bhd($outcome['prices']['fils_per_gram'][24]) . ' BHD/g, 14K = '
            . format_fils_as_bhd($outcome['prices']['fils_per_gram'][14]) . ' BHD/g, spot = $' . $outcome['prices']['usd_per_ounce']
            . '/oz, requests left this hour: ' . ($outcome['requests_remaining'] ?? '?') . "\n";
    } else {
        echo '        provider said: ' . $outcome['error_code'] . ' HTTP ' . ($outcome['http_status'] ?? '-') . ' ' . $outcome['detail'] . "\n";
    }
}

print_summary_and_exit();
