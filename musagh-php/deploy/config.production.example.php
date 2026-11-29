<?php
/*
 * Musagh - configuration TEMPLATE for the hosted server (Ubuntu 24.04, Nginx, PHP 8.3, PostgreSQL 17).
 *
 * On the server, copy it once:   cp deploy/config.production.example.php config/config.local.php
 * then fill in the values marked "SET ON THE SERVER". config/config.local.php is ignored by Git:
 * passwords and keys are typed ONLY on the server and never committed. Keep the file readable by PHP only:
 *   sudo chown root:www-data config/config.local.php && sudo chmod 640 config/config.local.php
 */

return [
    // The site's public address. MUST start with https:// on a real domain: it is used for the links in emails and for
    // linking the customer display on an iPad over the internet (src/customer_display.php public_display_origin()).
    'app_url' => 'https://YOUR-DOMAIN',                     // SET ON THE SERVER, e.g. https://musagh.example (no trailing path)

    'database' => [
        'host'     => '127.0.0.1',                           // PostgreSQL on the same server, never open to the internet
        'port'     => 5432,
        'name'     => 'musagh',
        'user'     => 'musagh_app',
        'password' => '',                                    // SET ON THE SERVER (the musagh_app password)
    ],

    // Real emails (activation, password reset, confirmations) through an SMTP relay, e.g. Brevo (free 300/day):
    //   host smtp-relay.brevo.com, port 587, encryption tls, username/password = the relay's SMTP login and key.
    // Run "composer install --no-dev" once so PHPMailer is installed (vendor/ is not in Git).
    'mail' => [
        'mode'         => 'smtp',                            // never 'outbox' on the server
        'from_address' => 'no-reply@YOUR-DOMAIN',            // SET ON THE SERVER; the domain must be verified at the relay
        'from_name'    => 'Musagh | مُصاغ',
        'smtp' => [
            'host'       => '',                              // SET ON THE SERVER, e.g. smtp-relay.brevo.com
            'port'       => 587,
            'encryption' => 'tls',                           // 'tls' = STARTTLS (587), 'ssl' = implicit TLS (465)
            'username'   => '',                              // SET ON THE SERVER
            'password'   => '',                              // SET ON THE SERVER (SMTP key)
            'timeout'    => 15,
        ],
    ],

    // Gold prices (src/gold_rates.php). 'gold-api.com' needs no key (the one used today);
    // 'goldapi.dev' needs an API key typed here on the server only.
    'gold_price_api' => [
        'provider'              => 'gold-api.com',
        'api_key'               => '',
        'base_url'              => 'https://goldapi.dev/api/v1',
        'url'                   => 'https://api.gold-api.com/price/XAU',
        'refresh_minutes'       => 10,
        'max_requests_per_hour' => 80,
        'usd_to_bhd'            => '0.376',
    ],

    // PDF reports: Google Chrome installed from Google's .deb (not the Ubuntu snap; see deploy/README.md).
    'chrome_path' => '/usr/bin/google-chrome',

    'ai_assistant' => [
        'provider' => '',
        'api_key'  => '',
    ],
];
