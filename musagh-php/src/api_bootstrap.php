<?php
/*
 * Include this at the top of every API endpoint.
 * It loads the shared helpers and turns unexpected errors into a safe JSON response
 * (the real error is written to the PHP error log, never sent to the browser).
 */

require_once __DIR__ . '/json_response.php';
require_once __DIR__ . '/request.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/activity.php';

ini_set('display_errors', '0');
date_default_timezone_set('Asia/Bahrain');   // Times are shown in Bahrain time

if (!headers_sent()) {   // Same frame rule as the pages (page_bootstrap.php)
    header('X-Frame-Options: SAMEORIGIN');
    header("Content-Security-Policy: frame-ancestors 'self'");
}

set_exception_handler(function (Throwable $error) {
    error_log('Musagh API error: ' . $error->getMessage() . ' in ' . $error->getFile() . ':' . $error->getLine());
    send_json(['error' => 'SERVER_ERROR'], 500);
});
