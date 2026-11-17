<?php
/*
 * GET  /api/gold-rate.php   Latest gold rate (fetches a new one first when the saved one is due).
 * POST /api/gold-rate.php   "Refresh rate" button: asks the provider now (at most every 30 seconds).
 *
 * Any signed-in account may read the rate. Prices are BHD fils per gram (1 BHD = 1000 fils):
 *   rate.fils_per_gram          24K, 22K, 21K, 18K as used by every price calculation (24K x karat / 24)
 *   rate.display_fils_per_gram  24K, 22K, 21K, 18K, 14K as given by the provider (Gold Prices page)
 *   status / is_current / last_error tell the page whether the price may not be current.
 *
 * The browser only talks to this endpoint; the provider and its API key are used on the server only.
 * Answers come from the database; the provider is called at most every 10 minutes (config
 * 'refresh_minutes'), and within its rate limits (see src/gold_rates.php).
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/gold_rates.php';

$account = require_signed_in_api();
$force_refresh = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($force_refresh) {
    require_valid_csrf_token();
}
session_write_close();   // Do not block the user's other requests while waiting for the provider

$error = refresh_gold_rate_if_due($force_refresh);
$max_age_hours = get_shop_rate_max_age_hours($account['shop_id'] === null ? null : (int) $account['shop_id']);

send_json(describe_gold_rate(get_latest_gold_rate(), $max_age_hours, $error));
