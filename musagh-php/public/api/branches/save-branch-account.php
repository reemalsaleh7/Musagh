<?php
/*
 * POST /api/branches/save-branch-account.php   (shop manager only)
 * Creates the branch's one shared employee account (an activation email is sent),
 * or updates its permissions, email (before activation) and enabled/disabled status (FR06).
 *
 * body: { "branch_id": 3, "email": "...", "permissions": { "sales": true, ... }, "status": "enabled"|"disabled"|null }
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/validation.php';
require_once __DIR__ . '/../../../src/branches.php';
require_once __DIR__ . '/../../../src/accounts.php';

require_post_method();
$manager = require_capability_api('manage_branches');
require_valid_csrf_token();

$data = read_json_body();
$branch_id = read_optional_id($data, 'branch_id');
$branch = $branch_id === null ? null : find_branch_in_shop($branch_id, (int) $manager['shop_id']);
if ($branch === null) {
    send_json(['error' => 'NOT_FOUND'], 404);
}

$errors = [];
$email = read_email($data, 'email', $errors, true);
send_validation_errors_if_any($errors);

// Only the five known permissions are read; anything else in the request is ignored.
$sent_permissions = is_array($data['permissions'] ?? null) ? $data['permissions'] : [];
$permissions = [];
foreach (array_keys(BRANCH_PERMISSIONS) as $name) {
    $permissions[$name] = ($sent_permissions[$name] ?? false) === true;
}

$status = $data['status'] ?? null;
if (!in_array($status, [null, 'enabled', 'disabled'], true)) {
    send_json(['error' => 'VALIDATION'], 422);
}

try {
    $result = save_branch_account($manager, $branch, $email, $permissions, $status);
} catch (BillingError $error) {
    send_json(['error' => $error->getMessage(), 'limit' => $error->fields['limit'] ?? null, 'usage' => $error->fields['usage'] ?? null], $error->http_status);
} catch (PDOException $error) {
    if (is_unique_violation($error, 'accounts_email_unique')) {
        send_json(['error' => 'EMAIL_TAKEN', 'fields' => ['email' => 'duplicate']], 409);
    }
    if (is_unique_violation($error, 'accounts_one_per_branch')) {
        send_json(['error' => 'BRANCH_HAS_ACCOUNT'], 409);   // Created at the same moment by another request
    }
    throw $error;
}

if (isset($result['error'])) {
    send_json(['error' => $result['error'], 'fields' => ['email' => 'not_editable']], 409);
}

send_json([
    'account_id'                   => $result['account_id'],
    'invitation_sent'              => $result['activation_token'] !== null,
    'development_activation_link'  => get_development_activation_link($result['activation_token']),
]);
