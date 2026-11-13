<?php
/*
 * Router for PHP's built-in development server (used by scripts/start-app.cmd):
 *     php -S localhost:8000 -t public scripts/dev_router.php
 *
 * Why: the built-in server sends PHP pages WITHOUT a Content-Length header and marks the end of
 * the page by closing the connection. Port forwarding through a VS Code / Dev Tunnels public URL
 * does not end such responses cleanly: Chrome reports net::ERR_HTTP2_PROTOCOL_ERROR and loses the
 * end of the page (where the translations script runs), so labels and button texts stay empty.
 *
 * What: every PHP response is kept in a buffer and sent with its exact Content-Length.
 * Static files (CSS, JS, images) are still served by the built-in server, which already sends a length.
 * Nothing else changes: the same PHP files run with the same security checks.
 * Production servers (Apache / nginx) set the length themselves and do not use this file.
 */

$requested_path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$is_php_request = str_ends_with($requested_path, '.php') || str_ends_with($requested_path, '/');

if ($is_php_request) {
    ob_start(function (string $output, int $phase): string {
        // Only when the whole page is still in the buffer (nothing has been sent yet)
        if (($phase & PHP_OUTPUT_HANDLER_FINAL) && ($phase & PHP_OUTPUT_HANDLER_START) && !headers_sent()) {
            header('Content-Length: ' . strlen($output));
        }
        return $output;
    });
}

return false;   // Let the built-in server run the requested file (or serve the static file) as usual
