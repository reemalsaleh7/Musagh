<?php
/*
 * POST /api/resend-activation.php   body: { "account_id": 12 }
 * Sends a new activation link and cancels the old one.
 *   Platform administrator -> manager accounts
 *   Shop manager           -> branch accounts of their own shop
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/validation.php';
require_once __DIR__ . '/../../src/accounts.php';

require_post_method();
$actor = require_signed_in_api();
require_valid_csrf_token();

$account_id = read_optional_id(read_json_body(), 'account_id');
$target = $account_id === null ? null : find_account_by_id($account_id);

// Same answer for "does not exist" and "not yours", so IDs of other shops cannot be probed.
if ($target === null || !can_manage_account($actor, $target)) {
    send_json(['error' => 'NOT_FOUND'], 404);
}

try {
    $token = resend_activation($actor, $target);
} catch (ActivationEmailError $error) {
    send_json(['error' => 'INVITE_EMAIL_FAILED'], 502);   // e.g. the server's SMTP settings are not finished
}
if ($token === null) {
    send_json(['error' => 'NOT_INVITED'], 409);
}

send_json([
    'sent'                         => true,
    'development_activation_link'  => get_development_activation_link($token),
]);
