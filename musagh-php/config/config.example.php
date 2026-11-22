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
    // 'smtp' sends real email with PHPMailer (run "composer install" in musagh-php/ first).
    // Put the SMTP password only in config.local.php (ignored by Git).
    'mail' => [
        'mode'         => 'outbox',            // 'outbox' or 'smtp'
        'from_address' => '',                  // e.g. no-reply@your-domain (must be allowed by the SMTP provider)
        'from_name'    => 'Musagh | مُصاغ',
        'smtp' => [
            'host'       => '',
            'port'       => 587,
            'encryption' => 'tls',             // 'tls' = STARTTLS (port 587), 'ssl' = implicit TLS (port 465)
            'username'   => '',
            'password'   => '',                // local file only
            'timeout'    => 15,                // seconds
        ],
    ],

    // Live gold prices (see src/gold_rates.php).
    //   'goldapi.dev'  : BHD per gram for 24K, 22K, 21K, 18K and 14K. Needs an API key from
    //                    https://goldapi.dev (free plan: 100 requests per hour; a link to goldapi.dev
    //                    is shown next to the prices, as the free plan requires).
    //   'gold-api.com' : 24K only, no API key (the original provider).
    // The API key is used by PHP only and is never sent to the browser.
    // 'usd_to_bhd' is the Central Bank of Bahrain's fixed peg (0.376); goldapi.dev's BHD prices are
    // checked against it before they are saved.
    'gold_price_api' => [
        'provider'              => 'goldapi.dev',
        'api_key'               => '',      // Your goldapi.dev key (local file only)
        'base_url'              => 'https://goldapi.dev/api/v1',
        'url'                   => 'https://api.gold-api.com/price/XAU',   // Only used by 'gold-api.com'
        'refresh_minutes'       => 10,      // Fetch a new price when the saved one is older than this
        'max_requests_per_hour' => 80,      // Safety limit below the provider's 100 per hour
        'usd_to_bhd'            => '0.376',
    ],

    // Filled in during a later stage.
    'ai_assistant' => [
        'provider' => '',
        'api_key'  => '',
    ],
];
