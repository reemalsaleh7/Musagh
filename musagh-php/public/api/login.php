<?php
/*
 * POST /api/login.php   body: { "email": "...", "password": "..." }
 * Header: X-CSRF-Token (from the login page's <meta name="csrf-token">)
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/auth.php';

require_post_method();
start_secure_session();
require_valid_csrf_token();

$data = read_json_body();
$email = get_string_field($data, 'email');
$password = is_string($data['password'] ?? null) ? $data['password'] : '';

if (!is_valid_email($email) || $password === '') {
    send_json(['error' => 'VALIDATION'], 422);
}

$result = attempt_login($email, $password, get_client_ip());

if (isset($result['error'])) {
    $status_code = $result['error'] === 'TOO_MANY_ATTEMPTS' ? 429 : 401;
    send_json(['error' => $result['error']], $status_code);
}

$account = $result['account'];
sign_in_session((int) $account['id']);
log_activity($account, 'login_succeeded', 'account', (string) $account['id']);

send_json([
    'account'    => get_public_account_details($account),
    'csrf_token' => get_csrf_token(),   // New token for the new session
]);
