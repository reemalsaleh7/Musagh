<?php
/*
 * GET  /api/gold-rate.php   Latest gold rate (fetches a new one first when the saved one is due).
 * POST /api/gold-rate.php   "Refresh rate" button: asks the provider now (at most every 30 seconds).
 *
 * Any signed-in account may read the rate. Prices are BHD fils per gram for 24K, 22K, 21K and 18K.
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
