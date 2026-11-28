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
 *
 * LOCAL NETWORK MODE (scripts/start-app-lan.cmd sets MUSAGH_LAN_ORIGIN and listens on the Wi-Fi too):
 * so that a customer display on an iPad can connect. Other devices on the network may open ONLY the customer
 * display page, its endpoints (state, pairing, photos, shop logo), its stylesheet, scripts and brand images. Sign-in, cashier, manager and admin pages stay
 * available on this computer only (http://localhost:8000).
 */

$requested_path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    $display_paths = ['/customer-display.php', '/api/customer-display/state.php', '/api/customer-display/pair.php', '/api/customer-display/photo.php',
        '/api/customer-display/logo.php'];   // the branch (else shop) logo, read with the display token like the photos
    $static_files = ['/favicon.png', '/assets/css/main.css', '/assets/js/i18n.js', '/assets/js/customer-display.js'];
    $allowed = getenv('MUSAGH_LAN_ORIGIN') !== false
        && (in_array($requested_path, $display_paths, true) || in_array($requested_path, $static_files, true)
            || preg_match('#^/assets/img/brand/[A-Za-z0-9_-]+\.png$#', $requested_path) === 1);
    if (!$allowed) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo "This page is available on the cashier's computer only.\n";
        return true;
    }
}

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
