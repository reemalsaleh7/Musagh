<?php
/*
 * Stage 3 tests: role-based interface, shop registration by the platform administrator,
 * manager activation, and branch / shared-account management by the manager.
 *
 * 1. Start the app:  musagh-php\scripts\start-app.cmd
 * 2. Run:            C:\xampp\php\php.exe musagh-php/tests/stage3_test.php
 *
 * Everything the test creates uses emails ending in @musagh-test.invalid and CR numbers
 * starting with TEST-; it is all deleted at the end. Real accounts and shops are not touched.
 */

require_once __DIR__ . '/test_helpers.php';
require_once __DIR__ . '/../src/database.php';
require_once __DIR__ . '/../src/subscription_billing.php';

// After migration 009 the first period goes through the billing service. The test shop gets an explicit FREE period
// (complimentary, with a reason): it needs no price and no billing settings, so nothing real has to be configured.
date_default_timezone_set('Asia/Bahrain');   // Same "today" as the app (Bahrain), also just after midnight
define('BILLING_READY', billing_schema_ready());

$suffix = bin2hex(random_bytes(4));
$created = ['account_ids' => [], 'shop_ids' => []];   // Everything to delete at the end

/* ---------- Test data created directly in the database ---------- */

function create_active_account(PDO $database, string $role, ?int $shop_id, ?int $branch_id, string $email, string $password): int
{
    global $created;
    $statement = $database->prepare(
        "INSERT INTO accounts (role, shop_id, branch_id, display_name_ar, display_name_en, email, password_hash, status, can_sell)
         VALUES (:role, :shop_id, :branch_id, 'اختبار', 'Test', :email, :hash, 'active', TRUE) RETURNING id"
    );
    $statement->execute([
        'role' => $role, 'shop_id' => $shop_id, 'branch_id' => $branch_id,
        'email' => $email, 'hash' => password_hash($password, PASSWORD_DEFAULT),
    ]);
    $id = (int) $statement->fetchColumn();
    $created['account_ids'][] = $id;
    return $id;
}

/** A second, unrelated shop with a manager, a branch and a branch account (for "not yours" tests). */
function create_other_shop(PDO $database, string $suffix): array
{
    global $created;
    $statement = $database->prepare(
        "INSERT INTO shops (name_ar, name_en, cr_number, status) VALUES ('محل آخر', 'Other shop', :cr, 'active') RETURNING id"
    );
    $statement->execute(['cr' => 'TEST-OTHER-' . $suffix]);
    $shop_id = (int) $statement->fetchColumn();
    $created['shop_ids'][] = $shop_id;

    $statement = $database->prepare(
        "INSERT INTO branches (shop_id, name_ar, name_en) VALUES (:shop_id, 'فرع آخر', 'Other branch') RETURNING id"
    );
    $statement->execute(['shop_id' => $shop_id]);
    $branch_id = (int) $statement->fetchColumn();

    $other = ['shop_id' => $shop_id, 'branch_id' => $branch_id, 'password' => random_password()];
    $other['manager_email'] = 'other-manager-' . $suffix . TEST_EMAIL_DOMAIN;
    $other['manager_id'] = create_active_account($database, 'manager', $shop_id, null, $other['manager_email'], $other['password']);

    $statement = $database->prepare(
        "INSERT INTO accounts (role, shop_id, branch_id, display_name_ar, display_name_en, email, status)
         VALUES ('branch', :shop_id, :branch_id, 'حساب', 'Account', :email, 'invited') RETURNING id"
    );
    $statement->execute(['shop_id' => $shop_id, 'branch_id' => $branch_id, 'email' => 'other-branch-' . $suffix . TEST_EMAIL_DOMAIN]);
    $other['branch_account_id'] = (int) $statement->fetchColumn();
    $created['account_ids'][] = $other['branch_account_id'];

    return $other;
}

function delete_test_data(PDO $database, array $created, string $suffix): void
{
    // Also find the shop registered through the API (by its test CR number)
    $statement = $database->prepare("SELECT id FROM shops WHERE cr_number LIKE :pattern");
    $statement->execute(['pattern' => 'TEST-%' . $suffix]);
    $shop_ids = array_unique(array_merge($created['shop_ids'], array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN))));

    $statement = $database->prepare("SELECT id FROM accounts WHERE email LIKE :pattern");
    $statement->execute(['pattern' => '%' . $suffix . TEST_EMAIL_DOMAIN]);
    $account_ids = array_unique(array_merge($created['account_ids'], array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN))));

    $accounts = $account_ids === [] ? '0' : implode(',', $account_ids);
    $shops = $shop_ids === [] ? '0' : implode(',', $shop_ids);

    $database->exec("DELETE FROM activity_log WHERE account_id IN ({$accounts}) OR shop_id IN ({$shops})");
    $database->exec("DELETE FROM account_tokens WHERE account_id IN ({$accounts})");
    if (BILLING_READY) {   // Subscription history and invoices of the test shops (migration 009)
        $database->exec("DELETE FROM subscription_events WHERE shop_id IN ({$shops}) OR actor_id IN ({$accounts})");
        $database->exec("DELETE FROM subscription_payments WHERE shop_id IN ({$shops})");
        $database->exec("DELETE FROM subscription_invoices WHERE shop_id IN ({$shops})");
        $database->exec("DELETE FROM subscription_notices WHERE shop_id IN ({$shops})");
    }
    // Subscriptions first: they record the administrator who created them (created_by -> accounts)
    $database->exec("DELETE FROM subscriptions WHERE shop_id IN ({$shops})");
    $database->exec("DELETE FROM accounts WHERE id IN ({$accounts})");
    $database->exec("DELETE FROM branches WHERE shop_id IN ({$shops})");
    $database->exec("DELETE FROM shop_settings WHERE shop_id IN ({$shops})");
    $database->exec("DELETE FROM invoice_counters WHERE shop_id IN ({$shops})");
    $database->exec("DELETE FROM shops WHERE id IN ({$shops})");
    $database->prepare("DELETE FROM login_attempts WHERE email LIKE :pattern")->execute(['pattern' => '%' . TEST_EMAIL_DOMAIN]);

    // Emails written to the local outbox by this test
    foreach (glob(__DIR__ . '/../storage/outbox/*.txt') ?: [] as $file) {
        if (str_contains((string) file_get_contents($file), $suffix . TEST_EMAIL_DOMAIN)) {
            unlink($file);
        }
    }
}

function count_rows(PDO $database, string $sql, array $params = []): int
{
    $statement = $database->prepare($sql);
    $statement->execute($params);
    return (int) $statement->fetchColumn();
}

function valid_shop_form(string $suffix): array
{
    $subscription = BILLING_READY
        ? ['plan_version_id' => newest_plan_version_id(get_database_connection(), 'professional'), 'billing_cycle' => 'annual', 'cycles' => '1',
           'start_date' => '', 'complimentary' => true, 'complimentary_reason' => 'Automated test shop', 'complimentary_confirm' => true]
        : ['plan' => 'professional', 'start_date' => '2026-11-01', 'end_date' => '2027-10-31'];
    return [
        'name_ar' => 'مجوهرات الاختبار', 'name_en' => 'Test Jewellers',
        'cr_number' => 'TEST-' . $suffix, 'phone' => '+973 1700 0000',
        'address_ar' => 'المنامة', 'address_en' => 'Manama', 'shop_email' => '',
        'manager_name_ar' => 'مدير الاختبار', 'manager_name_en' => 'Test Manager',
        'manager_email' => 'manager-' . $suffix . TEST_EMAIL_DOMAIN, 'manager_phone' => '',
    ] + $subscription;
}

/* ---------- Tests ---------- */

function test_shop_registration(PDO $database, array &$state, string $suffix): void
{
    echo "\nShop registration by the platform administrator (FR02, FR03)\n";
    $admin = new_browser();
    log_in($admin, $state['admin_email'], $state['admin_password']);

    $page = http_request($admin, 'GET', '/admin-shops.php', null, false);
    check('admin opens the Shops page', $page['status'] === 200);
    check('admin sidebar shows the administrator menu', str_contains($page['body'], 'href="/admin-shops.php"')
        && str_contains($page['body'], 'href="/admin-renewals.php"') && !str_contains($page['body'], 'href="/branches.php"'));

    $response = post_api($admin, '/api/admin/register-shop.php', []);
    $fields = $response['json']['fields'] ?? [];
    check('empty form is rejected with an error per required field', $response['status'] === 422
        && isset($fields['name_ar'], $fields['cr_number'], $fields['phone'], $fields['manager_email'], $fields[BILLING_READY ? 'billing_cycle' : 'start_date']));

    $form = valid_shop_form($suffix);
    if (BILLING_READY) {
        $response = post_api($admin, '/api/admin/register-shop.php', ['complimentary_reason' => ''] + $form);
        check('a free first period without a reason is refused', ($response['json']['fields']['complimentary_reason'] ?? '') === 'required');
        $response = post_api($admin, '/api/admin/register-shop.php', ['complimentary_confirm' => false] + $form);
        check('a free first period without the explicit confirmation is refused', ($response['json']['fields']['complimentary_confirm'] ?? '') === 'required');
        $response = post_api($admin, '/api/admin/register-shop.php', ['start_date' => '2026-01-01'] + $form);
        check('a first period starting in the past is refused', ($response['json']['fields']['start_date'] ?? '') === 'date_in_past');
        check('refused registrations leave no shop behind', count_rows($database, 'SELECT COUNT(*) FROM shops WHERE cr_number = :cr', ['cr' => $form['cr_number']]) === 0);
    } else {
        $response = post_api($admin, '/api/admin/register-shop.php', ['end_date' => '2026-10-01'] + $form);
        check('end date before start date is rejected', ($response['json']['fields']['end_date'] ?? '') === 'end_before_start');
    }

    $response = post_api($admin, '/api/admin/register-shop.php', ['manager_email' => 'not-an-email'] + $form);
    check('invalid manager email is rejected', ($response['json']['fields']['manager_email'] ?? '') === 'invalid_email');

    $browser_without_token = $admin;
    $browser_without_token['csrf'] = 'wrong';
    $response = post_api($browser_without_token, '/api/admin/register-shop.php', $form);
    check('request without a valid CSRF token is rejected (403)', $response['status'] === 403);

    $response = post_api($admin, '/api/admin/register-shop.php', $form);
    check('valid shop is registered', $response['status'] === 200);
    $state['manager_link'] = $response['json']['development_activation_link'] ?? '';
    check('development activation link is returned (outbox mode)', str_contains($state['manager_link'], '/activate.php?token='));

    $statement = $database->prepare('SELECT * FROM shops WHERE cr_number = :cr');
    $statement->execute(['cr' => $form['cr_number']]);
    $shop = $statement->fetch();
    $state['shop_id'] = (int) $shop['id'];
    check('shop is saved as "pending activation"', $shop['status'] === 'pending_activation');
    if (BILLING_READY) {
        $today = get_today();
        check('subscription is saved with the chosen plan and dates, as an explicit free period with its reason', count_rows($database,
            "SELECT COUNT(*) FROM subscriptions WHERE shop_id = :id AND plan = 'professional' AND start_date = :start AND end_date = :end
                AND is_complimentary AND complimentary_reason = 'Automated test shop' AND agreed_price_fils = 0 AND plan_version_id IS NOT NULL",
            ['id' => $shop['id'], 'start' => $today, 'end' => period_end_for_months($today, 12)]) === 1);
        check('... with no invoice, and written to the subscription history and the activity log', count_rows($database,
            "SELECT (SELECT COUNT(*) FROM subscription_invoices WHERE shop_id = :id)
                  + 10 * (SELECT COUNT(*) FROM subscription_events WHERE shop_id = :id AND event_type = 'complimentary_period_granted' AND reason = 'Automated test shop')
                  + 100 * (SELECT COUNT(*) FROM activity_log WHERE shop_id = :id AND action = 'complimentary_period_granted')",
            ['id' => $shop['id']]) === 110);
    } else {
        check('subscription is saved with the chosen plan and dates', count_rows($database,
            "SELECT COUNT(*) FROM subscriptions WHERE shop_id = :id AND plan = 'professional' AND start_date = '2026-11-01' AND end_date = '2027-10-31'",
            ['id' => $shop['id']]) === 1);
    }
    check('default pricing settings and invoice counter are created', count_rows($database,
        'SELECT (SELECT COUNT(*) FROM shop_settings WHERE shop_id = :id) + (SELECT COUNT(*) FROM invoice_counters WHERE shop_id = :id)',
        ['id' => $shop['id']]) === 2);
    check('manager account is created as "invited" with no password', count_rows($database,
        "SELECT COUNT(*) FROM accounts WHERE shop_id = :id AND role = 'manager' AND status = 'invited' AND password_hash IS NULL",
        ['id' => $shop['id']]) === 1);

    $outbox_has_email = false;
    foreach (glob(__DIR__ . '/../storage/outbox/*.txt') ?: [] as $file) {
        $text = (string) file_get_contents($file);
        if (str_contains($text, $form['manager_email']) && str_contains($text, $state['manager_link'])) {
            $outbox_has_email = true;
        }
    }
    check('activation email with the link is written to the outbox', $outbox_has_email);

    $response = post_api($admin, '/api/admin/register-shop.php', ['manager_email' => 'x-' . $suffix . TEST_EMAIL_DOMAIN] + $form);
    check('same CR number twice is refused (409 CR_TAKEN)', $response['status'] === 409 && $response['json']['error'] === 'CR_TAKEN');

    $response = post_api($admin, '/api/admin/register-shop.php', ['cr_number' => 'TEST-B-' . $suffix] + $form);
    check('same manager email twice is refused (409 EMAIL_TAKEN)', $response['status'] === 409 && $response['json']['error'] === 'EMAIL_TAKEN');
    check('a refused registration leaves no partial shop behind',
        count_rows($database, 'SELECT COUNT(*) FROM shops WHERE cr_number = :cr', ['cr' => 'TEST-B-' . $suffix]) === 0);

    $page = http_request($admin, 'GET', '/admin-shops.php', null, false);
    check('the new shop appears in the list with a "Resend activation" button',
        str_contains($page['body'], 'TEST-' . $suffix) && str_contains($page['body'], 'data-action="resend-shop-activation"'));

    $overview = http_request($admin, 'GET', '/admin.php', null, false);
    check('admin overview page loads with real counts', $overview['status'] === 200 && str_contains($overview['body'], 'kpi-value'));

    $other_manager = new_browser();
    log_in($other_manager, $state['other']['manager_email'], $state['other']['password']);
    $response = post_api($other_manager, '/api/admin/register-shop.php', valid_shop_form('C' . $suffix));
    check('a shop manager cannot register shops (403)', $response['status'] === 403);
    $page = http_request($other_manager, 'GET', '/admin-shops.php', null, false);
    check('a shop manager cannot open the Shops page (403)', $page['status'] === 403);
}

function test_manager_activation(PDO $database, array &$state, string $suffix): void
{
    echo "\nManager activation (FR04)\n";
    $manager_email = 'manager-' . $suffix . TEST_EMAIL_DOMAIN;
    $state['manager_password'] = random_password();

    $browser = new_browser();
    $response = log_in($browser, $manager_email, $state['manager_password']);
    check('invited manager cannot sign in yet', $response['status'] === 401);

    $admin = new_browser();
    log_in($admin, $state['admin_email'], $state['admin_password']);
    $manager_id = count_rows($database, 'SELECT id FROM accounts WHERE email = :email', ['email' => $manager_email]);
    $response = post_api($admin, '/api/resend-activation.php', ['account_id' => $manager_id]);
    $new_link = $response['json']['development_activation_link'] ?? '';
    check('admin can resend the manager activation link', $response['status'] === 200 && $new_link !== $state['manager_link']);

    $response = activate_with_link($state['manager_link'], random_password());
    check('the old link stops working after a resend', ($response['json']['error'] ?? '') === 'TOKEN_INVALID');

    $response = activate_with_link($new_link, $state['manager_password']);
    check('manager activates the account with the new link', $response['status'] === 200);
    check('the shop becomes active', count_rows($database, "SELECT COUNT(*) FROM shops WHERE id = :id AND status = 'active'", ['id' => $state['shop_id']]) === 1);

    $response = post_api($admin, '/api/resend-activation.php', ['account_id' => $manager_id]);
    check('no new link for an account that is already active (409)', $response['status'] === 409);

    $response = post_api($admin, '/api/resend-activation.php', ['account_id' => $state['other']['branch_account_id']]);
    check('admin cannot resend links for branch accounts (404)', $response['status'] === 404);

    $state['manager'] = new_browser();
    $response = log_in($state['manager'], $manager_email, $state['manager_password']);
    check('manager signs in and is sent to /overview.php', ($response['json']['account']['home_path'] ?? '') === '/overview.php');

    $page = http_request($state['manager'], 'GET', '/overview.php', null, false);
    check('manager sidebar has the full manager menu', str_contains($page['body'], 'href="/branches.php"')
        && str_contains($page['body'], 'href="/settings.php"') && !str_contains($page['body'], 'href="/admin-shops.php"'));
    check('top bar shows the shop name', str_contains($page['body'], 'مجوهرات الاختبار'));
}

function test_branch_management(PDO $database, array &$state, string $suffix): void
{
    echo "\nBranch management by the manager (FR05, FR08)\n";
    $manager = &$state['manager'];

    $page = http_request($manager, 'GET', '/branches.php', null, false);
    check('manager opens Branches & Access', $page['status'] === 200);

    $response = post_api($manager, '/api/branches/save-branch.php', ['discount_limit_percent' => '5', 'is_active' => true]);
    check('branch without a name is rejected', ($response['json']['fields']['name_ar'] ?? '') === 'required');

    $response = post_api($manager, '/api/branches/save-branch.php', ['name_en' => 'Manama', 'discount_limit_percent' => '150', 'is_active' => true]);
    check('discount limit above 100% is rejected', ($response['json']['fields']['discount_limit_percent'] ?? '') === 'invalid_percent');

    $response = post_api($manager, '/api/branches/save-branch.php', [
        'name_ar' => 'فرع المنامة', 'name_en' => 'Manama', 'address_ar' => 'باب البحرين', 'address_en' => 'Bab Al Bahrain',
        'phone' => '17000001', 'discount_limit_percent' => '7.5', 'is_active' => true,
    ]);
    $state['branch_id'] = (int) ($response['json']['branch_id'] ?? 0);
    check('manager creates a branch', $response['status'] === 200 && $state['branch_id'] > 0);
    check('7.5% is stored exactly as 750 basis points', count_rows($database,
        'SELECT discount_limit_bp FROM branches WHERE id = :id', ['id' => $state['branch_id']]) === 750);

    $response = post_api($manager, '/api/branches/save-branch.php', [
        'branch_id' => $state['branch_id'], 'name_ar' => 'فرع المنامة', 'name_en' => 'Manama Souq',
        'discount_limit_percent' => '10', 'is_active' => true,
    ]);
    check('manager edits the branch', $response['status'] === 200 && count_rows($database,
        "SELECT COUNT(*) FROM branches WHERE id = :id AND name_en = 'Manama Souq' AND discount_limit_bp = 1000", ['id' => $state['branch_id']]) === 1);

    $response = post_api($manager, '/api/branches/save-branch.php', [
        'name_ar' => '<script>alert(1)</script>', 'name_en' => 'Riffa', 'discount_limit_percent' => '5', 'is_active' => true,
    ]);
    $state['second_branch_id'] = (int) ($response['json']['branch_id'] ?? 0);
    $page = http_request($manager, 'GET', '/branches.php', null, false);
    check('names are shown as text, never run as HTML (XSS)', !str_contains($page['body'], '<script>alert(1)</script>')
        && str_contains($page['body'], '&lt;script&gt;alert(1)&lt;/script&gt;'));

    $response = post_api($manager, '/api/branches/save-branch.php', [
        'branch_id' => $state['other']['branch_id'], 'name_en' => 'Hacked', 'discount_limit_percent' => '100', 'is_active' => true,
    ]);
    check("manager cannot edit another shop's branch (404)", $response['status'] === 404);
    check("the other shop's branch is unchanged", count_rows($database,
        "SELECT COUNT(*) FROM branches WHERE id = :id AND name_en = 'Other branch'", ['id' => $state['other']['branch_id']]) === 1);

    $response = post_api($manager, '/api/set-active-branch.php', ['branch_id' => $state['second_branch_id']]);
    check('manager switches the active branch in the top bar', $response['status'] === 200);
    $response = post_api($manager, '/api/set-active-branch.php', ['branch_id' => $state['other']['branch_id']]);
    check("manager cannot select another shop's branch (404)", $response['status'] === 404);

    $page = http_request($manager, 'GET', '/branches.php', null, false);
    // The top-bar branch scope: "All branches" plus both branches of this shop (no other shop's branch)
    preg_match('/<select data-action="choose-branch"[^>]*>(.*?)<\/select>/s', $page['body'], $select);
    preg_match_all('/<option value="([^"]+)"/', $select[1] ?? '', $values);
    check('the branch selector shows "All branches" and both branches', $values[1] === ['all', (string) $state['branch_id'], (string) $state['second_branch_id']]);
    check('the chosen branch is saved: the selector keeps the second branch selected on the next page',
        preg_match('/<option value="' . $state['second_branch_id'] . '"\s+selected/', $select[1] ?? '') === 1);
}

function test_branch_accounts(PDO $database, array &$state, string $suffix): void
{
    echo "\nShared branch accounts and permissions (FR06)\n";
    $manager = &$state['manager'];
    $branch_email = 'branch-' . $suffix . TEST_EMAIL_DOMAIN;
    $permissions = ['inventory' => true, 'transfers' => false, 'sales' => true, 'invoice_print' => true, 'support' => false];

    $response = post_api($manager, '/api/branches/save-branch-account.php', [
        'branch_id' => $state['branch_id'], 'email' => $state['other']['manager_email'], 'permissions' => $permissions,
    ]);
    check('an email used by another account is refused (409 EMAIL_TAKEN)', ($response['json']['error'] ?? '') === 'EMAIL_TAKEN');

    $response = post_api($manager, '/api/branches/save-branch-account.php', [
        'branch_id' => $state['branch_id'], 'email' => $branch_email, 'permissions' => $permissions,
    ]);
    $first_link = $response['json']['development_activation_link'] ?? '';
    check('manager creates the shared branch account and an invitation is sent',
        $response['status'] === 200 && $response['json']['invitation_sent'] === true && $first_link !== '');

    $response = post_api($manager, '/api/branches/save-branch-account.php', [
        'branch_id' => $state['branch_id'], 'email' => $branch_email, 'permissions' => $permissions + ['admin' => true],
    ]);
    check('saving again updates the same account (one account per branch)', count_rows($database,
        "SELECT COUNT(*) FROM accounts WHERE branch_id = :id AND role = 'branch'", ['id' => $state['branch_id']]) === 1);

    $response = post_api($manager, '/api/branches/save-branch-account.php', [
        'branch_id' => $state['other']['branch_id'], 'email' => 'x-' . $suffix . TEST_EMAIL_DOMAIN, 'permissions' => $permissions,
    ]);
    check("manager cannot create or change accounts of another shop's branch (404)", $response['status'] === 404);

    $response = post_api($manager, '/api/resend-activation.php', ['account_id' => $state['other']['branch_account_id']]);
    check("manager cannot resend links for another shop's accounts (404)", $response['status'] === 404);

    $branch_account_id = count_rows($database, 'SELECT id FROM accounts WHERE email = :email', ['email' => $branch_email]);
    $response = post_api($manager, '/api/resend-activation.php', ['account_id' => $branch_account_id]);
    $second_link = $response['json']['development_activation_link'] ?? '';
    check('manager resends the branch activation link', $response['status'] === 200 && $second_link !== $first_link);

    $state['branch_password'] = random_password();
    check('the first branch link no longer works', (activate_with_link($first_link, random_password())['json']['error'] ?? '') === 'TOKEN_INVALID');
    check('branch account activates with the latest link', activate_with_link($second_link, $state['branch_password'])['status'] === 200);

    $branch = new_browser();
    $response = log_in($branch, $branch_email, $state['branch_password']);
    check('branch account signs in and is sent to /sales.php', ($response['json']['account']['home_path'] ?? '') === '/sales.php');

    $page = http_request($branch, 'GET', '/sales.php', null, false);
    check('branch menu follows its permissions (sales, returns; no transfers, no branches)',
        str_contains($page['body'], 'href="/sales.php"') && str_contains($page['body'], 'href="/returns.php"')
        && !str_contains($page['body'], 'href="/transfers.php"') && !str_contains($page['body'], 'href="/branches.php"'));
    check('top bar shows the branch name', str_contains($page['body'], 'branch-chip'));

    check('branch cannot open Branches & Access (403)', http_request($branch, 'GET', '/branches.php', null, false)['status'] === 403);
    check('branch without the transfer permission cannot open Transfers (403)', http_request($branch, 'GET', '/transfers.php', null, false)['status'] === 403);
    $response = post_api($branch, '/api/branches/save-branch.php', ['name_en' => 'X', 'discount_limit_percent' => '100', 'is_active' => true]);
    check('branch cannot call the manager branch API (403)', $response['status'] === 403);
    check('the extra "admin" permission sent earlier was ignored', !str_contains(json_encode(
        http_request($branch, 'GET', '/api/me.php', null, false)['json']['account']['capabilities'] ?? []), 'admin'));

    $response = post_api($manager, '/api/branches/save-branch-account.php', [
        'branch_id' => $state['branch_id'], 'email' => $branch_email, 'permissions' => ['transfers' => true] + $permissions,
    ]);
    check('manager gives the transfer permission', $response['status'] === 200);
    check('branch can open Transfers straight away', http_request($branch, 'GET', '/transfers.php', null, false)['status'] === 200);

    $response = post_api($manager, '/api/branches/save-branch-account.php', [
        'branch_id' => $state['branch_id'], 'email' => 'changed-' . $suffix . TEST_EMAIL_DOMAIN, 'permissions' => $permissions,
    ]);
    check('email of an activated account cannot be changed (409 EMAIL_LOCKED)', ($response['json']['error'] ?? '') === 'EMAIL_LOCKED');

    $response = post_api($manager, '/api/branches/save-branch-account.php', [
        'branch_id' => $state['branch_id'], 'email' => $branch_email, 'permissions' => $permissions, 'status' => 'disabled',
    ]);
    check('manager disables the branch account', $response['status'] === 200);
    check('the open branch session ends at once', http_request($branch, 'GET', '/api/me.php', null, false)['status'] === 401);
    check('disabled branch account cannot sign in', (log_in($branch, $branch_email, $state['branch_password'])['json']['error'] ?? '') === 'ACCOUNT_INACTIVE');

    post_api($manager, '/api/branches/save-branch-account.php', [
        'branch_id' => $state['branch_id'], 'email' => $branch_email, 'permissions' => $permissions, 'status' => 'enabled',
    ]);
    check('after enabling it again the branch can sign in', log_in($branch, $branch_email, $state['branch_password'])['status'] === 200);

    $response = post_api($branch, '/api/set-active-branch.php', ['branch_id' => $state['branch_id']]);
    check('a branch account cannot switch branches (403)', $response['status'] === 403);

    check('activity log records the manager\'s changes', count_rows($database,
        "SELECT COUNT(DISTINCT action) FROM activity_log WHERE shop_id = :id AND action IN ('branch_created', 'branch_updated', 'branch_account_created', 'branch_account_updated', 'activation_resent')",
        ['id' => $state['shop_id']]) === 5);
}

function test_language_and_placeholders(array &$state): void
{
    echo "\nLanguage and upcoming pages\n";
    $english = new_browser('musagh_lang=en');
    log_in($english, 'manager-' . $state['suffix'] . TEST_EMAIL_DOMAIN, $state['manager_password']);
    $page = http_request($english, 'GET', '/branches.php', null, false);
    check('with English chosen, the server renders lang="en" dir="ltr"', str_contains($page['body'], '<html lang="en" dir="ltr">'));
    check('English text is rendered by the server', str_contains($page['body'], '>Branches &amp; Access</h1>'));

    $page = http_request($state['manager'], 'GET', '/branches.php', null, false);
    check('Arabic is the default (lang="ar" dir="rtl")', str_contains($page['body'], '<html lang="ar" dir="rtl">'));

    foreach (['/overview.php', '/inventory.php', '/sales-reports.php', '/settings.php', '/account.php'] as $path) {
        $response = http_request($state['manager'], 'GET', $path, null, false);
        check("manager opens {$path} (inside the app layout)",
            $response['status'] === 200 && str_contains($response['body'], 'class="sidebar'));
    }
    // The manager's Sales & invoices is the sales report: /invoices.php (the branch list) sends the manager there
    $response = http_request($state['manager'], 'GET', '/invoices.php', null, false);
    check('manager /invoices.php goes to the sales and invoice report', $response['status'] === 302 && str_contains((string) ($response['location'] ?? ''), '/sales-reports.php'));
    // Selling is done from a branch account: the manager account has no sales page, menu entry or scanner
    $response = http_request($state['manager'], 'GET', '/sales.php', null, false);
    check('manager cannot open /sales.php (403): sales belong to branch accounts', $response['status'] === 403);
    $overview = http_request($state['manager'], 'GET', '/overview.php', null, false)['body'];
    check('manager menu has no "Sales & Pricing" entry and no scanner', !str_contains($overview, 'href="/sales.php"') && !str_contains($overview, 'MusaghScanner'));
}

/* ---------- Run ---------- */

$database = get_database_connection();
$state = [
    'suffix'         => $suffix,
    'admin_email'    => 'admin-' . $suffix . TEST_EMAIL_DOMAIN,
    'admin_password' => random_password(),
];

$real_admin_count = count_rows($database, "SELECT COUNT(*) FROM accounts WHERE role = 'admin' AND email NOT LIKE :pattern", ['pattern' => '%' . TEST_EMAIL_DOMAIN]);

try {
    create_active_account($database, 'admin', null, null, $state['admin_email'], $state['admin_password']);
    $state['other'] = create_other_shop($database, $suffix);

    test_shop_registration($database, $state, $suffix);
    test_manager_activation($database, $state, $suffix);
    test_branch_management($database, $state, $suffix);
    test_branch_accounts($database, $state, $suffix);
    test_language_and_placeholders($state);
} finally {
    delete_test_data($database, $created, $suffix);
}

echo "\nCleanup\n";
check('all test data was removed', count_rows($database, 'SELECT COUNT(*) FROM accounts WHERE email LIKE :pattern', ['pattern' => '%' . TEST_EMAIL_DOMAIN]) === 0
    && count_rows($database, "SELECT COUNT(*) FROM shops WHERE cr_number LIKE 'TEST-%'") === 0);
check('real administrator accounts are untouched', count_rows($database,
    "SELECT COUNT(*) FROM accounts WHERE role = 'admin' AND email NOT LIKE :pattern", ['pattern' => '%' . TEST_EMAIL_DOMAIN]) === $real_admin_count);

print_summary_and_exit();
