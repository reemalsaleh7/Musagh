<?php
/*
 * POST /api/set-active-branch.php   body: { "branch_id": 3 }
 * Managers choose which of their shop's branches they are working on (top bar selector).
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/validation.php';

require_post_method();
$account = require_signed_in_api();
require_valid_csrf_token();

if ($account['role'] !== 'manager') {
    send_json(['error' => 'FORBIDDEN'], 403);
}

$branch_id = read_optional_id(read_json_body(), 'branch_id');
if ($branch_id === null || !account_can_act_on_branch($account, $branch_id)) {
    send_json(['error' => 'NOT_FOUND'], 404);
}

$_SESSION['active_branch_id'] = $branch_id;
send_json(['active_branch_id' => $branch_id]);
