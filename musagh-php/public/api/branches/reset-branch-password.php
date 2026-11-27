<?php
/*
 * POST /api/branches/reset-branch-password.php   (shop manager only)
 * Sets a new password for an active branch account of the manager's own shop. Every existing session
 * of that account is signed out (password fingerprint, see session.php) and a confirmation email is sent.
 *
 * body: { "branch_id": 3, "password": "...", "password_confirmation": "..." }
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/validation.php';
require_once __DIR__ . '/../../../src/branches.php';

require_post_method();
$manager = require_capability_api('manage_branches');
require_valid_csrf_token();

$data = read_json_body();
$branch_id = read_optional_id($data, 'branch_id');
$branch = $branch_id === null ? null : find_branch_in_shop($branch_id, (int) $manager['shop_id']);
if ($branch === null) {
    send_json(['error' => 'NOT_FOUND'], 404);
}

$password = is_string($data['password'] ?? null) ? $data['password'] : '';
$confirmation = is_string($data['password_confirmation'] ?? null) ? $data['password_confirmation'] : '';
if (!hash_equals($password, $confirmation)) {
    send_json(['error' => 'PASSWORDS_DONT_MATCH', 'fields' => ['password_confirmation' => 'mismatch']], 422);
}

$result = reset_branch_account_password($manager, $branch, $password);
if (isset($result['error'])) {
    $status_code = ['NOT_FOUND' => 404, 'ACCOUNT_NOT_ACTIVE' => 409][$result['error']] ?? 422;
    send_json(['error' => $result['error']], $status_code);
}

$account = $result['account'];
try {
    send_password_changed_email($account['email'], $account['display_name_ar'], $account['display_name_en']);
} catch (Throwable $error) {
    error_log('Musagh password changed email failed: ' . $error->getMessage());
}

send_json(['reset' => true]);
