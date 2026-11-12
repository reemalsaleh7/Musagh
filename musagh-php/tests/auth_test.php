<?php
/*
 * Stage 2 tests: sign-in, activation and server-side permissions.
 *
 * 1. Start the server:  C:\xampp\php\php.exe -S localhost:8000 -t musagh-php/public
 * 2. Run:               C:\xampp\php\php.exe musagh-php/tests/auth_test.php
 *
 * The test creates its own shop and accounts (emails end in @musagh-test.invalid,
 * random passwords), checks each rule through real HTTP requests, and deletes everything at the end.
 */

if (PHP_SAPI !== 'cli') {
    exit('Run this script from the command line.');
}

require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/permissions.php';

const BASE_URL = 'http://localhost:8000';
const TEST_EMAIL_DOMAIN = '@musagh-test.invalid';

$passed = 0;
$failed = 0;

function check(string $description, bool $condition): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "  PASS  {$description}\n";
    } else {
        $failed++;
        echo "  FAIL  {$description}\n";
    }
}

/* ---------- A tiny browser: keeps cookies and the CSRF token ---------- */

function new_browser(): array
{
    return ['cookie_file' => tempnam(sys_get_temp_dir(), 'musagh-test-'), 'csrf' => ''];
}

function http_request(array &$browser, string $method, string $path, ?array $json = null, bool $send_csrf = true): array
{
    $curl = curl_init(BASE_URL . $path);
    $headers = [];
    if ($send_csrf) {
        $headers[] = 'X-CSRF-Token: ' . $browser['csrf'];
    }
    if ($json !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($json));
    }
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEFILE     => $browser['cookie_file'],
        CURLOPT_COOKIEJAR      => $browser['cookie_file'],
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_HEADER         => true,
    ]);
    $response = curl_exec($curl);
    if ($response === false) {
        fwrite(STDERR, "Cannot reach " . BASE_URL . ". Is the PHP server running?\n");
        exit(1);
    }
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $header_size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    curl_close($curl);

    $raw_headers = substr($response, 0, $header_size);
    $body = substr($response, $header_size);
    preg_match('/^Location:\s*(\S+)/mi', $raw_headers, $location);

    return [
        'status'   => $status,
        'body'     => $body,
        'json'     => json_decode($body, true),
        'location' => $location[1] ?? null,
    ];
}

/** Opens the login page to receive a session cookie and its CSRF token. */
function open_login_page(array &$browser): array
{
    $response = http_request($browser, 'GET', '/index.php', null, false);
    if (preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $response['body'], $match)) {
        $browser['csrf'] = $match[1];
    }
    return $response;
}

function log_in(array &$browser, string $email, string $password): array
{
    open_login_page($browser);
    $response = http_request($browser, 'POST', '/api/login.php', ['email' => $email, 'password' => $password]);
    if ($response['status'] === 200) {
        $browser['csrf'] = $response['json']['csrf_token'];
    }
    return $response;
}

/* ---------- Test data ---------- */

function random_password(): string
{
    return bin2hex(random_bytes(12));
}

function create_test_data(PDO $database): array
{
    $suffix = bin2hex(random_bytes(4));
    $data = ['passwords' => []];

    $statement = $database->prepare(
        "INSERT INTO shops (name_ar, name_en, cr_number, status) VALUES ('محل اختبار', 'Test shop', :cr, 'active') RETURNING id"
    );
    $statement->execute(['cr' => 'TEST-' . $suffix]);
    $data['shop_id'] = (int) $statement->fetchColumn();

    $insert_branch = $database->prepare(
        "INSERT INTO branches (shop_id, name_ar, name_en) VALUES (:shop_id, :name, :name) RETURNING id"
    );
    foreach (['branch_a', 'branch_b', 'other_branch'] as $key) {
        $insert_branch->execute(['shop_id' => $data['shop_id'], 'name' => $key]);
        $data[$key . '_id'] = (int) $insert_branch->fetchColumn();
    }

    $insert_account = $database->prepare(
        "INSERT INTO accounts (role, shop_id, branch_id, display_name_ar, display_name_en, email, password_hash, status,
                               can_sell, can_register_inventory, can_transfer, can_print_invoices, can_use_support)
         VALUES (:role, :shop_id, :branch_id, :name, :name, :email, :hash, :status, :sell, :inventory, :transfer, :print, :support)
         RETURNING id"
    );

    $accounts = [
        // key           role       branch          status      sell   inv    trf    print  support
        'admin'      => ['admin',   null,           'active',   false, false, false, false, false],
        'manager'    => ['manager', null,           'active',   false, false, false, false, false],
        'seller'     => ['branch',  'branch_a_id',  'active',   true,  true,  true,  true,  true],
        'stock_only' => ['branch',  'branch_b_id',  'active',   false, true,  false, false, false],
        'disabled'   => ['branch',  'other_branch_id', 'disabled', true, true, true,  true,  true],
    ];

    foreach ($accounts as $key => [$role, $branch_key, $status, $sell, $inventory, $transfer, $print, $support]) {
        $password = random_password();
        $data['passwords'][$key] = $password;
        $data['emails'][$key] = $key . '-' . $suffix . TEST_EMAIL_DOMAIN;
        $insert_account->execute([
            'role'      => $role,
            'shop_id'   => $role === 'admin' ? null : $data['shop_id'],
            'branch_id' => $branch_key === null ? null : $data[$branch_key],
            'name'      => $key,
            'email'     => $data['emails'][$key],
            'hash'      => password_hash($password, PASSWORD_DEFAULT),
            'status'    => $status,
            'sell'      => $sell ? 't' : 'f',
            'inventory' => $inventory ? 't' : 'f',
            'transfer'  => $transfer ? 't' : 'f',
            'print'     => $print ? 't' : 'f',
            'support'   => $support ? 't' : 'f',
        ]);
        $data['account_ids'][$key] = (int) $insert_account->fetchColumn();
    }

    // An invited manager for a second, not-yet-active shop (activation test)
    $statement = $database->prepare(
        "INSERT INTO shops (name_ar, name_en, cr_number) VALUES ('محل جديد', 'New shop', :cr) RETURNING id"
    );
    $statement->execute(['cr' => 'TEST-NEW-' . $suffix]);
    $data['new_shop_id'] = (int) $statement->fetchColumn();

    $data['emails']['invited'] = 'invited-' . $suffix . TEST_EMAIL_DOMAIN;
    $statement = $database->prepare(
        "INSERT INTO accounts (role, shop_id, display_name_ar, display_name_en, email)
         VALUES ('manager', :shop_id, 'مدير جديد', 'New manager', :email) RETURNING id"
    );
    $statement->execute(['shop_id' => $data['new_shop_id'], 'email' => $data['emails']['invited']]);
    $data['account_ids']['invited'] = (int) $statement->fetchColumn();

    return $data;
}

function delete_test_data(PDO $database, array $data): void
{
    $account_ids = implode(',', array_map('intval', $data['account_ids']));
    $shop_ids = implode(',', [(int) $data['shop_id'], (int) $data['new_shop_id']]);

    $database->exec("DELETE FROM activity_log WHERE account_id IN ({$account_ids}) OR shop_id IN ({$shop_ids})");
    $database->exec("DELETE FROM account_tokens WHERE account_id IN ({$account_ids})");
    $database->exec("DELETE FROM accounts WHERE id IN ({$account_ids})");
    $database->exec("DELETE FROM branches WHERE shop_id IN ({$shop_ids})");
    $database->exec("DELETE FROM shops WHERE id IN ({$shop_ids})");
    $database->prepare("DELETE FROM login_attempts WHERE email LIKE :pattern")
        ->execute(['pattern' => '%' . TEST_EMAIL_DOMAIN]);
}

/* ---------- Tests ---------- */

function test_permission_rules(array $data): void
{
    echo "\nPermission rules (account_can)\n";
    $load = fn ($key) => find_account_by_email($data['emails'][$key]);

    $admin = $load('admin');
    $manager = $load('manager');
    $seller = $load('seller');
    $stock_only = $load('stock_only');
    $disabled = $load('disabled');

    check('admin can use admin pages', account_can($admin, 'admin'));
    check('admin cannot sell', !account_can($admin, 'sell'));
    check('manager can approve and see cost', account_can($manager, 'approve') && account_can($manager, 'view_cost'));
    check('manager cannot use admin pages', !account_can($manager, 'admin'));
    check('branch with sell permission can sell', account_can($seller, 'sell'));
    check('branch cannot approve its own discounts', !account_can($seller, 'approve'));
    check('branch cannot see cost prices', !account_can($seller, 'view_cost'));
    check('branch without sell permission cannot sell', !account_can($stock_only, 'sell'));
    check('every branch can view inventory', account_can($stock_only, 'view_inventory'));
    check('disabled account can do nothing', !account_can($disabled, 'view_inventory'));

    check('branch acts only on its own branch',
        account_can_act_on_branch($seller, $data['branch_a_id']) && !account_can_act_on_branch($seller, $data['branch_b_id']));
    check('manager acts on all branches of the shop',
        account_can_act_on_branch($manager, $data['branch_a_id']) && account_can_act_on_branch($manager, $data['branch_b_id']));
    check('admin acts on no branch records', get_allowed_branch_ids($admin) === []);
}

function test_login(array $data): void
{
    echo "\nSign-in over HTTP\n";

    $browser = new_browser();
    open_login_page($browser);
    $response = http_request($browser, 'POST', '/api/login.php',
        ['email' => $data['emails']['manager'], 'password' => $data['passwords']['manager']], false);
    check('login without CSRF token is rejected (403)', $response['status'] === 403);

    $response = log_in($browser, $data['emails']['manager'], 'wrong-password-123');
    check('wrong password is rejected (401 INVALID_CREDENTIALS)',
        $response['status'] === 401 && $response['json']['error'] === 'INVALID_CREDENTIALS');

    $response = log_in($browser, 'nobody' . TEST_EMAIL_DOMAIN, 'whatever-123');
    check('unknown email gives the same error as a wrong password',
        $response['status'] === 401 && $response['json']['error'] === 'INVALID_CREDENTIALS');

    $response = log_in($browser, "' OR 1=1 --" . TEST_EMAIL_DOMAIN, 'whatever-123');
    check('SQL injection attempt in the email is rejected as invalid input', $response['status'] === 422);

    $response = log_in($browser, $data['emails']['disabled'], $data['passwords']['disabled']);
    check('disabled account cannot sign in even with the right password',
        $response['status'] === 401 && $response['json']['error'] === 'ACCOUNT_INACTIVE');

    $response = log_in($browser, strtoupper($data['emails']['manager']), $data['passwords']['manager']);
    check('correct password signs in (email is case-insensitive)', $response['status'] === 200);
    check('login response never contains the password hash', !str_contains($response['body'], 'password_hash'));
    check('manager is sent to /overview.php', ($response['json']['account']['home_path'] ?? '') === '/overview.php');

    $response = http_request($browser, 'GET', '/api/me.php');
    check('/api/me.php returns the signed-in manager', ($response['json']['account']['role'] ?? '') === 'manager');

    $response = http_request($browser, 'GET', '/index.php', null, false);
    check('signed-in user opening the login page is redirected home', $response['location'] === '/overview.php');

    $response = http_request($browser, 'POST', '/api/logout.php', []);
    check('logout succeeds', $response['status'] === 200);
    $response = http_request($browser, 'GET', '/api/me.php');
    check('after logout /api/me.php returns 401', $response['status'] === 401);
}

function test_page_permissions(array $data): void
{
    echo "\nPage access checked on the server\n";

    $anonymous = new_browser();
    $response = http_request($anonymous, 'GET', '/overview.php', null, false);
    check('signed-out visitor is redirected to the login page', $response['status'] === 302 && $response['location'] === '/index.php');

    $expected = [
        // account       page                status
        ['manager',    '/overview.php',  200],
        ['manager',    '/admin.php',     403],
        ['admin',      '/admin.php',     200],
        ['admin',      '/sales.php',     403],
        ['seller',     '/sales.php',     200],
        ['seller',     '/overview.php',  403],
        ['stock_only', '/sales.php',     403],
        ['stock_only', '/inventory.php', 200],
    ];

    foreach ($expected as [$account_key, $page, $expected_status]) {
        $browser = new_browser();
        log_in($browser, $data['emails'][$account_key], $data['passwords'][$account_key]);
        $response = http_request($browser, 'GET', $page, null, false);
        check("{$account_key} opening {$page} gets {$expected_status}", $response['status'] === $expected_status);
    }

    $browser = new_browser();
    $response = log_in($browser, $data['emails']['stock_only'], $data['passwords']['stock_only']);
    check('branch without sell permission is sent to /inventory.php', ($response['json']['account']['home_path'] ?? '') === '/inventory.php');
}

function test_disabling_takes_effect_immediately(PDO $database, array $data): void
{
    echo "\nChanges apply to sessions that are already open\n";

    $browser = new_browser();
    log_in($browser, $data['emails']['seller'], $data['passwords']['seller']);

    $database->prepare('UPDATE accounts SET can_sell = FALSE WHERE id = :id')->execute(['id' => $data['account_ids']['seller']]);
    $response = http_request($browser, 'GET', '/sales.php', null, false);
    check('removing the sell permission blocks /sales.php at once', $response['status'] === 403);

    $database->prepare("UPDATE branches SET is_active = FALSE WHERE id = :id")->execute(['id' => $data['branch_a_id']]);
    $response = http_request($browser, 'GET', '/api/me.php');
    check('deactivating the branch ends the branch session', $response['status'] === 401);
}

function test_activation(PDO $database, array $data): void
{
    echo "\nAccount activation (FR04)\n";

    $token = create_activation_token($data['account_ids']['invited']);
    $browser = new_browser();

    $response = log_in($browser, $data['emails']['invited'], 'any-password-123');
    check('invited account cannot sign in before activation', $response['status'] === 401);

    $response = http_request($browser, 'GET', '/activate.php?token=' . $token, null, false);
    check('activation page shows the invited email', str_contains($response['body'], $data['emails']['invited']));
    preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $response['body'], $match);
    $browser['csrf'] = $match[1] ?? '';

    $response = http_request($browser, 'POST', '/api/activate.php', ['token' => $token, 'password' => 'short']);
    check('too-short password is rejected', ($response['json']['error'] ?? '') === 'PASSWORD_TOO_SHORT');

    $new_password = random_password();
    $response = http_request($browser, 'POST', '/api/activate.php', ['token' => $token, 'password' => $new_password]);
    check('activation with a valid token succeeds', $response['status'] === 200);

    $response = http_request($browser, 'POST', '/api/activate.php', ['token' => $token, 'password' => random_password()]);
    check('the same activation link cannot be used twice', ($response['json']['error'] ?? '') === 'TOKEN_INVALID');

    $statement = $database->prepare('SELECT status FROM shops WHERE id = :id');
    $statement->execute(['id' => $data['new_shop_id']]);
    check('activating the manager activates the shop', $statement->fetchColumn() === 'active');

    $statement = $database->prepare('SELECT password_hash FROM accounts WHERE id = :id');
    $statement->execute(['id' => $data['account_ids']['invited']]);
    $stored_hash = $statement->fetchColumn();
    check('password is stored as a hash, not as plain text',
        $stored_hash !== $new_password && password_verify($new_password, $stored_hash));

    $response = log_in($browser, $data['emails']['invited'], $new_password);
    check('activated manager can sign in with the new password', $response['status'] === 200);
}

function test_rate_limit(array $data): void
{
    echo "\nProtection against password guessing\n";

    $browser = new_browser();
    for ($attempt = 1; $attempt <= MAX_FAILED_LOGINS_PER_EMAIL; $attempt++) {
        log_in($browser, $data['emails']['admin'], 'wrong-password-' . $attempt);
    }
    $response = log_in($browser, $data['emails']['admin'], $data['passwords']['admin']);
    check('after 5 wrong passwords even the right one is refused for 15 minutes (429)', $response['status'] === 429);
}

/* ---------- Run ---------- */

$database = get_database_connection();
$test_data = create_test_data($database);

try {
    test_permission_rules($test_data);
    test_login($test_data);
    test_page_permissions($test_data);
    test_disabling_takes_effect_immediately($database, $test_data);
    test_activation($database, $test_data);
    test_rate_limit($test_data);
} finally {
    delete_test_data($database, $test_data);
}

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
