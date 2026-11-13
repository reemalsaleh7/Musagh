<?php
/*
 * Musagh configuration template.
 *
 * Copy this file to config.local.php (same folder) and fill in your own values.
 * config.local.php is ignored by Git, so passwords and API keys never reach the repository.
 */

return [
    'app_url' => 'http://localhost:8000',   // Used to build links in emails

    'database' => [
        'host'     => '127.0.0.1',
        'port'     => 5432,
        'name'     => 'musagh',
        'user'     => 'musagh_app',
        'password' => '',   // Put the database user's password here (local file only).
    ],

    // 'outbox' writes emails to musagh-php/storage/outbox/ instead of sending them (development).
    'mail' => [
        'mode' => 'outbox',
    ],

    // Live gold price (international spot XAU/USD). gold-api.com needs no API key for /price.
    // The USD -> BHD rate is the Central Bank of Bahrain's fixed peg (0.376, unchanged since 1980).
    'gold_price_api' => [
        'provider_name'   => 'gold-api.com',
        'url'             => 'https://api.gold-api.com/price/XAU',
        'api_key'         => '',      // Only for providers/endpoints that need one; stays on the server
        'refresh_minutes' => 10,      // Fetch a new price when the saved one is older than this
        'usd_to_bhd'      => '0.376',
    ],

    // Filled in during a later stage.
    'ai_assistant' => [
        'provider' => '',
        'api_key'  => '',
    ],
];
