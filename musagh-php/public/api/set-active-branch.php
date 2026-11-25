<?php
/*
 * POST /api/set-active-branch.php   body: { "branch_id": 3 }  or  { "branch_id": "all" }
 * The manager's branch scope from the top bar (src/branch_scope.php): one branch of the shop, or all branches. Every
 * manager page with branch data follows it. Only the scope changes: the manager keeps their own account and permissions.
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/validation.php';
require_once __DIR__ . '/../../src/branch_scope.php';

require_post_method();
$account = require_signed_in_api();
require_valid_csrf_token();

if ($account['role'] !== 'manager') {
    send_json(['error' => 'FORBIDDEN'], 403);
}

$body = read_json_body();
if (in_array($body['branch_id'] ?? null, ['all', '', 0, '0'], true)) {
    set_manager_branch_scope($account, null);
    send_json(['scope' => 'all']);
}
$branch_id = read_optional_id($body, 'branch_id');
if ($branch_id === null || !set_manager_branch_scope($account, $branch_id)) {
    send_json(['error' => 'NOT_FOUND'], 404);
}
send_json(['scope' => $branch_id, 'active_branch_id' => $branch_id]);
