<?php
/*
 * POST /api/activate.php   body: { "token": "...", "password": "..." }
 * Header: X-CSRF-Token (from the activation page)
 * Sets the password for an invited account using its one-time activation link (FR04).
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/auth.php';

require_post_method();
start_secure_session();
require_valid_csrf_token();

$data = read_json_body();
$token = get_string_field($data, 'token');
$password = is_string($data['password'] ?? null) ? $data['password'] : '';

if ($token === '' || !ctype_xdigit($token)) {
    send_json(['error' => 'TOKEN_INVALID'], 400);
}

$result = activate_account($token, $password);

if (isset($result['error'])) {
    $status_code = $result['error'] === 'TOKEN_INVALID' ? 400 : 422;
    send_json(['error' => $result['error']], $status_code);
}

send_json(['activated' => true]);
