<?php
/*
 * POST /api/logout.php   Header: X-CSRF-Token
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';

require_post_method();
start_secure_session();
require_valid_csrf_token();

$account = get_signed_in_account();
if ($account !== null) {
    log_activity($account, 'logout', 'account', (string) $account['id']);
}

sign_out_current_session();
send_json(['signed_out' => true]);
