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

    // Filled in during later stages (gold-price API, AI assistant).
    'gold_price_api' => [
        'provider' => '',
        'api_key'  => '',
    ],
    'ai_assistant' => [
        'provider' => '',
        'api_key'  => '',
    ],
];
