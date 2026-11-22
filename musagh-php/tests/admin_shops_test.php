<?php
/*
 * Platform administrator tests: shop actions on the Shops page
 * (edit details, suspend, reactivate, cancel a pending registration) and who may use them.
 *
 * 1. Start the app:  musagh-php\scripts\start-app.cmd
 * 2. Run:            C:\xampp\php\php.exe musagh-php/tests/admin_shops_test.php
 *
 * Everything the test creates (emails @musagh-test.invalid, CR numbers TEST-...) is deleted at the end.
 * Real shops and accounts are never changed.
 */

require_once __DIR__ . '/test_helpers.php';
require_once __DIR__ . '/../src/database.php';
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/shops.php';

$suffix = bin2hex(random_bytes(4));
$password = random_password();

/* ---------- Test data ---------- */

function insert_returning_id(PDO $database, string $sql, array $params): int
{
    $statement = $database->prepare($sql . ' RETURNING id');
    $statement->execute($params);
    return (int) $statement->fetchColumn();
}

function create_account(PDO $database, string $role, ?int $shop_id, ?int $branch_id, string $email, string $status, string $password): int
{
    return insert_returning_id($database,
        "INSERT INTO accounts (role, shop_id, branch_id, display_name_ar, display_name_en, email, password_hash, status, can_sell)
         VALUES (:role, :shop, :branch, 'اختبار', 'Test', :email, :hash, :status, TRUE)",
        ['role' => $role, 'shop' => $shop_id, 'branch' => $branch_id, 'email' => $email, 'status' => $status,
         'hash' => $status === 'invited' ? null : password_hash($password, PASSWORD_DEFAULT)]);
}

/**
 * A test shop with a subscription, settings, one branch, a manager and (optionally) a branch account.
 * $status: shop status; $manager_status: invited / active; $subscription_ends: 'Y-m-d'.
 */
function create_test_shop(PDO $database, string $label, string $suffix, string $status, string $manager_status, string $subscription_ends, string $password): array
{
    $shop = ['label' => $label, 'cr' => 'TEST-' . $label . '-' . $suffix];
    $shop['id'] = insert_returning_id($database,
        "INSERT INTO shops (name_ar, name_en, cr_number, phone, status) VALUES (:ar, :en, :cr, '+973 1700 0000', :status)",
        ['ar' => 'محل ' . $label, 'en' => 'Shop ' . $label, 'cr' => $shop['cr'], 'status' => $status]);
    $database->prepare("INSERT INTO subscriptions (shop_id, plan, start_date, end_date) VALUES (:id, 'basic', '2025-01-01', :ends)")
        ->execute(['id' => $shop['id'], 'ends' => $subscription_ends]);
    $database->prepare('INSERT INTO shop_settings (shop_id) VALUES (:id)')->execute(['id' => $shop['id']]);
    $shop['branch_id'] = insert_returning_id($database,
        "INSERT INTO branches (shop_id, name_ar, name_en) VALUES (:id, 'فرع', 'Branch')", ['id' => $shop['id']]);
    $shop['manager_email'] = 'manager-' . $label . '-' . $suffix . TEST_EMAIL_DOMAIN;
    $shop['manager_id'] = create_account($database, 'manager', $shop['id'], null, $shop['manager_email'], $manager_status, $password);
    if ($manager_status === 'active') {
        $shop['branch_email'] = 'branch-' . $label . '-' . $suffix . TEST_EMAIL_DOMAIN;
        $shop['branch_account_id'] = create_account($database, 'branch', $shop['id'], $shop['branch_id'], $shop['branch_email'], 'active', $password);
    }
    return $shop;
}

function delete_test_data(PDO $database, string $suffix): void
{
    $shop_ids = $database->query("SELECT id FROM shops WHERE cr_number LIKE 'TEST-%-{$suffix}'")->fetchAll(PDO::FETCH_COLUMN);
    $account_ids = $database->query("SELECT id FROM accounts WHERE email LIKE '%{$suffix}" . TEST_EMAIL_DOMAIN . "'")->fetchAll(PDO::FETCH_COLUMN);
    $shops = $shop_ids === [] ? '0' : implode(',', array_map('intval', $shop_ids));
    $accounts = $account_ids === [] ? '0' : implode(',', array_map('intval', $account_ids));

    // Subscription billing rows of the test shops (migration 009) go first: they refer to shops, periods and accounts
    if ($database->query("SELECT to_regclass('public.subscription_billing_settings') IS NOT NULL")->fetchColumn()) {
        $database->exec("DELETE FROM subscription_notices WHERE shop_id IN ({$shops})");
        $database->exec("DELETE FROM subscription_events WHERE shop_id IN ({$shops}) OR actor_id IN ({$accounts})");
        $database->exec("DELETE FROM subscription_payments WHERE shop_id IN ({$shops})");
        $database->exec("DELETE FROM subscription_invoices WHERE shop_id IN ({$shops})");
    }
    $database->exec("DELETE FROM activity_log WHERE shop_id IN ({$shops}) OR account_id IN ({$accounts})");
    $database->exec("DELETE FROM account_tokens WHERE account_id IN ({$accounts})");
    $database->exec("UPDATE shops SET status_changed_by = NULL WHERE id IN ({$shops})");
    $database->exec("DELETE FROM accounts WHERE id IN ({$accounts})");
    $database->exec("DELETE FROM branches WHERE shop_id IN ({$shops})");
    $database->exec("DELETE FROM subscriptions WHERE shop_id IN ({$shops})");
    $database->exec("DELETE FROM shop_settings WHERE shop_id IN ({$shops})");
    $database->exec("DELETE FROM shops WHERE id IN ({$shops})");
    $database->prepare('DELETE FROM login_attempts WHERE email LIKE :pattern')->execute(['pattern' => '%' . TEST_EMAIL_DOMAIN]);
    foreach (glob(__DIR__ . '/../storage/outbox/*.txt') ?: [] as $file) {
        if (str_contains((string) file_get_contents($file), $suffix . TEST_EMAIL_DOMAIN)) {
            unlink($file);
        }
    }
}

function shop_row(PDO $database, int $shop_id): array
{
    $statement = $database->prepare('SELECT * FROM shops WHERE id = :id');
    $statement->execute(['id' => $shop_id]);
    return $statement->fetch();
}

function account_status(PDO $database, int $account_id): string
{
    $statement = $database->prepare('SELECT status FROM accounts WHERE id = :id');
    $statement->execute(['id' => $account_id]);
    return (string) $statement->fetchColumn();
}

function count_log(PDO $database, int $shop_id, string $action): int
{
    $statement = $database->prepare('SELECT COUNT(*) FROM activity_log WHERE shop_id = :id AND action = :action');
    $statement->execute(['id' => $shop_id, 'action' => $action]);
    return (int) $statement->fetchColumn();
}

function signed_in_as(string $email, string $password): array
{
    $browser = new_browser();
    log_in($browser, $email, $password);
    return $browser;
}

function shop_edit_body(array $shop, array $changes = []): array
{
    return $changes + [
        'shop_id' => $shop['id'], 'name_ar' => 'محل ' . $shop['label'], 'name_en' => 'Shop ' . $shop['label'],
        'cr_number' => $shop['cr'], 'phone' => '+973 1700 0000', 'address_ar' => '', 'address_en' => '', 'shop_email' => '',
    ];
}

/* ---------- Tests ---------- */

function test_access(array $admin, array $active, string $password): void
{
    echo "\nOnly the platform administrator can use the shop actions\n";
    $manager = signed_in_as($active['manager_email'], $password);
    $branch = signed_in_as($active['branch_email'], $password);
    $visitor = new_browser();
    check('a shop manager cannot open the Shops page (403)', http_request($manager, 'GET', '/admin-shops.php', null, false)['status'] === 403);
    check('a shop manager cannot edit a shop (403)', post_api($manager, '/api/admin/update-shop.php', shop_edit_body($active))['status'] === 403);
    check('a shop manager cannot suspend a shop (403)',
        post_api($manager, '/api/admin/change-shop-status.php', ['shop_id' => $active['id'], 'action' => 'suspend', 'reason' => 'x'])['status'] === 403);
    check('a branch account cannot change a shop (403)',
        post_api($branch, '/api/admin/change-shop-status.php', ['shop_id' => $active['id'], 'action' => 'suspend', 'reason' => 'x'])['status'] === 403);
    check('visitors are refused (401)',
        post_api($visitor, '/api/admin/change-shop-status.php', ['shop_id' => $active['id'], 'action' => 'suspend', 'reason' => 'x'])['status'] === 401);
    $wrong_token = $admin;
    $wrong_token['csrf'] = 'wrong';
    check('the administrator needs a valid CSRF token (403)',
        post_api($wrong_token, '/api/admin/change-shop-status.php', ['shop_id' => $active['id'], 'action' => 'suspend', 'reason' => 'x'])['status'] === 403);
}

function test_actions_column(array $admin, array $active, array $pending): void
{
    echo "\nShops page: Actions column\n";
    $page = http_request($admin, 'GET', '/admin-shops.php', null, false)['body'];
    $row_of = function (string $cr) use ($page): string {
        $start = strpos($page, $cr);
        return $start === false ? '' : substr($page, $start, (int) strpos($page, '</tr>', $start) - $start);
    };
    $active_row = $row_of($active['cr']);
    $pending_row = $row_of($pending['cr']);
    check('an active shop shows Edit and Suspend', str_contains($active_row, 'data-action="edit-shop"') && str_contains($active_row, 'data-status-action="suspend"'));
    check('a pending shop shows Resend activation, Edit and Cancel Registration', str_contains($pending_row, 'data-action="resend-shop-activation"')
        && str_contains($pending_row, 'data-action="edit-shop"') && str_contains($pending_row, 'data-status-action="cancel_registration"'));
    check('the Edit button carries the current values for the prefilled form', str_contains($active_row, 'Shop ' . $active['label']));
}

function test_editing(PDO $database, array $admin, array $active, array $pending): void
{
    echo "\nEdit shop details\n";
    $response = post_api($admin, '/api/admin/update-shop.php', shop_edit_body($active, ['name_ar' => '', 'name_en' => '', 'phone' => 'abc', 'cr_number' => '']));
    $fields = $response['json']['fields'] ?? [];
    check('wrong values are rejected field by field', $response['status'] === 422
        && isset($fields['name_ar'], $fields['cr_number']) && ($fields['phone'] ?? '') === 'invalid_phone');

    $response = post_api($admin, '/api/admin/update-shop.php', shop_edit_body($active, ['cr_number' => ' ' . strtolower($pending['cr']) . ' ']));
    check("another shop's CR number is refused (also with other spaces / letter case)", $response['status'] === 409
        && ($response['json']['fields']['cr_number'] ?? '') === 'duplicate' && shop_row($database, $active['id'])['cr_number'] === $active['cr']);

    $response = post_api($admin, '/api/admin/update-shop.php', shop_edit_body($active, ['name_en' => 'Shop ' . $active['label'] . ' Renamed', 'phone' => '+973 1711 1111']));
    $row = shop_row($database, $active['id']);
    check('valid changes are saved', $response['status'] === 200 && $row['name_en'] === 'Shop ' . $active['label'] . ' Renamed' && $row['phone'] === '+973 1711 1111');
    $statement = $database->prepare("SELECT details FROM activity_log WHERE shop_id = :id AND action = 'shop_updated'");
    $statement->execute(['id' => $active['id']]);
    $details = (string) $statement->fetchColumn();
    check('the edit is in the audit log with old and new values', str_contains($details, 'phone: +973 1700 0000 → +973 1711 1111'));
    check('the shop status is not changed by editing', $row['status'] === 'active');

    $response = post_api($admin, '/api/admin/update-shop.php', shop_edit_body($active, ['name_en' => 'Shop ' . $active['label'] . ' Renamed', 'phone' => '+973 1711 1111']));
    check('saving without changes logs nothing', ($response['json']['changed_count'] ?? -1) === 0 && count_log($database, $active['id'], 'shop_updated') === 1);
    check('a shop that does not exist answers 404', post_api($admin, '/api/admin/update-shop.php', shop_edit_body($active, ['shop_id' => 999999999]))['status'] === 404);
}

function test_suspension(PDO $database, array $admin, array $active, string $password): void
{
    echo "\nSuspend a shop\n";
    $manager = signed_in_as($active['manager_email'], $password);
    $branch = signed_in_as($active['branch_email'], $password);
    check('before: the manager and the branch account are signed in',
        http_request($manager, 'GET', '/api/me.php', null, false)['status'] === 200 && http_request($branch, 'GET', '/api/me.php', null, false)['status'] === 200);
    $counts_before = get_admin_overview_counts();

    $response = post_api($admin, '/api/admin/change-shop-status.php', ['shop_id' => $active['id'], 'action' => 'suspend', 'reason' => '']);
    check('a suspension reason is required', $response['status'] === 422 && ($response['json']['fields']['reason'] ?? '') === 'required');

    $response = post_api($admin, '/api/admin/change-shop-status.php', ['shop_id' => $active['id'], 'action' => 'suspend', 'reason' => 'Unpaid invoice']);
    $row = shop_row($database, $active['id']);
    check('the shop is suspended with its reason', $response['status'] === 200 && $row['status'] === 'suspended' && $row['status_reason'] === 'Unpaid invoice');

    check("the manager's existing session is ended on the next request (API 401)", http_request($manager, 'GET', '/api/me.php', null, false)['status'] === 401);
    check("the branch account's existing session is ended on the next page (redirect to sign-in)",
        http_request($branch, 'GET', '/inventory.php', null, false)['status'] === 302);
    $fresh = new_browser();
    check('the manager cannot sign in while suspended', (log_in($fresh, $active['manager_email'], $password)['json']['error'] ?? '') === 'ACCOUNT_INACTIVE');
    $fresh = new_browser();
    check('the branch account cannot sign in while suspended', (log_in($fresh, $active['branch_email'], $password)['json']['error'] ?? '') === 'ACCOUNT_INACTIVE');

    check('no data is deleted: accounts keep their status, the branch and settings remain',
        account_status($database, $active['manager_id']) === 'active' && account_status($database, $active['branch_account_id']) === 'active'
        && (int) $database->query('SELECT COUNT(*) FROM branches WHERE shop_id = ' . (int) $active['id'])->fetchColumn() === 1
        && (int) $database->query('SELECT COUNT(*) FROM shop_settings WHERE shop_id = ' . (int) $active['id'])->fetchColumn() === 1);
    check('the suspension is in the audit log with its reason', count_log($database, $active['id'], 'shop_suspended') === 1);
    $counts_after = get_admin_overview_counts();
    check('dashboard: one more suspended shop, one fewer active shop', (int) $counts_after['shops_suspended'] === (int) $counts_before['shops_suspended'] + 1
        && (int) $counts_after['shops_active'] === (int) $counts_before['shops_active'] - 1);
    check('the dashboard shows the suspended count (shop status summary, linked to the filtered list)',
        str_contains(http_request($admin, 'GET', '/admin.php', null, false)['body'], 'href="/admin.php?status=suspended#shops"'));

    $response = post_api($admin, '/api/admin/change-shop-status.php', ['shop_id' => $active['id'], 'action' => 'suspend', 'reason' => 'Again']);
    check('suspending twice is refused', $response['status'] === 409 && ($response['json']['error'] ?? '') === 'SHOP_STATUS_CHANGED');
    $page = http_request($admin, 'GET', '/admin-shops.php', null, false)['body'];
    check('the Shops page shows the reason and a Reactivate button', str_contains($page, 'Unpaid invoice') && str_contains($page, 'data-status-action="reactivate"'));
}

function test_reactivation(PDO $database, array $admin, array $active, array $expired, array $suspended_invited, string $password): void
{
    echo "\nReactivate a shop\n";
    $response = post_api($admin, '/api/admin/change-shop-status.php', ['shop_id' => $active['id'], 'action' => 'reactivate']);
    check('a suspended shop with a valid subscription becomes active', $response['status'] === 200 && shop_row($database, $active['id'])['status'] === 'active');
    $fresh = new_browser();
    check('its manager can sign in again', log_in($fresh, $active['manager_email'], $password)['status'] === 200);
    $fresh = new_browser();
    check('its branch account can sign in again', log_in($fresh, $active['branch_email'], $password)['status'] === 200);
    check('the reactivation is in the audit log', count_log($database, $active['id'], 'shop_reactivated') === 1);

    $response = post_api($admin, '/api/admin/change-shop-status.php', ['shop_id' => $expired['id'], 'action' => 'reactivate']);
    check('a shop whose subscription has ended is NOT reactivated', $response['status'] === 409
        && ($response['json']['error'] ?? '') === 'SUBSCRIPTION_EXPIRED' && shop_row($database, $expired['id'])['status'] === 'suspended');
    $fresh = new_browser();
    check('... so its manager still cannot sign in', (log_in($fresh, $expired['manager_email'], $password)['json']['error'] ?? '') === 'ACCOUNT_INACTIVE');

    // A suspended shop whose manager never activated: the activation link must not work while suspended
    $token = create_activation_token($suspended_invited['manager_id']);
    $response = activate_with_link(BASE_URL . '/activate.php?token=' . $token, $password);
    check('an activation link does not work while the shop is suspended', ($response['json']['error'] ?? '') === 'TOKEN_INVALID'
        && account_status($database, $suspended_invited['manager_id']) === 'invited');

    $response = post_api($admin, '/api/admin/change-shop-status.php', ['shop_id' => $suspended_invited['id'], 'action' => 'reactivate']);
    check('reactivating a shop whose manager never activated returns it to "pending activation"',
        ($response['json']['status'] ?? '') === 'pending_activation' && shop_row($database, $suspended_invited['id'])['status'] === 'pending_activation');
    $response = activate_with_link(BASE_URL . '/activate.php?token=' . $token, $password);
    check('after reactivation the manager can activate, which makes the shop active', $response['status'] === 200
        && shop_row($database, $suspended_invited['id'])['status'] === 'active');

    $response = post_api($admin, '/api/admin/change-shop-status.php', ['shop_id' => $active['id'], 'action' => 'reactivate']);
    check('reactivating an active shop is refused', $response['status'] === 409);
}

function test_cancel_registration(PDO $database, array $admin, array $active, array $pending, string $password): void
{
    echo "\nCancel a pending registration\n";
    $token = create_activation_token($pending['manager_id']);
    $counts_before = get_admin_overview_counts();

    $response = post_api($admin, '/api/admin/change-shop-status.php', ['shop_id' => $active['id'], 'action' => 'cancel_registration']);
    check('an active shop cannot be cancelled', $response['status'] === 409 && shop_row($database, $active['id'])['status'] === 'active');

    $response = post_api($admin, '/api/admin/change-shop-status.php', ['shop_id' => $pending['id'], 'action' => 'cancel_registration', 'reason' => 'Duplicate request']);
    $row = shop_row($database, $pending['id']);
    check('the pending registration is cancelled (the row is kept)', $response['status'] === 200 && $row['status'] === 'cancelled' && $row['status_reason'] === 'Duplicate request');
    check('the manager invitation is disabled', account_status($database, $pending['manager_id']) === 'disabled');
    $statement = $database->prepare('SELECT COUNT(*) FROM account_tokens WHERE account_id = :id AND used_at IS NULL AND expires_at > now()');
    $statement->execute(['id' => $pending['manager_id']]);
    check('every activation link is invalidated', (int) $statement->fetchColumn() === 0);
    $response = activate_with_link(BASE_URL . '/activate.php?token=' . $token, $password);
    check('the old activation link cannot activate the account', ($response['json']['error'] ?? '') === 'TOKEN_INVALID'
        && shop_row($database, $pending['id'])['status'] === 'cancelled');
    $response = post_api($admin, '/api/resend-activation.php', ['account_id' => $pending['manager_id']]);
    check('a new activation link cannot be sent', $response['status'] === 409);
    check('the cancellation is in the audit log', count_log($database, $pending['id'], 'shop_registration_cancelled') === 1);

    $counts_after = get_admin_overview_counts();
    check('dashboard: one fewer pending and registered shop, one more cancelled registration',
        (int) $counts_after['shops_pending'] === (int) $counts_before['shops_pending'] - 1
        && (int) $counts_after['shops_total'] === (int) $counts_before['shops_total'] - 1
        && (int) $counts_after['shops_cancelled'] === (int) $counts_before['shops_cancelled'] + 1);

    $response = post_api($admin, '/api/admin/change-shop-status.php', ['shop_id' => $pending['id'], 'action' => 'cancel_registration']);
    check('cancelling twice is refused', $response['status'] === 409);
    check('a cancelled shop cannot be edited', post_api($admin, '/api/admin/update-shop.php', shop_edit_body($pending))['status'] === 409);
    $page = http_request($admin, 'GET', '/admin-shops.php', null, false)['body'];
    $start = strpos($page, $pending['cr']);
    $row_html = substr($page, $start, (int) strpos($page, '</tr>', $start) - $start);
    check('the cancelled shop shows no actions on the Shops page', !str_contains($row_html, 'data-action=') && str_contains($row_html, 'Duplicate request'));
}

/* ---------- Run ---------- */

$database = get_database_connection();
$real_shops = $database->query("SELECT id, status, name_en, cr_number, status_reason FROM shops WHERE cr_number NOT LIKE 'TEST-%' ORDER BY id")->fetchAll();
$real_accounts = $database->query("SELECT id, status FROM accounts WHERE email NOT LIKE '%" . TEST_EMAIL_DOMAIN . "' ORDER BY id")->fetchAll();

try {
    $admin_email = 'admin-' . $suffix . TEST_EMAIL_DOMAIN;
    create_account($database, 'admin', null, null, $admin_email, 'active', $password);
    $admin = signed_in_as($admin_email, $password);

    $future = date('Y-m-d', strtotime('+1 year'));
    $active = create_test_shop($database, 'ACTIVE', $suffix, 'active', 'active', $future, $password);
    $pending = create_test_shop($database, 'PENDING', $suffix, 'pending_activation', 'invited', $future, $password);
    $expired = create_test_shop($database, 'EXPIRED', $suffix, 'suspended', 'active', date('Y-m-d', strtotime('-1 day')), $password);
    $suspended_invited = create_test_shop($database, 'SUSPINV', $suffix, 'suspended', 'invited', $future, $password);

    test_access($admin, $active, $password);
    test_actions_column($admin, $active, $pending);
    test_editing($database, $admin, $active, $pending);
    test_suspension($database, $admin, $active, $password);
    test_reactivation($database, $admin, $active, $expired, $suspended_invited, $password);
    test_cancel_registration($database, $admin, $active, $pending, $password);
} finally {
    delete_test_data($database, $suffix);
}

echo "\nCleanup\n";
check('all test shops and accounts were removed',
    (int) $database->query("SELECT COUNT(*) FROM shops WHERE cr_number LIKE 'TEST-%-{$suffix}'")->fetchColumn() === 0
    && (int) $database->query("SELECT COUNT(*) FROM accounts WHERE email LIKE '%{$suffix}" . TEST_EMAIL_DOMAIN . "'")->fetchColumn() === 0);
check('real shops are untouched (status, name, CR number, reason)',
    $database->query("SELECT id, status, name_en, cr_number, status_reason FROM shops WHERE cr_number NOT LIKE 'TEST-%' ORDER BY id")->fetchAll() === $real_shops);
check('real accounts are untouched',
    $database->query("SELECT id, status FROM accounts WHERE email NOT LIKE '%" . TEST_EMAIL_DOMAIN . "' ORDER BY id")->fetchAll() === $real_accounts);

print_summary_and_exit();
