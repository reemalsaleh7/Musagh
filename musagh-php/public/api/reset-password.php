<?php
/*
 * POST /api/reset-password.php   body: { "token": "...", "password": "..." }
 * Header: X-CSRF-Token (from the reset-password page)
 *
 * Sets a new password with a one-time reset link, signs out every existing session of the
 * account and sends a confirmation email.
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/password_reset.php';

require_post_method();
start_secure_session();
require_valid_csrf_token();

$data = read_json_body();
$token = get_string_field($data, 'token');
$password = is_string($data['password'] ?? null) ? $data['password'] : '';

if ($token === '' || !ctype_xdigit($token)) {
    send_json(['error' => 'RESET_TOKEN_INVALID'], 400);
}

$result = reset_password($token, $password);

if (isset($result['error'])) {
    $status_code = $result['error'] === 'RESET_TOKEN_INVALID' ? 400 : 422;
    send_json(['error' => $result['error']], $status_code);
}

// If this browser was signed in, end that session too: the user signs in with the new password.
if (isset($_SESSION['account_id'])) {
    sign_out_current_session();
}

$account = $result['account'];
try {
    send_password_changed_email($account['email'], $account['display_name_ar'], $account['display_name_en']);
} catch (Throwable $error) {
    error_log('Musagh password changed email failed: ' . $error->getMessage());
}

send_json(['reset' => true]);
