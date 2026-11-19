<?php
/*
 * Password reset tests: request, email, single-use 60-minute links, rate limits,
 * eligibility (admins and managers only), session invalidation and audit log.
 *
 * 1. Start the server:  C:\xampp\php\php.exe -S localhost:8000 -t musagh-php/public
 * 2. Run:               C:\xampp\php\php.exe musagh-php/tests/password_reset_test.php
 *
 * Needs mail.mode = 'outbox' (the reset links are read from storage/outbox/).
 * The test creates its own shops and accounts (emails end in @musagh-test.invalid) and deletes
 * them, their emails and its own reset-request log rows at the end.
 */

require_once __DIR__ . '/test_helpers.php';
require_once __DIR__ . '/../src/password_reset.php';
require_once __DIR__ . '/../src/permissions.php';

const OUTBOX_FOLDER = __DIR__ . '/../storage/outbox';

/* ---------- Test data ---------- */

function create_test_data(PDO $database): array
{
    $suffix = bin2hex(random_bytes(4));
    $data = ['passwords' => [], 'emails' => [], 'account_ids' => [], 'shop_ids' => []];

    $insert_shop = $database->prepare(
        "INSERT INTO shops (name_ar, name_en, cr_number, status) VALUES ('محل اختبار', 'Test shop', :cr, :status) RETURNING id"
    );
    foreach (['active', 'suspended'] as $status) {
        $insert_shop->execute(['cr' => 'TEST-' . $suffix . '-' . $status, 'status' => $status]);
        $data['shop_ids'][$status] = (int) $insert_shop->fetchColumn();
    }
    $statement = $database->prepare("INSERT INTO branches (shop_id, name_ar, name_en) VALUES (:shop_id, 'فرع', 'Branch') RETURNING id");
    $statement->execute(['shop_id' => $data['shop_ids']['active']]);
    $branch_id = (int) $statement->fetchColumn();

    $insert_account = $database->prepare(
        "INSERT INTO accounts (role, shop_id, branch_id, display_name_ar, display_name_en, email, password_hash, status)
         VALUES (:role, :shop_id, :branch_id, :name_ar, :name_en, :email, :hash, :status) RETURNING id"
    );
    $accounts = [
        // key                role       shop         branch      status
        'admin'           => ['admin',   null,        null,       'active'],
        'manager'         => ['manager', 'active',    null,       'active'],
        'branch'          => ['branch',  'active',    $branch_id, 'active'],
        'suspended_mgr'   => ['manager', 'suspended', null,       'active'],
        'disabled_admin'  => ['admin',   null,        null,       'disabled'],
        'race_admin'      => ['admin',   null,        null,       'active'],
    ];
    foreach ($accounts as $key => [$role, $shop_key, $branch, $status]) {
        $password = random_password();
        $data['passwords'][$key] = $password;
        $data['emails'][$key] = 'reset-' . $key . '-' . $suffix . TEST_EMAIL_DOMAIN;
        $insert_account->execute([
            'role'      => $role,
            'shop_id'   => $shop_key === null ? null : $data['shop_ids'][$shop_key],
            'branch_id' => $branch,
            'name_ar'   => 'اختبار ' . $key,
            'name_en'   => 'Test ' . $key,
            'email'     => $data['emails'][$key],
            'hash'      => password_hash($password, PASSWORD_DEFAULT),
            'status'    => $status,
        ]);
        $data['account_ids'][$key] = (int) $insert_account->fetchColumn();
    }
    $data['suffix'] = $suffix;
    $data['started_at'] = $database->query('SELECT now()')->fetchColumn();
    return $data;
}

function delete_test_data(PDO $database, array $data): void
{
    $account_ids = implode(',', array_map('intval', $data['account_ids']));
    $shop_ids = implode(',', array_map('intval', $data['shop_ids']));

    $database->exec("DELETE FROM activity_log WHERE account_id IN ({$account_ids}) OR shop_id IN ({$shop_ids})");
    // Reset requests for unknown emails (no account) made by this test run
    $database->prepare(
        "DELETE FROM activity_log WHERE action = 'password_reset_requested' AND account_id IS NULL AND created_at >= :started_at"
    )->execute(['started_at' => $data['started_at']]);
    $database->exec("DELETE FROM account_tokens WHERE account_id IN ({$account_ids})");
    $database->exec("DELETE FROM accounts WHERE id IN ({$account_ids})");
    $database->exec("DELETE FROM branches WHERE shop_id IN ({$shop_ids})");
    $database->exec("DELETE FROM shops WHERE id IN ({$shop_ids})");
    $database->prepare('DELETE FROM login_attempts WHERE email LIKE :pattern')->execute(['pattern' => '%' . TEST_EMAIL_DOMAIN]);

    foreach (glob(OUTBOX_FOLDER . '/*.txt') ?: [] as $file) {
        if (str_contains((string) file_get_contents($file), TEST_EMAIL_DOMAIN)) {
            unlink($file);
        }
    }
}

/* ---------- Helpers ---------- */

/** Emails in the outbox for this address, oldest first. */
function emails_to(string $address): array
{
    $files = glob(OUTBOX_FOLDER . '/*.txt') ?: [];
    sort($files);
    $emails = [];
    foreach ($files as $file) {
        $content = (string) file_get_contents($file);
        if (str_starts_with($content, "To: {$address}\n")) {
            $emails[] = $content;
        }
    }
    return $emails;
}

function reset_token_in(string $email): ?string
{
    return preg_match('#/reset-password\.php\?token=([0-9a-f]{64})#', $email, $match) ? $match[1] : null;
}

function request_reset(string $email, bool $send_csrf = true): array
{
    $browser = new_browser();
    http_request($browser, 'GET', '/forgot-password.php', null, false);
    if (!$send_csrf) {
        $browser['csrf'] = '';
    }
    return post_api($browser, '/api/forgot-password.php', ['email' => $email]);
}

function submit_reset(string $token, string $password): array
{
    $browser = new_browser();
    http_request($browser, 'GET', '/reset-password.php?token=' . $token, null, false);
    return post_api($browser, '/api/reset-password.php', ['token' => $token, 'password' => $password]);
}

/** Signs in with a new browser (no cookies). */
function log_in_fresh(string $email, string $password): array
{
    $browser = new_browser();
    return log_in($browser, $email, $password);
}

function count_reset_tokens(PDO $database, int $account_id): int
{
    $statement = $database->prepare("SELECT COUNT(*) FROM account_tokens WHERE account_id = :id AND purpose = 'password_reset'");
    $statement->execute(['id' => $account_id]);
    return (int) $statement->fetchColumn();
}

/* ---------- Tests ---------- */

function test_request_answers(PDO $database, array $data): void
{
    echo "\nRequesting a reset link\n";

    $browser = new_browser();
    $page = http_request($browser, 'GET', '/forgot-password.php', null, false);
    check('the forgot-password page shows the email form', $page['status'] === 200 && str_contains($page['body'], 'id="forgot-form"'));

    check('a request without the CSRF token is refused (403)', request_reset($data['emails']['admin'], false)['status'] === 403);
    check('an invalid email is refused (422)', request_reset('not-an-email')['status'] === 422);

    $unknown = request_reset('nobody-' . bin2hex(random_bytes(4)) . TEST_EMAIL_DOMAIN);
    $admin = request_reset($data['emails']['admin']);
    check('an unknown email gets the generic answer (200)', $unknown['status'] === 200 && $unknown['json'] === ['requested' => true]);
    check('an eligible email gets exactly the same answer', $admin['status'] === 200 && $admin['body'] === $unknown['body']);

    foreach (['branch' => 'a branch account', 'suspended_mgr' => 'a manager of a suspended shop', 'disabled_admin' => 'a disabled admin'] as $key => $label) {
        $response = request_reset($data['emails'][$key]);
        check("{$label} gets the generic answer", $response['status'] === 200 && $response['body'] === $unknown['body']);
        check("{$label} gets no reset link or email",
            count_reset_tokens($database, $data['account_ids'][$key]) === 0 && emails_to($data['emails'][$key]) === []);
    }
}

function test_reset_link(PDO $database, array $data): void
{
    echo "\nReset links: hashed, 60 minutes, single use, older links cancelled\n";

    $emails = emails_to($data['emails']['admin']);
    $first_token = reset_token_in(end($emails) ?: '');
    check('the admin received a bilingual reset email with a link',
        $first_token !== null && str_contains(end($emails), 'إعادة تعيين') && str_contains(end($emails), 'valid for 60 minutes'));

    $statement = $database->prepare(
        "SELECT token_hash, EXTRACT(EPOCH FROM (expires_at - created_at)) AS seconds
           FROM account_tokens WHERE account_id = :id AND purpose = 'password_reset' ORDER BY id DESC LIMIT 1"
    );
    $statement->execute(['id' => $data['account_ids']['admin']]);
    $row = $statement->fetch();
    check('only the SHA-256 hash of the token is stored', $row !== false && $row['token_hash'] === hash('sha256', (string) $first_token));
    check('the link expires after 60 minutes', $row !== false && abs((float) $row['seconds'] - 3600) < 5);

    $browser = new_browser();
    $page = http_request($browser, 'GET', '/reset-password.php?token=' . $first_token, null, false);
    check('a valid link shows the new-password form', str_contains($page['body'], 'id="reset-form"'));

    request_reset($data['emails']['admin']);
    $emails = emails_to($data['emails']['admin']);
    $second_token = reset_token_in(end($emails));
    check('a new request sends a different link', $second_token !== null && $second_token !== $first_token);
    $page = http_request($browser, 'GET', '/reset-password.php?token=' . $first_token, null, false);
    check('the older link no longer works', str_contains($page['body'], 'err.RESET_TOKEN_INVALID') && !str_contains($page['body'], 'id="reset-form"'));
    check('the older link is refused by the API (400)', submit_reset($first_token, random_password())['status'] === 400);

    $page = http_request($browser, 'GET', '/reset-password.php?token=' . str_repeat('ab', 32), null, false);
    check('an unknown link shows the invalid-link message', str_contains($page['body'], 'err.RESET_TOKEN_INVALID'));

    $short = submit_reset($second_token, 'short');
    check('a too-short password is refused (422) and the link stays usable',
        $short['status'] === 422 && ($short['json']['error'] ?? '') === 'PASSWORD_TOO_SHORT' && find_account_for_reset_token($second_token) !== null);

    // A session that was open before the reset, and a failed login to be cleared
    $old_session = new_browser();
    log_in($old_session, $data['emails']['admin'], $data['passwords']['admin']);
    check('the admin session works before the reset', http_request($old_session, 'GET', '/api/me.php')['status'] === 200);
    log_in_fresh($data['emails']['admin'], 'wrong-password-before-reset');

    $new_password = random_password();
    $reset = submit_reset($second_token, $new_password);
    check('the reset succeeds (200)', $reset['status'] === 200 && ($reset['json']['reset'] ?? false) === true);
    check('the same link cannot be used twice (400)', submit_reset($second_token, random_password())['status'] === 400);

    check('the session opened before the reset is signed out (401)', http_request($old_session, 'GET', '/api/me.php')['status'] === 401);
    check('the old password no longer works', log_in_fresh($data['emails']['admin'], $data['passwords']['admin'])['status'] === 401);
    $login = log_in_fresh($data['emails']['admin'], $new_password);
    check('the new password works and the admin keeps the admin home',
        $login['status'] === 200 && $login['json']['account']['home_path'] === get_home_path(find_account_by_email($data['emails']['admin'])));

    $statement = $database->prepare('SELECT COUNT(*) FROM login_attempts WHERE lower(email) = lower(:email)');
    $statement->execute(['email' => $data['emails']['admin']]);
    check('failed sign-ins of the account are cleared', (int) $statement->fetchColumn() === 0);

    $emails = emails_to($data['emails']['admin']);
    check('a bilingual "password changed" email was sent',
        str_contains(end($emails), 'تم تغيير كلمة مرور') && str_contains(end($emails), 'password of your Musagh account was changed'));

    // Expired link
    $plain = bin2hex(random_bytes(32));
    $database->prepare(
        "INSERT INTO account_tokens (account_id, purpose, token_hash, expires_at, created_at)
         VALUES (:id, 'password_reset', :hash, now() - interval '1 minute', now() - interval '2 hours')"
    )->execute(['id' => $data['account_ids']['admin'], 'hash' => hash('sha256', $plain)]);
    check('an expired link is refused (400)', submit_reset($plain, random_password())['status'] === 400);

    // Activation links cannot be used as reset links
    $activation = create_activation_token($data['account_ids']['manager']);
    check('an activation link is not accepted as a reset link', submit_reset($activation, random_password())['status'] === 400);
}

function test_manager_and_eligibility(PDO $database, array $data): void
{
    echo "\nManagers, and accounts that lose eligibility\n";

    request_reset($data['emails']['manager']);
    $emails = emails_to($data['emails']['manager']);
    $token = reset_token_in(end($emails) ?: '');
    check('a shop manager receives a reset link', $token !== null);

    // The shop is suspended after the link was sent: the link stops working
    $database->prepare("UPDATE shops SET status = 'suspended' WHERE id = :id")->execute(['id' => $data['shop_ids']['active']]);
    check('a link stops working when the manager\'s shop is suspended', submit_reset((string) $token, random_password())['status'] === 400);
    $database->prepare("UPDATE shops SET status = 'active' WHERE id = :id")->execute(['id' => $data['shop_ids']['active']]);

    $new_password = random_password();
    check('the link works again once the shop is active', submit_reset((string) $token, $new_password)['status'] === 200);
    $login = log_in_fresh($data['emails']['manager'], $new_password);
    check('the manager signs in with the new password and keeps the manager role',
        $login['status'] === 200 && ($login['json']['account']['role'] ?? '') === 'manager');

    // A reset link created directly for a branch account is still refused
    $plain = bin2hex(random_bytes(32));
    $database->prepare(
        "INSERT INTO account_tokens (account_id, purpose, token_hash, expires_at) VALUES (:id, 'password_reset', :hash, now() + interval '1 hour')"
    )->execute(['id' => $data['account_ids']['branch'], 'hash' => hash('sha256', $plain)]);
    check('a branch account cannot reset by email, even with a token', submit_reset($plain, random_password())['status'] === 400);
}

function test_rate_limits(PDO $database, array $data): void
{
    echo "\nRate limits\n";

    // The manager already used 1 of 3 links this hour
    request_reset($data['emails']['manager']);
    request_reset($data['emails']['manager']);
    $before = count_reset_tokens($database, $data['account_ids']['manager']);
    $response = request_reset($data['emails']['manager']);
    check('after 3 links in an hour, no new link is created for that email', count_reset_tokens($database, $data['account_ids']['manager']) === $before);
    check('... and the answer is still the generic one (200)', $response['status'] === 200 && $response['json'] === ['requested' => true]);

    $statement = $database->prepare(
        "SELECT COUNT(*) FROM activity_log
          WHERE action = 'password_reset_requested'
            AND ip_address = (SELECT ip_address FROM activity_log WHERE action = 'password_reset_requested' ORDER BY id DESC LIMIT 1)
            AND created_at > now() - interval '60 minutes'"
    );
    $statement->execute();
    $used = (int) $statement->fetchColumn();
    for ($i = $used; $i < MAX_RESET_REQUESTS_PER_IP; $i++) {
        request_reset('nobody-' . bin2hex(random_bytes(4)) . TEST_EMAIL_DOMAIN);
    }
    $limited = request_reset('nobody-' . bin2hex(random_bytes(4)) . TEST_EMAIL_DOMAIN);
    check('the same IP is limited after 10 requests in an hour (429)',
        $limited['status'] === 429 && ($limited['json']['error'] ?? '') === 'RESET_TOO_MANY_REQUESTS');
}

function test_audit_log(PDO $database, array $data): void
{
    echo "\nAudit log\n";

    $statement = $database->prepare(
        "SELECT action, details FROM activity_log WHERE account_id = :id AND action LIKE 'password_reset_%' ORDER BY id"
    );
    $statement->execute(['id' => $data['account_ids']['admin']]);
    $rows = $statement->fetchAll();
    $actions = array_column($rows, 'action');
    check('requests and the completed reset are logged',
        in_array('password_reset_requested', $actions, true) && in_array('password_reset_completed', $actions, true));

    $statement = $database->prepare(
        "SELECT string_agg(details || ' ' || record_id, ' ') FROM activity_log
          WHERE action LIKE 'password_reset_%' AND created_at >= :started_at"
    );
    $statement->execute(['started_at' => $data['started_at']]);
    $all_details = (string) $statement->fetchColumn();
    check('the log never contains an email address or a token',
        !str_contains($all_details, '@') && preg_match('/[0-9a-f]{64}/', $all_details) !== 1);
}

function run_workers(array $jobs): array
{
    $start_at = microtime(true) + 1.5;   // every worker waits for this moment
    $processes = [];
    foreach ($jobs as $job) {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/password_reset_race_worker.php')
                 . ' ' . escapeshellarg(sprintf('%.6f', $start_at)) . ' ' . implode(' ', array_map('escapeshellarg', $job));
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $processes[] = [$process, $pipes];
    }
    $results = [];
    foreach ($processes as [$process, $pipes]) {
        $results[] = json_decode((string) stream_get_contents($pipes[1]), true) ?? ['exception' => trim((string) stream_get_contents($pipes[2]))];
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
    }
    return $results;
}

function count_valid_reset_tokens(PDO $database, int $account_id): int
{
    $statement = $database->prepare(
        "SELECT COUNT(*) FROM account_tokens
          WHERE account_id = :id AND purpose = 'password_reset' AND used_at IS NULL AND expires_at > now()"
    );
    $statement->execute(['id' => $account_id]);
    return (int) $statement->fetchColumn();
}

function test_concurrency(PDO $database, array $data): void
{
    echo "
Concurrent requests (separate processes started at the same moment)
";
    $no_exceptions = fn (array $results) => array_filter($results, fn ($r) => isset($r['exception'])) === [];
    $account_id = $data['account_ids']['race_admin'];
    $email = $data['emails']['race_admin'];

    // 8 parallel requests for one account (each from its own IP, so only the per-email limit applies)
    $jobs = [];
    for ($i = 0; $i < 8; $i++) {
        $jobs[] = ['request', $email, 'race-email-' . $i . '-' . $data['suffix']];
    }
    $results = run_workers($jobs);
    $tokens = array_values(array_filter(array_column($results, 'token')));
    check('parallel requests for one account all finish without errors or deadlocks', $no_exceptions($results));
    check('at most 3 links are created for one account (got ' . count($tokens) . ')',
        count($tokens) === MAX_RESET_REQUESTS_PER_EMAIL && count_reset_tokens($database, $account_id) === MAX_RESET_REQUESTS_PER_EMAIL);
    check('exactly one of them is still valid', count_valid_reset_tokens($database, $account_id) === 1);
    $valid = array_values(array_filter($tokens, fn ($t) => find_account_for_reset_token($t) !== null));

    // 15 parallel requests from one IP: exactly 10 may pass
    $ip = 'race-ip-' . $data['suffix'];
    $jobs = [];
    for ($i = 0; $i < 15; $i++) {
        $jobs[] = ['request', 'nobody-' . $i . '-' . $data['suffix'] . TEST_EMAIL_DOMAIN, $ip];
    }
    $results = run_workers($jobs);
    $limited = count(array_filter($results, fn ($r) => ($r['error'] ?? null) === 'RESET_TOO_MANY_REQUESTS'));
    check('parallel requests from one IP finish without errors', $no_exceptions($results));
    check("exactly 10 of 15 parallel requests from one IP pass the limit (limited: {$limited})", $limited === 5);

    // The same link used by 5 processes at once: exactly one succeeds
    $jobs = [];
    for ($i = 0; $i < 5; $i++) {
        $jobs[] = ['reset', (string) ($valid[0] ?? ''), random_password()];
    }
    $results = run_workers($jobs);
    $successes = count(array_filter($results, fn ($r) => ($r['reset'] ?? false) === true));
    check('parallel resets with one link finish without errors', $no_exceptions($results));
    check("a link used 5 times at once works exactly once (successes: {$successes})", count($valid) === 1 && $successes === 1);
    check('no valid link is left after the reset', count_valid_reset_tokens($database, $account_id) === 0);

    // A new request and a reset of the same account at the same moment: no deadlock
    $database->exec("DELETE FROM account_tokens WHERE account_id = {$account_id}");
    $token = create_test_reset_token($database, $account_id);
    $results = run_workers([
        ['reset', $token, random_password()],
        ['request', $email, 'race-mixed-' . $data['suffix']],
        ['request', $email, 'race-mixed2-' . $data['suffix']],
    ]);
    check('a reset and new requests at the same moment finish without deadlock', $no_exceptions($results));
    check('... and leave at most one valid link', count_valid_reset_tokens($database, $account_id) <= 1);
}

function create_test_reset_token(PDO $database, int $account_id): string
{
    $plain = bin2hex(random_bytes(32));
    $database->prepare(
        "INSERT INTO account_tokens (account_id, purpose, token_hash, expires_at) VALUES (:id, 'password_reset', :hash, now() + interval '1 hour')"
    )->execute(['id' => $account_id, 'hash' => hash('sha256', $plain)]);
    return $plain;
}

/* ---------- Run ---------- */

$config = load_config();
if (($config['mail']['mode'] ?? 'outbox') !== 'outbox') {
    exit("This test needs mail.mode = 'outbox'.\n");
}

$database = get_database_connection();
$test_data = create_test_data($database);

try {
    test_request_answers($database, $test_data);
    test_reset_link($database, $test_data);
    test_manager_and_eligibility($database, $test_data);
    test_rate_limits($database, $test_data);
    test_concurrency($database, $test_data);
    test_audit_log($database, $test_data);
} finally {
    delete_test_data($database, $test_data);
}

print_summary_and_exit();
