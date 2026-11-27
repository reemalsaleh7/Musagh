<?php
/*
 * Branch password reset by the shop manager (POST /api/branches/reset-branch-password.php):
 * success, session sign-out, old password rejected, cross-shop denial, unauthorized roles,
 * invalid passwords, CSRF, non-active accounts, and an audit row without secrets.
 *
 * DISPOSABLE DATABASE ONLY: both the server and this script must use MUSAGH_CONFIG_FILE pointing at a
 * config whose database name starts with "musagh_test_". The script refuses to run otherwise.
 *
 *   set MUSAGH_CONFIG_FILE=<temp config>   (database.name = musagh_test_xxx, mail.mode = outbox)
 *   php -S localhost:8011 -t musagh-php/public
 *   set MUSAGH_TEST_URL=http://localhost:8011
 *   php musagh-php/tests/branch_password_reset_test.php
 */

require_once __DIR__ . '/test_helpers.php';
require_once __DIR__ . '/../src/database.php';

if ((string) getenv('MUSAGH_CONFIG_FILE') === '') {
    exit("Refusing to run: set MUSAGH_CONFIG_FILE to a disposable test configuration.\n");
}
$database = get_database_connection();
$database_name = (string) $database->query('SELECT current_database()')->fetchColumn();
if (!preg_match('/^musagh_test_[a-z0-9_]+$/D', $database_name)) {
    exit("Refusing to run against database '{$database_name}' (must start with musagh_test_).\n");
}
echo "Using disposable database {$database_name}\n";

/* ---------- Test data ---------- */

$suffix = bin2hex(random_bytes(4));
$passwords = [];
$emails = [];
$ids = [];

$insert_shop = $database->prepare(
    "INSERT INTO shops (name_ar, name_en, cr_number, status) VALUES ('محل', :name, :cr, 'active') RETURNING id"
);
$insert_branch = $database->prepare(
    "INSERT INTO branches (shop_id, name_ar, name_en) VALUES (:shop_id, 'فرع', :name) RETURNING id"
);
$insert_account = $database->prepare(
    "INSERT INTO accounts (role, shop_id, branch_id, display_name_ar, display_name_en, email, password_hash, status,
                           can_register_inventory, can_transfer, can_sell, can_print_invoices, can_use_support)
     VALUES (:role, :shop_id, :branch_id, 'اختبار', :name, :email, :hash, :status, true, false, true, false, true) RETURNING id"
);

foreach (['a', 'b'] as $shop) {
    $insert_shop->execute(['name' => "Shop {$shop}", 'cr' => "TEST-{$suffix}-{$shop}"]);
    $ids["shop_{$shop}"] = (int) $insert_shop->fetchColumn();
}
foreach (['a_active' => 'a', 'a_invited' => 'a', 'a_disabled' => 'a', 'b_active' => 'b'] as $key => $shop) {
    $insert_branch->execute(['shop_id' => $ids["shop_{$shop}"], 'name' => "Branch {$key}"]);
    $ids["branch_{$key}"] = (int) $insert_branch->fetchColumn();
}
$accounts = [
    'manager_a'  => ['manager', 'a',  null,         'active'],
    'manager_b'  => ['manager', 'b',  null,         'active'],
    'admin'      => ['admin',   null, null,         'active'],
    'a_active'   => ['branch',  'a',  'a_active',   'active'],
    'a_invited'  => ['branch',  'a',  'a_invited',  'invited'],
    'a_disabled' => ['branch',  'a',  'a_disabled', 'disabled'],
    'b_active'   => ['branch',  'b',  'b_active',   'active'],
];
foreach ($accounts as $key => [$role, $shop, $branch, $status]) {
    $passwords[$key] = random_password();
    $emails[$key] = "brpw-{$key}-{$suffix}" . TEST_EMAIL_DOMAIN;
    $insert_account->execute([
        'role'      => $role,
        'shop_id'   => $shop === null ? null : $ids["shop_{$shop}"],
        'branch_id' => $branch === null ? null : $ids["branch_{$branch}"],
        'name'      => "Test {$key}",
        'email'     => $emails[$key],
        'hash'      => $status === 'invited' ? null : password_hash($passwords[$key], PASSWORD_DEFAULT),
        'status'    => $status,
    ]);
    $ids[$key] = (int) $insert_account->fetchColumn();
}

function account_row(PDO $database, int $id): array
{
    $statement = $database->prepare('SELECT * FROM accounts WHERE id = :id');
    $statement->execute(['id' => $id]);
    return $statement->fetch();
}

const RESET_PATH = '/api/branches/reset-branch-password.php';

function reset_body(int $branch_id, string $password, ?string $confirmation = null): array
{
    return ['branch_id' => $branch_id, 'password' => $password, 'password_confirmation' => $confirmation ?? $password];
}

/* ---------- Sessions ---------- */

$manager = new_browser('musagh_lang=en');
check('Manager A signs in', log_in($manager, $emails['manager_a'], $passwords['manager_a'])['status'] === 200);

$branch_session = new_browser();
check('Branch A signs in with its current password', log_in($branch_session, $emails['a_active'], $passwords['a_active'])['status'] === 200);
check('Branch A session works before the reset', http_request($branch_session, 'GET', '/api/me.php', null, false)['status'] === 200);

/* ---------- UI ---------- */

$page = http_request($manager, 'GET', '/branches.php', null, false);
check('Branches page loads for the manager', $page['status'] === 200);
check('Reset button shown for the active branch account',
    preg_match('/data-action="reset-branch-password"\s+data-branch-id="' . $ids['branch_a_active'] . '"/', $page['body']) === 1);
check('Reset button shown exactly once (not for invited or disabled accounts)', substr_count($page['body'], 'data-action="reset-branch-password"') === 1);
check('Reset dialog with password and confirmation fields', str_contains($page['body'], 'id="reset-password-dialog"')
    && str_contains($page['body'], 'name="password_confirmation"') && str_contains($page['body'], 'data-password-toggle="reset-new-password"'));

/* ---------- Refusals (password must stay unchanged) ---------- */

$original_hash = account_row($database, $ids['a_active'])['password_hash'];
$new_password = random_password();

$no_csrf = http_request($manager, 'POST', RESET_PATH, reset_body($ids['branch_a_active'], $new_password), false);
check('Request without CSRF token is refused (403)', $no_csrf['status'] === 403);

$saved_csrf = $manager['csrf'];
$manager['csrf'] = str_repeat('0', 64);
$bad_csrf = post_api($manager, RESET_PATH, reset_body($ids['branch_a_active'], $new_password));
$manager['csrf'] = $saved_csrf;
check('Request with a wrong CSRF token is refused (403)', $bad_csrf['status'] === 403);

$short = post_api($manager, RESET_PATH, reset_body($ids['branch_a_active'], 'short1'));
check('Too short password is refused (422 PASSWORD_TOO_SHORT)', $short['status'] === 422 && ($short['json']['error'] ?? '') === 'PASSWORD_TOO_SHORT');

$long = post_api($manager, RESET_PATH, reset_body($ids['branch_a_active'], str_repeat('x', 73)));
check('Too long password is refused (422 PASSWORD_TOO_LONG)', $long['status'] === 422 && ($long['json']['error'] ?? '') === 'PASSWORD_TOO_LONG');

$mismatch = post_api($manager, RESET_PATH, reset_body($ids['branch_a_active'], $new_password, $new_password . 'x'));
check('Mismatched confirmation is refused (422 PASSWORDS_DONT_MATCH)', $mismatch['status'] === 422 && ($mismatch['json']['error'] ?? '') === 'PASSWORDS_DONT_MATCH');

$cross_shop = post_api($manager, RESET_PATH, reset_body($ids['branch_b_active'], $new_password));
check("Manager A cannot reset shop B's branch account (404)", $cross_shop['status'] === 404);
check("Shop B's branch password is unchanged",
    password_verify($passwords['b_active'], account_row($database, $ids['b_active'])['password_hash']));

$missing = post_api($manager, RESET_PATH, reset_body(2147483000, $new_password));
check('Unknown branch is refused (404)', $missing['status'] === 404);

foreach (['a_invited', 'a_disabled'] as $key) {
    $response = post_api($manager, RESET_PATH, reset_body($ids["branch_{$key}"], $new_password));
    check("{$key} account cannot be reset (409 ACCOUNT_NOT_ACTIVE)", $response['status'] === 409 && ($response['json']['error'] ?? '') === 'ACCOUNT_NOT_ACTIVE');
}

$as_branch = post_api($branch_session, RESET_PATH, reset_body($ids['branch_a_active'], $new_password));
check('A branch account cannot reset passwords (403)', $as_branch['status'] === 403);

$admin = new_browser();
check('Admin signs in', log_in($admin, $emails['admin'], $passwords['admin'])['status'] === 200);
$as_admin = post_api($admin, RESET_PATH, reset_body($ids['branch_a_active'], $new_password));
check('An admin cannot reset branch passwords (403)', $as_admin['status'] === 403);

$anonymous = new_browser();
http_request($anonymous, 'GET', '/index.php', null, false);
$as_anonymous = post_api($anonymous, RESET_PATH, reset_body($ids['branch_a_active'], $new_password));
check('Signed-out visitor is refused (401)', $as_anonymous['status'] === 401);

check('After every refusal the branch password hash is unchanged', account_row($database, $ids['a_active'])['password_hash'] === $original_hash);
check('Branch session still valid after the refusals', http_request($branch_session, 'GET', '/api/me.php', null, false)['status'] === 200);

/* ---------- Success ---------- */

$before = account_row($database, $ids['a_active']);
$ok = post_api($manager, RESET_PATH, reset_body($ids['branch_a_active'], $new_password));
check('Manager A resets the active branch password (200)', $ok['status'] === 200 && ($ok['json']['reset'] ?? false) === true);
check('Response contains no password or hash', !str_contains($ok['body'], $new_password) && !str_contains($ok['body'], '$2y$'));

$after = account_row($database, $ids['a_active']);
check('New password hash verifies with password_verify', password_verify($new_password, $after['password_hash']));
unset($before['password_hash'], $after['password_hash']);
check('Status, permissions and every other account column are unchanged', $before == $after);

check("Branch A's old session is signed out", http_request($branch_session, 'GET', '/api/me.php', null, false)['status'] === 401);
$fresh = new_browser();
$old_login = log_in($fresh, $emails['a_active'], $passwords['a_active']);
check('Old password is rejected at sign-in', $old_login['status'] !== 200);
$fresh = new_browser();
check('New password signs in', log_in($fresh, $emails['a_active'], $new_password)['status'] === 200);
check('Manager session is not affected', http_request($manager, 'GET', '/api/me.php', null, false)['status'] === 200);

$statement = $database->prepare("SELECT * FROM activity_log WHERE action = 'branch_password_reset' AND record_id = :id");
$statement->execute(['id' => (string) $ids['a_active']]);
$audit = $statement->fetchAll();
check('Exactly one audit row records the reset', count($audit) === 1);
check('Audit row names the manager and shop A', count($audit) === 1
    && (int) $audit[0]['account_id'] === $ids['manager_a'] && (int) $audit[0]['shop_id'] === $ids['shop_a']);
$audit_text = json_encode($audit);
check('Audit row contains no password or hash', !str_contains($audit_text, $new_password) && !str_contains($audit_text, '$2y$')
    && !str_contains($audit_text, $passwords['a_active']));

print_summary_and_exit();
