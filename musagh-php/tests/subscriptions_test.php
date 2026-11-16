<?php
/*
 * Subscriptions & Renewals tests (platform administrator).
 *
 * Part 1 checks the date rules with fixed dates (no database needed).
 * Part 2 uses the running app with isolated test shops (CR numbers TEST-..., emails @musagh-test.invalid),
 * which are all deleted at the end. Real shops and their subscriptions are never changed.
 *
 * 1. Start the app:  musagh-php\scripts\start-app.cmd
 * 2. Run:            C:\xampp\php\php.exe musagh-php/tests/subscriptions_test.php
 */

require_once __DIR__ . '/test_helpers.php';
require_once __DIR__ . '/../src/database.php';
require_once __DIR__ . '/../src/subscriptions.php';

date_default_timezone_set('Asia/Bahrain');   // Same "today" as the app
$suffix = bin2hex(random_bytes(4));
$password = random_password();

/* ---------- Part 1: date rules ---------- */

function period(string $start, string $end, string $plan = 'basic'): array
{
    return ['start_date' => $start, 'end_date' => $end, 'plan' => $plan];
}

function test_date_rules(): void
{
    echo "\nDate rules (fixed dates, no database)\n";
    $today = '2027-06-15';
    check('12 months from 2027-01-15 ends on 2028-01-14', period_end_for_months('2027-01-15', 12) === '2028-01-14');
    check('1 month from 2027-03-01 ends on 2027-03-31', period_end_for_months('2027-03-01', 1) === '2027-03-31');

    $summary = summarise_subscription([period('2027-01-01', '2027-12-31')], $today);
    check('a period covering today with 199 days left is "valid"', $summary['status'] === 'valid' && $summary['remaining_days'] === 199);
    check('... and its renewal starts the day after it ends', $summary['renewal_start'] === '2028-01-01');

    $summary = summarise_subscription([period('2026-07-01', '2027-07-10')], $today);
    check('25 days left is "expiring within 30 days"', $summary['status'] === 'expiring' && $summary['remaining_days'] === 25);
    $summary = summarise_subscription([period('2026-07-01', '2027-07-15')], $today);
    check('exactly 30 days left is still "expiring"', $summary['status'] === 'expiring');
    $summary = summarise_subscription([period('2026-07-01', '2027-06-15')], $today);
    check('ending today is "expiring" with 0 days left', $summary['status'] === 'expiring' && $summary['remaining_days'] === 0);

    $summary = summarise_subscription([period('2026-07-01', '2027-07-10'), period('2027-07-11', '2028-07-10')], $today);
    check('a renewal that continues without a gap is counted: "valid", covered until 2028-07-10',
        $summary['status'] === 'valid' && $summary['covered_until'] === '2028-07-10' && $summary['renewal_start'] === '2028-07-11');
    $summary = summarise_subscription([period('2026-07-01', '2027-07-10'), period('2027-08-01', '2028-07-31')], $today);
    check('a renewal after a gap does not extend the cover (still "expiring")', $summary['status'] === 'expiring' && $summary['covered_until'] === '2027-07-10');

    $summary = summarise_subscription([period('2027-07-01', '2028-06-30')], $today);
    check('a period that starts later is "upcoming" (16 days until it starts)', $summary['status'] === 'upcoming' && $summary['remaining_days'] === 16);
    check('... and its renewal starts after it ends (no overlap)', $summary['renewal_start'] === '2028-07-01');

    $summary = summarise_subscription([period('2026-01-01', '2027-06-10')], $today);
    check('an ended period is "expired" (ended 5 days ago) and the renewal starts today',
        $summary['status'] === 'expired' && $summary['remaining_days'] === -5 && $summary['renewal_start'] === $today);
    check('no subscription at all is "none"', summarise_subscription([], $today)['status'] === 'none');

    $periods = [period('2027-01-01', '2027-12-31')];
    check('a start date in the past is refused', check_renewal_period($periods, '2027-06-14', '2028-06-13', $today) === ['start_date' => 'date_in_past']);
    check('an end date on or before the start is refused', check_renewal_period($periods, '2028-01-01', '2028-01-01', $today) === ['end_date' => 'end_before_start']);
    check('a period longer than 5 years is refused', check_renewal_period($periods, '2028-01-01', '2034-01-01', $today) === ['end_date' => 'period_too_long']);
    check('starting on the last day of the current period overlaps', check_renewal_period($periods, '2027-12-31', '2028-12-30', $today) === ['start_date' => 'overlaps']);
    check('a period around an existing one overlaps', check_renewal_period([period('2027-08-01', '2027-08-31')], '2027-07-01', '2027-09-30', $today) === ['start_date' => 'overlaps']);
    check('starting the day after it ends is accepted', check_renewal_period($periods, '2028-01-01', '2028-12-31', $today) === []);
}

/* ---------- Part 2: test data ---------- */

function insert_id(PDO $database, string $sql, array $params): int
{
    $statement = $database->prepare($sql . ' RETURNING id');
    $statement->execute($params);
    return (int) $statement->fetchColumn();
}

function add_account(PDO $database, string $role, ?int $shop_id, ?int $branch_id, string $email, string $status, string $password): int
{
    return insert_id($database,
        "INSERT INTO accounts (role, shop_id, branch_id, display_name_ar, display_name_en, email, password_hash, status)
         VALUES (:role, :shop, :branch, 'اختبار', 'Test', :email, :hash, :status)",
        ['role' => $role, 'shop' => $shop_id, 'branch' => $branch_id, 'email' => $email, 'status' => $status,
         'hash' => password_hash($password, PASSWORD_DEFAULT)]);
}

/** A test shop with an active manager, a disabled branch account and the given subscription periods ([start, end] day offsets). */
function add_shop(PDO $database, string $label, string $suffix, string $status, array $periods, string $password): array
{
    $today = get_today();
    $shop = ['label' => $label, 'cr' => 'TEST-' . $label . '-' . $suffix];
    $shop['id'] = insert_id($database, "INSERT INTO shops (name_ar, name_en, cr_number, status) VALUES (:ar, :en, :cr, :status)",
        ['ar' => 'محل ' . $label, 'en' => 'Shop ' . $label . ' ' . $suffix, 'cr' => $shop['cr'], 'status' => $status]);
    foreach ($periods as [$start, $end]) {
        $database->prepare("INSERT INTO subscriptions (shop_id, plan, start_date, end_date) VALUES (:id, 'basic', :start, :end)")
            ->execute(['id' => $shop['id'], 'start' => add_days($today, $start), 'end' => add_days($today, $end)]);
    }
    $branch_id = insert_id($database, "INSERT INTO branches (shop_id, name_ar, name_en) VALUES (:id, 'فرع', 'Branch')", ['id' => $shop['id']]);
    $shop['manager_email'] = 'manager-' . $label . '-' . $suffix . TEST_EMAIL_DOMAIN;
    $shop['manager_id'] = add_account($database, 'manager', $shop['id'], null, $shop['manager_email'], $status === 'cancelled' ? 'disabled' : 'active', $password);
    $shop['disabled_branch_id'] = add_account($database, 'branch', $shop['id'], $branch_id, 'branch-' . $label . '-' . $suffix . TEST_EMAIL_DOMAIN, 'disabled', $password);
    return $shop;
}

function delete_test_data(PDO $database, string $suffix): void
{
    $shops = implode(',', array_map('intval', $database->query("SELECT id FROM shops WHERE cr_number LIKE 'TEST-%-{$suffix}'")->fetchAll(PDO::FETCH_COLUMN))) ?: '0';
    $accounts = implode(',', array_map('intval', $database->query("SELECT id FROM accounts WHERE email LIKE '%{$suffix}" . TEST_EMAIL_DOMAIN . "'")->fetchAll(PDO::FETCH_COLUMN))) ?: '0';
    $database->exec("DELETE FROM activity_log WHERE shop_id IN ({$shops}) OR account_id IN ({$accounts})");
    $database->exec("DELETE FROM subscriptions WHERE shop_id IN ({$shops})");
    $database->exec("UPDATE shops SET status_changed_by = NULL WHERE id IN ({$shops})");
    $database->exec("DELETE FROM accounts WHERE id IN ({$accounts})");
    $database->exec("DELETE FROM branches WHERE shop_id IN ({$shops})");
    $database->exec("DELETE FROM shops WHERE id IN ({$shops})");
    $database->prepare('DELETE FROM login_attempts WHERE email LIKE :pattern')->execute(['pattern' => '%' . TEST_EMAIL_DOMAIN]);
}

function periods_of(PDO $database, int $shop_id): array
{
    $statement = $database->prepare('SELECT plan, start_date, end_date, source, created_by FROM subscriptions WHERE shop_id = :id ORDER BY start_date');
    $statement->execute(['id' => $shop_id]);
    return $statement->fetchAll();
}

function shop_status(PDO $database, int $shop_id): string
{
    return (string) $database->query('SELECT status FROM shops WHERE id = ' . $shop_id)->fetchColumn();
}

function account_status_of(PDO $database, int $account_id): string
{
    return (string) $database->query('SELECT status FROM accounts WHERE id = ' . $account_id)->fetchColumn();
}

function summary_of(PDO $database, int $shop_id): array
{
    return summarise_subscription(list_shop_subscriptions($database, $shop_id), get_today());
}

function renew(array &$admin, array $shop, array $values, bool $confirm = true): array
{
    return post_api($admin, '/api/admin/renew-subscription.php', $values + [
        'shop_id' => $shop['id'], 'plan' => 'professional', 'renewal_key' => bin2hex(random_bytes(12)), 'confirm' => $confirm,
    ]);
}

/* ---------- Part 2: tests ---------- */

function test_access(array $admin, array $valid, string $password): void
{
    echo "\nOnly the platform administrator can see and renew subscriptions\n";
    $manager = new_browser();
    log_in($manager, $valid['manager_email'], $password);
    $body = ['shop_id' => $valid['id'], 'plan' => 'basic', 'start_date' => add_days(get_today(), 300), 'end_date' => add_days(get_today(), 600),
             'renewal_key' => bin2hex(random_bytes(12)), 'confirm' => true];
    check('a shop manager cannot open the page (403)', http_request($manager, 'GET', '/admin-renewals.php', null, false)['status'] === 403);
    check('a shop manager cannot renew (403)', post_api($manager, '/api/admin/renew-subscription.php', $body)['status'] === 403);
    $visitor = new_browser();
    check('visitors are refused (401)', post_api($visitor, '/api/admin/renew-subscription.php', $body)['status'] === 401);
    $wrong = $admin;
    $wrong['csrf'] = 'wrong';
    check('a missing / wrong CSRF token is refused (403)', post_api($wrong, '/api/admin/renew-subscription.php', $body)['status'] === 403);
    check('the administrator opens the page', http_request($admin, 'GET', '/admin-renewals.php', null, false)['status'] === 200);
}

function test_page(array $admin, string $suffix, array $shops): void
{
    echo "\nList, search and status filter\n";
    $page = http_request($admin, 'GET', '/admin-renewals.php?q=' . urlencode($suffix), null, false)['body'];
    $row = function (string $html, array $shop): string {
        $start = strpos($html, 'data-shop-row="' . $shop['id'] . '"');
        return $start === false ? '' : substr($html, $start, (int) strpos($html, '</tr>', $start) - $start);
    };
    check('searching by name shows the 7 non-cancelled test shops', substr_count($page, 'data-shop-row=') === 7);
    check('the cancelled registration is not listed', $row($page, $shops['cancelled']) === '');
    check('the valid shop shows the "Valid" status badge',
        str_contains($row($page, $shops['valid']), 'Valid') || str_contains($row($page, $shops['valid']), 'ساري'));
    check('remaining days are shown (e.g. the expiring shop has 10 days)', str_contains($row($page, $shops['expiring']), '10 '));
    check('a renewal that continues without a gap makes the shop "valid", not "expiring"', str_contains($row($page, $shops['chained']), 'data-ar="ساري"'));
    check('the shop status (suspended) is shown next to the name', str_contains($row($page, $shops['suspended']), 'data-ar="موقوف"'));

    $page = http_request($admin, 'GET', '/admin-renewals.php?q=' . urlencode($shops['expired']['cr']), null, false)['body'];
    check('searching by CR number finds that one shop', substr_count($page, 'data-shop-row=') === 1 && $row($page, $shops['expired']) !== '');
    $page = http_request($admin, 'GET', '/admin-renewals.php?status=expired&q=' . urlencode($suffix), null, false)['body'];
    check('the "expired" filter shows only the expired test shop', substr_count($page, 'data-shop-row=') === 1 && $row($page, $shops['expired']) !== '');
    $page = http_request($admin, 'GET', '/admin-renewals.php?status=upcoming&q=' . urlencode($suffix), null, false)['body'];
    check('the "upcoming" filter shows the two upcoming test shops', substr_count($page, 'data-shop-row=') === 2);
}

function test_validation(PDO $database, array $admin, array $valid): void
{
    echo "\nRenewal validation\n";
    $today = get_today();
    $end = summary_of($database, $valid['id'])['latest_end'];
    $response = renew($admin, $valid, ['start_date' => add_days($today, -1), 'end_date' => add_days($today, 300)]);
    check('a start date in the past is refused', $response['status'] === 422 && ($response['json']['fields']['start_date'] ?? '') === 'date_in_past');
    $response = renew($admin, $valid, ['start_date' => add_days($end, 10), 'end_date' => add_days($end, 5)]);
    check('an end date before the start is refused', ($response['json']['fields']['end_date'] ?? '') === 'end_before_start');
    $response = renew($admin, $valid, ['start_date' => '2027-02-30', 'end_date' => '2028-02-28']);
    check('an impossible date is refused', ($response['json']['fields']['start_date'] ?? '') === 'invalid_date');
    $response = renew($admin, $valid, ['start_date' => $end, 'end_date' => add_days($end, 365)]);
    check('a period overlapping the current one is refused', ($response['json']['fields']['start_date'] ?? '') === 'overlaps');
    $response = renew($admin, $valid, ['start_date' => add_days($end, 1), 'end_date' => add_days($end, 365), 'plan' => 'gold']);
    check('an unknown plan is refused', ($response['json']['fields']['plan'] ?? '') === 'invalid_choice');
    $response = renew($admin, $valid, ['start_date' => add_days($end, 1), 'end_date' => add_days($end, 365), 'renewal_key' => '']);
    check('a request without its renewal key is refused', $response['status'] === 422);
    check('nothing was saved by the refused requests', count(periods_of($database, $valid['id'])) === 1);

    $response = renew($admin, $valid, ['start_date' => add_days($end, 1), 'end_date' => add_days($end, 365)], false);
    check('the review step checks the period and returns it, but saves nothing', $response['status'] === 200
        && ($response['json']['saved'] ?? true) === false && ($response['json']['days'] ?? 0) === 365 && count(periods_of($database, $valid['id'])) === 1);

    $statement = $database->prepare("INSERT INTO subscriptions (shop_id, plan, start_date, end_date) VALUES (:id, 'basic', :start, :end)");
    try {
        $statement->execute(['id' => $valid['id'], 'start' => $end, 'end' => add_days($end, 30)]);
        $blocked = false;
    } catch (PDOException $error) {
        $blocked = $error->getCode() === '23P01';
    }
    check('the database itself refuses overlapping periods (safety net)', $blocked);
}

function test_renewals(PDO $database, array $admin, array $shops, string $password): void
{
    echo "\nRenewing valid, expired, upcoming, suspended and cancelled shops\n";
    $today = get_today();
    $counts_before = count_subscription_statuses($today);

    // Valid: starts the day after the current period, history kept, duplicate submissions create one row
    $valid = $shops['valid'];
    $old = periods_of($database, $valid['id'])[0];
    $start = summary_of($database, $valid['id'])['renewal_start'];
    check('the default start for a valid subscription is the day after it ends', $start === add_days($old['end_date'], 1));
    $key = bin2hex(random_bytes(12));
    $values = ['start_date' => $start, 'end_date' => period_end_for_months($start, 12), 'renewal_key' => $key];
    $first = renew($admin, $valid, $values);
    $second = renew($admin, $valid, $values);
    $periods = periods_of($database, $valid['id']);
    check('the renewal is saved as a NEW period (the old one is unchanged)', $first['status'] === 200 && count($periods) === 2
        && $periods[0] == $old && $periods[1]['source'] === 'renewal' && $periods[1]['plan'] === 'professional');
    check('the renewal records which administrator added it', (int) $periods[1]['created_by'] > 0);
    check('the answer has the new "covered until" and the updated table row (no reload needed)',
        ($first['json']['covered_until'] ?? '') === $values['end_date']
        && str_contains($first['json']['row_html'] ?? '', 'data-shop-row="' . $valid['id'] . '"')
        && str_contains($first['json']['row_html'] ?? '', $values['end_date']));
    check('submitting the same renewal twice creates only one period', ($second['json']['duplicate'] ?? false) === true && count($periods) === 2);
    check('the same period with a new key is refused as overlapping', (renew($admin, $valid, ['start_date' => $start, 'end_date' => $values['end_date']])['json']['fields']['start_date'] ?? '') === 'overlaps');

    // Expiring: renewing it ahead makes it "valid" right away
    $expiring = $shops['expiring'];
    $start = summary_of($database, $expiring['id'])['renewal_start'];
    renew($admin, $expiring, ['start_date' => $start, 'end_date' => period_end_for_months($start, 12)]);
    check('renewing an expiring subscription ahead of time makes it "valid"', summary_of($database, $expiring['id'])['status'] === 'valid');

    // Expired: default start is today
    $expired = $shops['expired'];
    check('the default start for an expired subscription is today', summary_of($database, $expired['id'])['renewal_start'] === $today);
    renew($admin, $expired, ['start_date' => $today, 'end_date' => period_end_for_months($today, 1)]);
    check('renewing an expired subscription from today makes it "expiring" (1 month)', summary_of($database, $expired['id'])['status'] === 'expiring');

    // Upcoming (future) subscription: the renewal must start after it, not today
    $upcoming = $shops['upcoming'];
    $response = renew($admin, $upcoming, ['start_date' => $today, 'end_date' => add_days($today, 30)]);
    check('for a future subscription, a renewal from today that overlaps it is refused', ($response['json']['fields']['start_date'] ?? '') === 'overlaps');
    $start = summary_of($database, $upcoming['id'])['renewal_start'];
    $response = renew($admin, $upcoming, ['start_date' => $start, 'end_date' => period_end_for_months($start, 6)]);
    check('a renewal starting the day after the future subscription is saved', $response['status'] === 200 && count(periods_of($database, $upcoming['id'])) === 2);

    // Suspended: renewal adds the period but the suspension and accounts stay as they are
    $suspended = $shops['suspended'];
    $start = summary_of($database, $suspended['id'])['renewal_start'];
    $response = renew($admin, $suspended, ['start_date' => $start, 'end_date' => period_end_for_months($start, 12)]);
    check('a suspended shop can be renewed ...', $response['status'] === 200);
    check('... but stays suspended', shop_status($database, $suspended['id']) === 'suspended');
    $browser = new_browser();
    check('... and its manager still cannot sign in', (log_in($browser, $suspended['manager_email'], $password)['json']['error'] ?? '') === 'ACCOUNT_INACTIVE');
    check('renewing never re-enables a disabled account', account_status_of($database, $suspended['disabled_branch_id']) === 'disabled'
        && account_status_of($database, $valid['disabled_branch_id']) === 'disabled');

    // Cancelled registration: never renewed, never restored
    $cancelled = $shops['cancelled'];
    $response = renew($admin, $cancelled, ['start_date' => $today, 'end_date' => add_days($today, 365)]);
    check('a cancelled registration cannot be renewed', $response['status'] === 409 && count(periods_of($database, $cancelled['id'])) === 1
        && shop_status($database, $cancelled['id']) === 'cancelled');

    // Reactivation needs a subscription that covers TODAY (a future-only one is not enough)
    $future_only = $shops['suspended_future'];
    $response = post_api($admin, '/api/admin/change-shop-status.php', ['shop_id' => $future_only['id'], 'action' => 'reactivate']);
    check('a suspended shop whose only subscription starts later is not reactivated', ($response['json']['error'] ?? '') === 'SUBSCRIPTION_EXPIRED');

    // Audit log and history
    $statement = $database->prepare("SELECT COUNT(*) FROM activity_log WHERE action = 'subscription_renewed' AND shop_id IN (?, ?, ?, ?, ?)");
    $statement->execute([$valid['id'], $expiring['id'], $expired['id'], $upcoming['id'], $suspended['id']]);
    check('each saved renewal is in the audit log once (5 renewals, the duplicate is not logged twice)', (int) $statement->fetchColumn() === 5);
    $page = http_request($admin, 'GET', '/admin-renewals.php?q=' . urlencode($valid['cr']), null, false)['body'];
    check('the History data of the shop lists both periods', substr_count(html_entity_decode($page), '"source":"') === 4);   // Renew + History buttons, 2 periods each

    // Dashboard counts
    $counts_after = count_subscription_statuses($today);
    check('dashboard counts follow the renewals (expiring: the expiring shop is now valid; expired: one fewer)',
        $counts_after['expired'] === $counts_before['expired'] - 1
        && $counts_after['valid'] === $counts_before['valid'] + 1
        && $counts_after['expiring'] === $counts_before['expiring']);   // -1 (expiring shop) +1 (expired shop renewed for 1 month)
    $dashboard = http_request($admin, 'GET', '/admin.php', null, false)['body'];
    check('the dashboard shows the expiring and expired subscription numbers', str_contains($dashboard, 'Subscriptions ending in 30 days') && str_contains($dashboard, 'Expired subscriptions'));
}

/* ---------- Run ---------- */

test_date_rules();

$database = get_database_connection();
$real_subscriptions = $database->query(
    "SELECT sub.* FROM subscriptions sub JOIN shops s ON s.id = sub.shop_id WHERE s.cr_number NOT LIKE 'TEST-%' ORDER BY sub.id")->fetchAll();
$real_shops = $database->query("SELECT id, status FROM shops WHERE cr_number NOT LIKE 'TEST-%' ORDER BY id")->fetchAll();

try {
    $admin_email = 'admin-' . $suffix . TEST_EMAIL_DOMAIN;
    add_account($database, 'admin', null, null, $admin_email, 'active', $password);
    $admin = new_browser();
    log_in($admin, $admin_email, $password);

    $shops = [
        'valid'            => add_shop($database, 'VALID', $suffix, 'active', [[-100, 200]], $password),
        'expiring'         => add_shop($database, 'EXPIRING', $suffix, 'active', [[-300, 10]], $password),
        'chained'          => add_shop($database, 'CHAINED', $suffix, 'active', [[-300, 10], [11, 400]], $password),
        'expired'          => add_shop($database, 'EXPIRED', $suffix, 'active', [[-400, -5]], $password),
        'upcoming'         => add_shop($database, 'UPCOMING', $suffix, 'pending_activation', [[20, 385]], $password),
        'suspended'        => add_shop($database, 'SUSPENDED', $suffix, 'suspended', [[-100, 100]], $password),
        'suspended_future' => add_shop($database, 'SUSPFUT', $suffix, 'suspended', [[5, 300]], $password),
        'cancelled'        => add_shop($database, 'CANCELLED', $suffix, 'cancelled', [[-10, -1]], $password),
    ];

    test_access($admin, $shops['valid'], $password);
    test_page($admin, $suffix, $shops);
    test_validation($database, $admin, $shops['valid']);
    test_renewals($database, $admin, $shops, $password);
} finally {
    delete_test_data($database, $suffix);
}

echo "\nCleanup\n";
check('all test shops and accounts were removed', (int) $database->query("SELECT COUNT(*) FROM shops WHERE cr_number LIKE 'TEST-%-{$suffix}'")->fetchColumn() === 0);
check('real shops and their subscriptions are untouched',
    $database->query("SELECT sub.* FROM subscriptions sub JOIN shops s ON s.id = sub.shop_id WHERE s.cr_number NOT LIKE 'TEST-%' ORDER BY sub.id")->fetchAll() === $real_subscriptions
    && $database->query("SELECT id, status FROM shops WHERE cr_number NOT LIKE 'TEST-%' ORDER BY id")->fetchAll() === $real_shops);

print_summary_and_exit();
