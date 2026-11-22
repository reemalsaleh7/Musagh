<?php
/*
 * POST /api/forgot-password.php   body: { "email": "..." }
 * Header: X-CSRF-Token (from the forgot-password page)
 *
 * Emails a password reset link to an eligible admin or manager account.
 * The answer is the same whether or not the email belongs to an account (no account discovery).
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/password_reset.php';

const MIN_RESPONSE_MILLISECONDS = 400;   // Smooths timing differences between "sent" and "not sent"

require_post_method();
start_secure_session();
require_valid_csrf_token();

$started_at = microtime(true);

$data = read_json_body();
$email = get_string_field($data, 'email');

if (!is_valid_email($email)) {
    send_json(['error' => 'VALIDATION'], 422);
}

$result = request_password_reset($email, get_client_ip());

if (isset($result['error'])) {
    send_json(['error' => 'RESET_TOO_MANY_REQUESTS'], 429);   // Per-IP limit: not tied to any account
}

$pending_email = $result['email'];

/** Sends the reset email. A delivery problem is logged, never shown (the answer stays the same). */
$send_pending_email = function () use ($pending_email): void {
    if ($pending_email === null) {
        return;
    }
    try {
        send_password_reset_email(
            $pending_email['address'], $pending_email['name_ar'], $pending_email['name_en'],
            $pending_email['token'], PASSWORD_RESET_LINK_MINUTES
        );
    } catch (Throwable $error) {
        error_log('Musagh password reset email failed: ' . $error->getMessage());
    }
};

// With PHP-FPM the answer is sent first and the email afterwards, so response time says nothing.
if (function_exists('fastcgi_finish_request')) {
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['requested' => true]);
    fastcgi_finish_request();
    $send_pending_email();
    exit;
}

$send_pending_email();
$elapsed_ms = (int) ((microtime(true) - $started_at) * 1000);
if ($elapsed_ms < MIN_RESPONSE_MILLISECONDS) {
    usleep((MIN_RESPONSE_MILLISECONDS - $elapsed_ms) * 1000);
}
send_json(['requested' => true]);
