<?php
/*
 * Activation -> sign-in round trip, and the show / hide password (eye) buttons.
 *
 * 1. Start the app:  musagh-php\scripts\start-app.cmd
 * 2. Run:            C:\xampp\php\php.exe musagh-php/tests/login_password_test.php
 *
 * - Activates test accounts through the real activation API with different kinds of passwords
 *   (spaces, Arabic letters and digits, symbols, the 72-byte maximum) and checks that exactly the
 *   same password signs in, and that a slightly different one does not.
 * - Checks the login and activation pages: password hidden by default, eye button, labels in both
 *   languages, the username field that tells password managers which account a password is for.
 *
 * Test data only (CR numbers TEST-..., emails @musagh-test.invalid), deleted at the end.
 * Passwords, password hashes and activation tokens are never printed.
 */

require_once __DIR__ . '/test_helpers.php';
require_once __DIR__ . '/../src/database.php';
require_once __DIR__ . '/../src/auth.php';

$suffix = bin2hex(random_bytes(4));

function insert_row(PDO $database, string $sql, array $params): int
{
    $statement = $database->prepare($sql . ' RETURNING id');
    $statement->execute($params);
    return (int) $statement->fetchColumn();
}

function delete_test_data(PDO $database, string $suffix): void
{
    $shop_ids = $database->query("SELECT id FROM shops WHERE cr_number LIKE 'TEST-%-{$suffix}'")->fetchAll(PDO::FETCH_COLUMN);
    if ($shop_ids !== []) {
        $shops = implode(',', array_map('intval', $shop_ids));
        $database->exec("DELETE FROM activity_log WHERE shop_id IN ({$shops})");
        $database->exec("DELETE FROM account_tokens WHERE account_id IN (SELECT id FROM accounts WHERE shop_id IN ({$shops}))");
        $database->exec("DELETE FROM accounts WHERE shop_id IN ({$shops})");
        $database->exec("DELETE FROM branches WHERE shop_id IN ({$shops})");
        $database->exec("DELETE FROM shop_settings WHERE shop_id IN ({$shops})");
        $database->exec("DELETE FROM shops WHERE id IN ({$shops})");
    }
    $database->prepare('DELETE FROM login_attempts WHERE email LIKE :pattern')->execute(['pattern' => '%' . TEST_EMAIL_DOMAIN]);
}

/** A new shop (pending activation) with an invited manager and its activation link. */
function create_invited_manager(PDO $database, string $label, string $suffix): array
{
    $shop_id = insert_row($database, "INSERT INTO shops (name_ar, name_en, cr_number, status) VALUES (:n, :n, :cr, 'pending_activation')",
        ['n' => 'Shop ' . $label, 'cr' => 'TEST-' . $label . '-' . $suffix]);
    $database->prepare('INSERT INTO shop_settings (shop_id) VALUES (:id)')->execute(['id' => $shop_id]);
    $email = 'Manager.' . $label . '-' . $suffix . TEST_EMAIL_DOMAIN;   // Mixed case on purpose
    $account_id = insert_row($database,
        "INSERT INTO accounts (role, shop_id, display_name_ar, display_name_en, email, status) VALUES ('manager', :shop, 'مدير', 'Manager', :email, 'invited')",
        ['shop' => $shop_id, 'email' => $email]);
    $token = create_activation_token($account_id);   // Kept in memory only, never printed
    return ['shop_id' => $shop_id, 'account_id' => $account_id, 'email' => $email, 'link' => BASE_URL . '/activate.php?token=' . $token];
}

/** Signs in with a fresh browser. Returns the HTTP status. */
function sign_in_status(string $email, string $password): int
{
    $browser = new_browser();
    return log_in($browser, $email, $password)['status'];
}

/* ---------- 1. Activation then sign-in with the same password ---------- */

function test_round_trip(PDO $database, string $suffix): void
{
    echo "1. Activate, then sign in with exactly the same password\n";
    $passwords = [
        'plain letters and digits'           => 'MusaghGold2026',
        'symbols'                            => 'Gold#Ring$2026!&<>"\'',
        'spaces at the start and end'        => '  gold ring 2026  ',
        'Arabic letters and Arabic digits'   => 'ذهب-مصاغ-٢٠٢٦',
        'the 72-byte maximum'                => str_repeat('a1B!', 18),
    ];
    $number = 0;
    foreach ($passwords as $kind => $password) {
        $number++;
        $manager = create_invited_manager($database, 'RT' . $number, $suffix);
        $activation = activate_with_link($manager['link'], $password);
        check("{$kind}: activation succeeds", $activation['status'] === 200);
        check("{$kind}: the same password signs in", sign_in_status($manager['email'], $password) === 200);
        check("{$kind}: the email works in any letter case and with spaces around it",
            sign_in_status('  ' . strtoupper($manager['email']) . ' ', $password) === 200);
        if (trim($password) !== $password) {
            check("{$kind}: the password is used exactly as typed (trimmed spaces = different password)",
                sign_in_status($manager['email'], trim($password)) === 401);
        }
        check("{$kind}: a different password is refused (also one that only adds a letter at the end)",
            sign_in_status($manager['email'], $password . 'x') === 401);
        $row = $database->query('SELECT status, password_hash IS NOT NULL AS has_hash FROM accounts WHERE id = ' . $manager['account_id'])->fetch();
        check("{$kind}: the account is active with a stored password hash", $row['status'] === 'active' && $row['has_hash'] === true);
        check("{$kind}: no response contains the password", !str_contains(json_encode($activation['json']), $password));
    }

    $manager = create_invited_manager($database, 'LONG', $suffix);
    $activation = activate_with_link($manager['link'], str_repeat('ذ', 40));   // 40 Arabic letters = 80 bytes
    check('a password longer than 72 bytes is refused at activation (not silently cut)', $activation['status'] === 422
        && ($activation['json']['error'] ?? '') === 'PASSWORD_TOO_LONG');
}

/* ---------- 2. The pages ---------- */

function test_pages(PDO $database, string $suffix): void
{
    echo "\n2. Login page\n";
    $browser = new_browser();
    $login = http_request($browser, 'GET', '/index.php', null, false)['body'];
    check('the password is hidden by default (type="password")', preg_match('/<input[^>]*id="password"[^>]*type="password"/', $login) === 1);
    check('the eye button controls the password field', preg_match('/<button type="button" class="password-toggle" data-password-toggle="password" aria-controls="password" aria-pressed="false"/', $login) === 1);
    check('the eye button has labels in both languages', str_contains($login, 'data-ar-title="إظهار كلمة المرور" data-en-title="Show password"'));
    check('the eye button is hidden until its script runs (works without JavaScript)', preg_match('/class="password-toggle"[^>]*hidden>/', $login) === 1);
    check('the eye and eye-off icons are drawn', str_contains($login, 'password-toggle-show') && str_contains($login, 'password-toggle-hide'));
    check('password-toggle.js is loaded', str_contains($login, '/assets/js/password-toggle.js'));
    check('the email field is the username for password managers', preg_match('/id="email"[^>]*autocomplete="username"/', $login) === 1);
    check('the password field asks for the current password', preg_match('/id="password"[^>]*autocomplete="current-password"/', $login) === 1);
    check('Arabic is the default (right-to-left)', str_contains($login, '<html lang="ar" dir="rtl">'));
    $english = new_browser('musagh_lang=en');
    check('English renders left-to-right', str_contains(http_request($english, 'GET', '/index.php', null, false)['body'], '<html lang="en" dir="ltr">'));

    echo "\n3. Activation page\n";
    $manager = create_invited_manager($database, 'PAGE', $suffix);
    $page = http_request($browser, 'GET', substr($manager['link'], strlen(BASE_URL)), null, false)['body'];
    check('the account email is the form\'s username (read-only)', preg_match('/id="activate-email" name="username" type="email" dir="ltr" autocomplete="username"\s+value="'
        . preg_quote(htmlspecialchars($manager['email'], ENT_QUOTES), '/') . '" readonly>/', $page) === 1);
    check('both password fields are hidden by default', preg_match('/id="password" type="password"/', $page) === 1 && preg_match('/id="password-confirm" type="password"/', $page) === 1);
    check('both password fields have their own eye button', str_contains($page, 'data-password-toggle="password"') && str_contains($page, 'data-password-toggle="password-confirm"'));
    check('both ask for a new password', substr_count($page, 'autocomplete="new-password"') === 2);
    check('password-toggle.js is loaded before activate.js', strpos($page, 'password-toggle.js') !== false && strpos($page, 'password-toggle.js') < strpos($page, 'activate.js'));
    check('the activation page never contains the password hash', !str_contains($page, '$2y$'));
    $invalid = http_request($browser, 'GET', '/activate.php?token=' . str_repeat('ab', 32), null, false)['body'];
    check('an invalid link shows no form and no password field', !str_contains($invalid, 'id="activate-form"') && !str_contains($invalid, 'type="password"'));

    echo "\n4. Other pages with passwords\n";
    $forgot = http_request($browser, 'GET', '/forgot-password.php', null, false)['body'];
    check('the forgot-password page has no password field yet (email reset comes later)', !str_contains($forgot, 'type="password"'));
}

/* ---------- Run ---------- */

$database = get_database_connection();
$real_counts = fn () => $database->query(
    "SELECT (SELECT COUNT(*) FROM shops WHERE cr_number NOT LIKE 'TEST-%') || '/' ||
            (SELECT COUNT(*) FROM accounts WHERE email NOT LIKE '%" . TEST_EMAIL_DOMAIN . "') || '/' ||
            (SELECT string_agg(id || ':' || status || ':' || md5(coalesce(password_hash, '')), ',' ORDER BY id) FROM accounts WHERE email NOT LIKE '%" . TEST_EMAIL_DOMAIN . "')"
)->fetchColumn();
$before = $real_counts();

try {
    test_round_trip($database, $suffix);
    test_pages($database, $suffix);
} finally {
    delete_test_data($database, $suffix);
}

echo "\nCleanup\n";
check('all test shops and accounts were removed', (int) $database->query("SELECT COUNT(*) FROM shops WHERE cr_number LIKE 'TEST-%-{$suffix}'")->fetchColumn() === 0
    && (int) $database->query("SELECT COUNT(*) FROM accounts WHERE email LIKE '%-{$suffix}" . TEST_EMAIL_DOMAIN . "'")->fetchColumn() === 0);
check('real accounts are untouched (same accounts, statuses and passwords)', $real_counts() === $before);

print_summary_and_exit();
