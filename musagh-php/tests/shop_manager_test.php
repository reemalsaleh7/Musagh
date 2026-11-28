<?php
/*
 * Shop manager module, phase 1: the dashboard (overview.php) and the activity log (activity.php).
 *
 * 1. Start the app:  musagh-php\scripts\start-app.cmd
 * 2. Run:            C:\xampp\php\php.exe musagh-php/tests/shop_manager_test.php
 *
 * Checks permissions, shop-level data isolation, every dashboard number, the branch filter,
 * empty states, Arabic / English, and the activity log's search, filters and pages.
 *
 * Test data only: shops with CR numbers TEST-..., emails @musagh-test.invalid, invoice numbers
 * TEST-INV-.... Everything is deleted at the end (also when a check fails), and the test checks
 * that real shops, accounts and gold rates were not touched. No gold rate is ever created.
 */

require_once __DIR__ . '/test_helpers.php';
require_once __DIR__ . '/../src/database.php';
require_once __DIR__ . '/../src/gold_rates.php';
require_once __DIR__ . '/../src/activity_log.php';
require_once __DIR__ . '/../src/dashboard.php';
require_once __DIR__ . '/../src/sales_reports.php';
require_once __DIR__ . '/../src/permissions.php';

date_default_timezone_set('Asia/Bahrain');
$suffix = bin2hex(random_bytes(4));

/* ---------- Test data ---------- */

function insert_row(PDO $database, string $sql, array $params): int
{
    $statement = $database->prepare($sql . ' RETURNING id');
    $statement->execute($params);
    return (int) $statement->fetchColumn();
}

function add_account(PDO $database, array &$shop, string $key, string $role, ?int $branch_id, string $status = 'active'): void
{
    $email = $key . '-' . $shop['label'] . '-' . $shop['suffix'] . TEST_EMAIL_DOMAIN;
    $shop['emails'][$key] = $email;
    $shop['accounts'][$key] = insert_row($database,
        "INSERT INTO accounts (role, shop_id, branch_id, display_name_ar, display_name_en, email, password_hash, status, can_sell, can_register_inventory)
         VALUES (:role, :shop, :branch, :name_ar, :name_en, :email, :hash, :status, 't', 't')",
        ['role' => $role, 'shop' => $shop['id'], 'branch' => $branch_id, 'name_ar' => 'مستخدم ' . $key, 'name_en' => 'User ' . $key,
         'email' => $email, 'hash' => $status === 'invited' ? null : $shop['hash'], 'status' => $status]);
}

function create_shop(PDO $database, string $label, string $suffix, array $branch_names): array
{
    $shop = ['label' => $label, 'suffix' => $suffix, 'password' => random_password(), 'emails' => [], 'accounts' => [], 'branches' => []];
    $shop['hash'] = password_hash($shop['password'], PASSWORD_DEFAULT);
    $shop['id'] = insert_row($database, "INSERT INTO shops (name_ar, name_en, cr_number, status) VALUES (:name, :name, :cr, 'active')",
        ['name' => 'Shop ' . $label . ' ' . $suffix, 'cr' => 'TEST-' . $label . '-' . $suffix]);
    $database->prepare('INSERT INTO shop_settings (shop_id) VALUES (:id)')->execute(['id' => $shop['id']]);
    foreach ($branch_names as $key => [$name, $active]) {
        $shop['branches'][$key] = insert_row($database,
            'INSERT INTO branches (shop_id, name_ar, name_en, is_active) VALUES (:shop, :name_ar, :name_en, :active)',
            ['shop' => $shop['id'], 'name_ar' => 'فرع ' . $name . ' ' . $suffix, 'name_en' => 'Branch ' . $name . ' ' . $suffix, 'active' => $active ? 't' : 'f']);
    }
    add_account($database, $shop, 'manager', 'manager', null);
    return $shop;
}

function add_item(PDO $database, array $shop, string $branch, int $karat, int $weight_mg, int $cost_fils, string $status = 'available'): int
{
    static $number = 0;
    $number++;
    return insert_row($database,
        "INSERT INTO items (code, shop_id, branch_id, item_type, karat, weight_mg, cost_fils, making_basis, making_value, status, created_by)
         VALUES (:code, :shop, :branch, 'ring', :karat, :weight, :cost, 'per_gram', 2000, :status, :by)",
        ['code' => 'TST-' . $shop['suffix'] . '-' . $number, 'shop' => $shop['id'], 'branch' => $shop['branches'][$branch], 'karat' => $karat,
         'weight' => $weight_mg, 'cost' => $cost_fils, 'status' => $status, 'by' => $shop['accounts']['manager']]);
}

function add_sale(PDO $database, array $shop, string $branch, string $invoice_no, int $total_fils, int $vat_fils, string $created_at): int
{
    return insert_row($database,
        "INSERT INTO sales (invoice_no, shop_id, branch_id, account_id, payment_method, idempotency_key,
                            gold_fils, making_fils, fees_fils, subtotal_fils, discount_fils, vat_fils, total_fils,
                            tax_enabled, tax_rate_bp, tax_base, shop_name_ar, shop_name_en, shop_cr_number, shop_address_ar, shop_address_en,
                            shop_phone, shop_email, branch_name_ar, branch_name_en, branch_address_ar, branch_address_en, branch_phone,
                            seller_name_ar, seller_name_en, created_at)
         VALUES (:invoice, :shop, :branch, :account, 'cash', :key, :gold, 0, 0, :subtotal, 0, :vat, :total,
                 't', 1000, 'value_add', 'محل', 'Shop', 'TEST', '', '', '', '', :branch_ar, :branch_en, '', '', '', 'بائع', 'Seller', :created_at)",
        ['invoice' => $invoice_no, 'shop' => $shop['id'], 'branch' => $shop['branches'][$branch], 'account' => $shop['accounts']['manager'],
         'key' => 'test-' . $invoice_no, 'gold' => $total_fils - $vat_fils, 'subtotal' => $total_fils - $vat_fils, 'vat' => $vat_fils,
         'total' => $total_fils, 'branch_ar' => 'فرع ' . $branch, 'branch_en' => 'Branch ' . $branch, 'created_at' => $created_at]);
}

function add_sale_line(PDO $database, int $sale_id, int $item_id, int $weight_mg, int $gold_rate_id): int
{
    return insert_row($database,
        "INSERT INTO sale_lines (sale_id, item_id, item_code, item_type, description_ar, description_en, karat, weight_mg, gold_rate_id,
                                 rate_source, rate_fetched_at, karat_rate_fils, rate_derived, making_basis, making_value, gold_fils,
                                 making_fils, fees_fils, subtotal_fils, discount_fils, taxable_fils, vat_fils, total_fils, cost_fils)
         VALUES (:sale, :item, 'TST', 'ring', '', '', 22, :weight, :rate, 'test', now(), 40000, 't', 'per_gram', 0, 1, 0, 0, 1, 0, 0, 0, 1, 1)",
        ['sale' => $sale_id, 'item' => $item_id, 'weight' => $weight_mg, 'rate' => $gold_rate_id]);
}

function add_activity(PDO $database, array $shop, ?string $who, ?string $branch, string $action, string $details, ?string $created_at = null): void
{
    insert_row($database,
        'INSERT INTO activity_log (shop_id, branch_id, account_id, action, record_type, record_id, details, created_at)
         VALUES (:shop, :branch, :account, :action, :type, :record, :details, COALESCE(CAST(:created_at AS timestamptz), now()))',
        ['shop' => $shop['id'], 'branch' => $branch === null ? null : $shop['branches'][$branch],
         'account' => $who === null ? null : $shop['accounts'][$who], 'action' => $action, 'type' => 'item', 'record' => '77',
         'details' => $details, 'created_at' => $created_at]);
}

function delete_test_data(PDO $database, string $suffix): void
{
    $shop_ids = $database->query("SELECT id FROM shops WHERE cr_number LIKE 'TEST-%-{$suffix}'")->fetchAll(PDO::FETCH_COLUMN);
    if ($shop_ids !== []) {
        $shops = implode(',', array_map('intval', $shop_ids));
        $database->exec("DELETE FROM return_requests WHERE shop_id IN ({$shops})");
        $database->exec("DELETE FROM sale_lines WHERE sale_id IN (SELECT id FROM sales WHERE shop_id IN ({$shops}))");
        $database->exec("DELETE FROM sales WHERE shop_id IN ({$shops})");
        $database->exec("DELETE FROM discount_approvals WHERE shop_id IN ({$shops})");
        $database->exec("DELETE FROM transfers WHERE shop_id IN ({$shops})");
        $database->exec("DELETE FROM activity_log WHERE shop_id IN ({$shops})");
        $database->exec("DELETE FROM items WHERE shop_id IN ({$shops})");
        $database->exec("DELETE FROM item_types WHERE shop_id IN ({$shops})");
        $database->exec("DELETE FROM account_tokens WHERE account_id IN (SELECT id FROM accounts WHERE shop_id IN ({$shops}))");
        $database->exec("DELETE FROM accounts WHERE shop_id IN ({$shops})");
        $database->exec("DELETE FROM branches WHERE shop_id IN ({$shops})");
        $database->exec("DELETE FROM shop_settings WHERE shop_id IN ({$shops})");
        $database->exec("DELETE FROM shops WHERE id IN ({$shops})");
    }
    $database->prepare('DELETE FROM login_attempts WHERE email LIKE :pattern')->execute(['pattern' => '%' . TEST_EMAIL_DOMAIN]);
}

function signed_in(array $shop, string $who, string $cookie = ''): array
{
    $browser = new_browser($cookie);
    log_in($browser, $shop['emails'][$who], $shop['password']);
    return $browser;
}

/** The text of a dashboard stat card's value (tags removed). */
function stat_value(string $body, string $id): string
{
    preg_match('/id="' . $id . '".*?class="stat-card-value num">(.*?)<\/div>/s', $body, $match);
    return trim(preg_replace('/\s+/', ' ', strip_tags($match[1] ?? 'MISSING')));
}

function stat_hint(string $body, string $id): string
{
    preg_match('/id="' . $id . '".*?class="stat-card-hint[^"]*">(.*?)<\/div>/s', $body, $match);
    return trim(preg_replace('/\s+/', ' ', strip_tags($match[1] ?? 'MISSING')));
}

function section_html(string $body, string $id): string
{
    preg_match('/id="' . $id . '"(.*?)<\/section>/s', $body, $match);
    return $match[1] ?? '';
}

function count_activity(PDO $database, string $where, array $params): int
{
    $statement = $database->prepare("SELECT COUNT(*) FROM activity_log WHERE {$where}");
    $statement->execute($params);
    return (int) $statement->fetchColumn();
}

function activity_total(string $body): int
{
    preg_match('/id="activity-total">(\d+)</', $body, $match);
    return isset($match[1]) ? (int) $match[1] : -1;
}

/* ---------- Tests ---------- */

function test_access(array $main): void
{
    echo "\nPermissions\n";
    $visitor = new_browser();
    foreach (['/overview.php', '/activity.php'] as $path) {
        $response = http_request($visitor, 'GET', $path, null, false);
        check("visitors are sent to sign in ({$path})", $response['status'] === 302 && $response['location'] === '/index.php');
    }
    $seller = signed_in($main, 'seller');
    check('a branch account cannot open the dashboard (403)', http_request($seller, 'GET', '/overview.php', null, false)['status'] === 403);
    check('a branch account cannot open the activity log (403)', http_request($seller, 'GET', '/activity.php', null, false)['status'] === 403);
    check('platform administrators have no shop dashboard or shop activity log',
        !account_can(['role' => 'admin', 'status' => 'active'], 'overview') && !account_can(['role' => 'admin', 'status' => 'active'], 'activity'));
    check('a disabled manager can open nothing', !account_can(['role' => 'manager', 'status' => 'disabled'], 'overview'));

    $manager = signed_in($main, 'manager');
    $page = http_request($manager, 'GET', '/overview.php', null, false);
    check('the manager opens the dashboard (200), marked as the current menu item', $page['status'] === 200
        && str_contains($page['body'], 'href="/overview.php" class="sidebar-link is-current"'));
    check('the manager opens the activity log (200)', http_request($manager, 'GET', '/activity.php', null, false)['status'] === 200);
    check('the placeholder "being migrated" message is gone', !str_contains($page['body'], 'This section is being migrated')
        && !str_contains($page['body'], 'هذا القسم قيد الترحيل'));
}

function test_dashboard_numbers(PDO $database, array $main, array $other, array $data): void
{
    echo "\nDashboard numbers (all branches)\n";
    $manager = signed_in($main, 'manager');
    $body = http_request($manager, 'GET', '/overview.php', null, false)['body'];

    check('items in stock = 5 (sold and in-transit items are not counted)', stat_value($body, 'stat-items') === '5');
    check('the hint shows 1 item in transit', str_starts_with(stat_hint($body, 'stat-items'), '1 '));
    check('total gold weight = 27.750 g', str_starts_with(stat_value($body, 'stat-weight'), '27.750'));
    check('inventory cost = 330.000 BHD (manager only)', str_starts_with(stat_value($body, 'stat-cost'), '330.000'));

    $rate = get_latest_gold_rate();
    if ($rate === null) {
        check('without any gold rate the estimated value shows "—"', stat_value($body, 'stat-gold-value') === '—');
    } else {
        $rate_24k = (int) $rate['price_per_unit_fils'];
        $expected = round_div(2000 * $rate_24k, 1000)                                  // 24K: 2.000 g
            + round_div(17250 * karat_rate_from_24k($rate_24k, 21), 1000)              // 21K: 10.000 + 7.250 g
            + round_div(3000 * karat_rate_from_24k($rate_24k, 22), 1000)               // 22K: 3.000 g
            + round_div(5500 * karat_rate_from_24k($rate_24k, 18), 1000);              // 18K: 5.500 g
        check('estimated gold value = weight x (24K x karat / 24) at the saved rate = ' . format_fils_as_bhd_display($expected) . ' BHD (shown with a thousands separator)',
            shown_amount_equals(stat_value($body, 'stat-gold-value'), $expected));
        check('the estimated value says it is raw gold only (or that the rate is old)',
            str_contains(stat_hint($body, 'stat-gold-value'), 'Raw gold') || str_contains(stat_hint($body, 'stat-gold-value'), 'الذهب الخام')
            || str_contains(stat_hint($body, 'stat-gold-value'), 'قديم') || str_contains(stat_hint($body, 'stat-gold-value'), 'out of date'));
    }

    check("sales today = 123.456 BHD (the other shop's 999.999 is not counted)", str_starts_with(stat_value($body, 'stat-sales-today'), '123.456'));
    if ($data['has_sale_lines']) {
        check('gold sold today = 4.000 g', str_contains(stat_hint($body, 'stat-sales-today'), '4.000'));
    }
    check('awaiting approval = 2 (1 discount + 1 return; approved requests are not counted)', stat_value($body, 'stat-pending') === '2');
    check('the hint shows 1 transfer in transit', str_contains(stat_hint($body, 'stat-pending'), '1 تحويل في الطريق')
        || str_contains(stat_hint($body, 'stat-pending'), '1 transfers in transit'));
    check('active branches = 2 / 3', stat_value($body, 'stat-branches') === '2 / 3');
    check('2 active branch accounts and 1 awaiting activation', str_starts_with(stat_hint($body, 'stat-branches'), '2 ')
        && str_contains(stat_hint($body, 'stat-branches'), '1 '));

    $branches = section_html($body, 'dashboard-branches');
    check('the branch table lists the 3 branches of this shop', substr_count($branches, '<tr>') === 4
        && str_contains($branches, 'Branch A ' . $main['suffix']) && str_contains($branches, 'Branch C ' . $main['suffix']));
    check('the inactive branch is marked inactive', str_contains($branches, 'badge badge-neutral'));

    $sales = section_html($body, 'dashboard-sales');
    check('recent sales show this shop\'s invoices, newest first', strpos($sales, $data['invoice_today']) !== false
        && strpos($sales, $data['invoice_today']) < strpos($sales, $data['invoice_old']));
    check('this month: 1 invoice, 123.456 BHD (the 40-day-old sale is not in this month)', preg_match('/1<\/span>.*?123\.456/s', $sales) === 1);

    $karats = section_html($body, 'dashboard-karats');
    check('stock by karat: 21K has 2 items (17.250 g)', preg_match('/21K<\/span>.*?<span class="num">2<\/span>.*?17\.250/s', $karats) === 1);

    $activity = section_html($body, 'dashboard-activity');
    check('recent activity shows the 8 newest events of this shop (the manager\'s own sign-in first)',
        substr_count($activity, 'class="activity-feed-item"') === 8 && strpos($activity, 'User manager') !== false
        && strpos($activity, 'User manager') < strpos($activity, 'User seller'));
    $old = http_request($manager, 'GET', '/activity.php?q=MAIN-EVENT-' . $main['suffix'], null, false)['body'];
    check('older events are still in the full activity log', activity_total($old) === 1);
    check('the dashboard links to the full activity log', str_contains($activity, 'href="/activity.php"'));

    echo "\nShop isolation\n";
    check("nothing from the other shop appears anywhere on the dashboard", !str_contains($body, 'OTHER-SECRET-' . $other['suffix'])
        && !str_contains($body, $data['invoice_other']) && !str_contains($body, 'Branch X ' . $other['suffix']) && !str_contains($body, '999.999'));
    $foreign = http_request($manager, 'GET', '/overview.php?branch=' . $other['branches']['X'], null, false)['body'];
    check("another shop's branch in ?branch= is ignored (shows this shop's own totals)", stat_value($foreign, 'stat-items') === '5'
        && !str_contains($foreign, 'Branch X ' . $other['suffix']));
    $other_manager = signed_in($other, 'manager');
    $other_body = http_request($other_manager, 'GET', '/overview.php', null, false)['body'];
    check("the other shop's manager sees only their own numbers", stat_value($other_body, 'stat-items') === '1'
        && str_starts_with(stat_value($other_body, 'stat-sales-today'), '999.999') && !str_contains($other_body, 'MAIN-EVENT-' . $main['suffix']));
    check('the other manager cannot see the hidden test text of this shop', !str_contains($other_body, $data['invoice_today']));
}

function test_dashboard_branch_filter(array $main): void
{
    echo "\nDashboard branch filter\n";
    $manager = signed_in($main, 'manager');
    $body = http_request($manager, 'GET', '/overview.php?branch=' . $main['branches']['A'], null, false)['body'];
    check('branch A: 3 items in stock, 17.500 g', stat_value($body, 'stat-items') === '3' && str_starts_with(stat_value($body, 'stat-weight'), '17.500'));
    check('branch A: sales today 123.456 BHD', str_starts_with(stat_value($body, 'stat-sales-today'), '123.456'));
    check('branch A: the branch is selected in the filter', preg_match('/value="' . $main['branches']['A'] . '" selected/', $body) === 1);
    check('branch A: only branch A is in the branch table', substr_count(section_html($body, 'dashboard-branches'), '<tr>') === 2);

    $body = http_request($manager, 'GET', '/overview.php?branch=' . $main['branches']['B'], null, false)['body'];
    check('branch B: 2 items in stock, no sales today (0)', stat_value($body, 'stat-items') === '2' && stat_value($body, 'stat-sales-today') === '0');
    check('branch B: the transfer to/from B is counted', str_contains(stat_hint($body, 'stat-pending'), '1 '));
    check('the branch choice works without JavaScript (Show button) and with it (overview.js)',
        str_contains($body, 'id="dashboard-filter-submit"') && str_contains($body, '/assets/js/overview.js'));
}

function test_dashboard_empty_and_language(array $empty, array $main): void
{
    echo "\nEmpty shop and languages\n";
    $manager = signed_in($empty, 'manager');
    $body = http_request($manager, 'GET', '/overview.php', null, false)['body'];
    check('a new shop sees "No branches yet" with a hint to add one', str_contains($body, 'لا توجد فروع بعد') && str_contains($body, 'No branches yet'));
    check('a new shop sees "No sales yet" instead of made-up numbers', str_contains($body, 'No sales recorded yet') && str_contains($body, 'No sales yet')
        && stat_value($body, 'stat-sales-today') === '0' && stat_value($body, 'stat-items') === '0');
    $activity = section_html($body, 'dashboard-activity');
    check("a new shop's recent activity has only its own manager's sign-in", substr_count($activity, 'class="activity-feed-item"') === 1
        && str_contains($activity, 'User manager') && !str_contains($activity, 'MAIN-EVENT'));
    $branch_view = http_request($manager, 'GET', '/activity.php?action=item_registered', null, false)['body'];
    check('a shop with no matching events sees a clear empty state', str_contains($branch_view, 'id="activity-empty"'));

    $arabic = http_request($manager, 'GET', '/overview.php', null, false)['body'];
    check('Arabic is the default: right-to-left', str_contains($arabic, '<html lang="ar" dir="rtl">') && str_contains($arabic, '>لوحة المدير<'));
    $english = signed_in($main, 'manager', 'musagh_lang=en');
    $body = http_request($english, 'GET', '/overview.php', null, false)['body'];
    check('English: left-to-right with English text', str_contains($body, '<html lang="en" dir="ltr">') && str_contains($body, '>Manager dashboard<'));
    check('every label has both languages for switching without reloading', str_contains($body, 'data-ar="إجمالي وزن الذهب" data-en="Total gold weight"'));
    check('top bar: the (possibly cut) manager name has a tooltip with the full name in English',
        preg_match('/<span class="account-name" data-ar="مستخدم manager" data-en="User manager"\s+data-ar-title="مستخدم manager" data-en-title="User manager"\s+title="User manager">User manager<\/span>/', $body) === 1);
    check('top bar: the tooltip is in Arabic on Arabic pages', preg_match('/class="account-name"[^>]*title="مستخدم manager">مستخدم manager</', $arabic) === 1);
    $activity = http_request($english, 'GET', '/activity.php', null, false)['body'];
    check('activity log in English: event names translated', str_contains($activity, '<html lang="en" dir="ltr">') && str_contains($activity, '>Item registered<'));
}

function test_activity_log(PDO $database, array $main, array $other): void
{
    echo "\nActivity log: list, search, filters and pages\n";
    $manager = signed_in($main, 'manager');
    $all = count_activity($database, 'shop_id = :shop', ['shop' => $main['id']]);

    $body = http_request($manager, 'GET', '/activity.php', null, false)['body'];
    check("the total is the number of this shop's events ({$all})", activity_total($body) === $all);
    check('25 events on the first page', substr_count($body, 'data-activity-id=') === 25);
    check('pages: "1 / 2" with a Next link', str_contains($body, 'id="activity-page">1 / 2') && str_contains($body, 'rel="next"'));
    $page2 = http_request($manager, 'GET', '/activity.php?page=2', null, false)['body'];
    check('page 2 shows the remaining events', substr_count($page2, 'data-activity-id=') === $all - 25 && str_contains($page2, 'rel="prev"'));
    $page99 = http_request($manager, 'GET', '/activity.php?page=99', null, false)['body'];
    check('a page number past the end shows the last page', str_contains($page99, 'id="activity-page">2 / 2'));
    check('newest first: the January event is on the last page', !str_contains($body, 'JANUARY-EVENT') && str_contains($page2, 'JANUARY-EVENT'));
    check('events show the user, the translated event name and the branch',
        str_contains($body, 'User seller') && str_contains($body, 'تسجيل قطعة') && str_contains($body, 'Branch A ' . $main['suffix']));

    $body = http_request($manager, 'GET', '/activity.php?q=MAIN-EVENT-' . $main['suffix'], null, false)['body'];
    check('search by details finds exactly 1 event', activity_total($body) === 1);
    $body = http_request($manager, 'GET', '/activity.php?q=' . urlencode('User stock'), null, false)['body'];
    check('search by user name', activity_total($body) === count_activity($database, 'shop_id = :shop AND account_id = :account',
        ['shop' => $main['id'], 'account' => $main['accounts']['stock']]));
    $body = http_request($manager, 'GET', '/activity.php?q=' . urlencode('%'), null, false)['body'];
    check('"%" is searched as a character, not as "match everything"', activity_total($body) === 0);

    $body = http_request($manager, 'GET', '/activity.php?action=branch_created', null, false)['body'];
    check('event type filter', activity_total($body) === 1 && preg_match('/value="branch_created" selected/', $body) === 1);
    $body = http_request($manager, 'GET', '/activity.php?branch=' . $main['branches']['A'], null, false)['body'];
    check('branch filter', activity_total($body) === count_activity($database, 'shop_id = :shop AND branch_id = :branch',
        ['shop' => $main['id'], 'branch' => $main['branches']['A']]));
    // The branch choice is saved (top-bar scope) until "all" is chosen; the checks after it are about every branch
    $body = http_request($manager, 'GET', '/activity.php', null, false)['body'];
    check('the chosen branch is saved: the next visit without ?branch= still shows branch A only', activity_total($body) === count_activity($database,
        'shop_id = :shop AND branch_id = :branch', ['shop' => $main['id'], 'branch' => $main['branches']['A']]));
    $body = http_request($manager, 'GET', '/activity.php?branch=all', null, false)['body'];
    check('branch=all brings back every branch', activity_total($body) === $all);
    $body = http_request($manager, 'GET', '/activity.php?branch=all&account=' . $main['accounts']['seller'], null, false)['body'];
    check('user filter', activity_total($body) === count_activity($database, 'shop_id = :shop AND account_id = :account',
        ['shop' => $main['id'], 'account' => $main['accounts']['seller']]));
    $body = http_request($manager, 'GET', '/activity.php?branch=all&from=2026-01-15&to=2026-01-15', null, false)['body'];
    check('date filter: one day (Bahrain time) finds the January event only', activity_total($body) === 1 && str_contains($body, 'JANUARY-EVENT'));
    $body = http_request($manager, 'GET', '/activity.php?branch=all&from=2026-01-16&to=2026-01-14', null, false)['body'];
    check('dates given in the wrong order are swapped (14-16 January finds the January event)', activity_total($body) === 1);
    $body = http_request($manager, 'GET', '/activity.php?branch=all&from=2026-02-31&action=nonsense', null, false)['body'];
    check('an impossible date and an unknown event type are ignored', activity_total($body) === $all);
    $body = http_request($manager, 'GET', '/activity.php?q=MAIN-EVENT-' . $main['suffix'] . '&action=item_registered&branch=' . $main['branches']['A'], null, false)['body'];
    check('filters combine, and "Clear filters" appears', activity_total($body) === 1 && str_contains($body, 'id="activity-clear"'));
    $body = http_request($manager, 'GET', '/activity.php?branch=all&q=no-such-text-anywhere', null, false)['body'];
    check('no match shows a clear empty state', str_contains($body, 'id="activity-empty"') && str_contains($body, 'No events match the search'));
    $body = http_request($manager, 'GET', '/activity.php?branch=all&action=item_registered&page=1', null, false)['body'];
    check('page links keep the filters', !str_contains($body, 'rel="next"') || str_contains($body, 'action=item_registered'));

    echo "\nActivity log: isolation and safety\n";
    $body = http_request($manager, 'GET', '/activity.php?branch=all', null, false)['body'] . $page2;
    check("the other shop's events never appear", !str_contains($body, 'OTHER-SECRET-' . $other['suffix']));
    $body = http_request($manager, 'GET', '/activity.php?branch=all&account=' . $other['accounts']['manager'], null, false)['body'];
    check("another shop's user in ?account= is ignored (no data from that shop)", activity_total($body) === $all && !str_contains($body, 'OTHER-SECRET'));
    $body = http_request($manager, 'GET', '/activity.php?branch=' . $other['branches']['X'], null, false)['body'];
    check("another shop's branch in ?branch= is ignored", activity_total($body) === $all);
   preg_match('/<select\b[^>]*id="activity-account"[^>]*>(.*?)<\/select>/s', $body, $matches);
$account_options = $matches[1] ?? '';

check("the user filter lists only this shop's accounts",
    $account_options !== ''
    && !str_contains($account_options, 'User manager-OTHER')
    && !str_contains($account_options, 'value="' . $other['accounts']['manager'] . '"'));
    $body = http_request($manager, 'GET', '/activity.php?branch=all&q=' . urlencode('<script>'), null, false)['body'];
    check('details are escaped (a stored <script> is shown as text)', !str_contains($body, '<script>alert(1)</script>')
        && str_contains($body, '&lt;script&gt;alert(1)&lt;/script&gt;'));
    check('the search text is escaped in the form', str_contains($body, 'value="&lt;script&gt;"'));
}

function test_filter_reading(): void
{
    echo "\nFilter reading (no database)\n";
    $allowed = ['actions' => ACTIVITY_ACTIONS, 'branch_ids' => [5], 'account_ids' => [9]];
    $filters = read_activity_filters(['branch' => '5', 'account' => '10', 'q' => str_repeat('x', 200), 'page' => '-3'], $allowed);
    check('own branch accepted, unknown account ignored', $filters['branch_id'] === 5 && $filters['account_id'] === null);
    check('search is limited to 80 characters and the page to at least 1', mb_strlen($filters['search']) === 80 && $filters['page'] === 1);
    $filters = read_activity_filters(['branch' => ['5'], 'from' => '2026-13-01', 'to' => '2026-11-02'], $allowed);
    check('array values and invalid dates are ignored', $filters['branch_id'] === null && $filters['from'] === null && $filters['to'] === '2026-11-02');
    check('LIKE wildcards are escaped', escape_like('50%_off\\') === '50\\%\\_off\\\\');
}

/* ---------- Gross / refunds / net, shop-wide branch card, readable event names ---------- */

function test_dashboard_period_sales(PDO $database, array $main, array $other, array $data): void
{
    echo "\nDashboard: gross sales, completed refunds and net sales in the period\n";
    $manager = signed_in($main, 'manager', 'musagh_lang=en');
    $old_day = date('Y-m-d', strtotime('-40 days'));
    $old_same_year = date('Y', strtotime('-40 days')) === date('Y');

    $body = http_request($manager, 'GET', '/overview.php', null, false)['body'];
    check('default period (this month): gross = 123.456 BHD (the 40-day-old invoice and the other shop are excluded)',
        str_starts_with(stat_value($body, 'stat-gross-sales'), '123.456') && str_starts_with(stat_hint($body, 'stat-gross-sales'), '1 '));
    check('no refunds completed: refunds = 0.000, net = gross',
        str_starts_with(stat_value($body, 'stat-refunds'), '0.000') && str_starts_with(stat_value($body, 'stat-net-sales'), '123.456'));
    check('existing invoice totals are unchanged (sales today 123.456 BHD)', str_starts_with(stat_value($body, 'stat-sales-today'), '123.456'));
    check('the period line names the period and the branch scope',
        str_contains(section_html($body, 'dashboard-period-sales'), 'This month') && str_contains(section_html($body, 'dashboard-period-sales'), 'All branches'));

    $body = http_request($manager, 'GET', '/overview.php?period=custom&from=' . $old_day . '&to=' . $old_day, null, false)['body'];
    check('custom range on the old invoice\'s day: gross = 50.000 BHD from 1 invoice',
        str_starts_with(stat_value($body, 'stat-gross-sales'), '50.000') && str_starts_with(stat_hint($body, 'stat-gross-sales'), '1 '));
    check('custom range: the dates are kept in the filter', str_contains($body, 'value="' . $old_day . '"'));
    check('custom range: sales today still shows 123.456 BHD', str_starts_with(stat_value($body, 'stat-sales-today'), '123.456'));

    $body = http_request($manager, 'GET', '/overview.php?period=this_year&branch=' . $main['branches']['B'], null, false)['body'];
    check('branch filter + period: branch B this year = ' . ($old_same_year ? '50.000' : '0.000'),
        str_starts_with(stat_value($body, 'stat-gross-sales'), $old_same_year ? '50.000' : '0.000'));
    $body = http_request($manager, 'GET', '/overview.php?period=this_year&branch=' . $main['branches']['A'], null, false)['body'];
    check('branch filter + period: branch A this year = 123.456', str_starts_with(stat_value($body, 'stat-gross-sales'), '123.456'));
    check('the sales reports link keeps the period and branch',
        str_contains($body, 'href="/sales-reports.php?period=this_year&amp;branch=' . $main['branches']['A'] . '"'));

    $body = http_request($manager, 'GET', '/overview.php?period=this_year&branch=' . $other['branches']['X'], null, false)['body'];
    check("another shop's branch is ignored: never the other shop's 999.999", !str_contains(section_html($body, 'dashboard-period-sales'), '999.999'));
    $body = http_request($manager, 'GET', '/overview.php?period=custom&from=bad', null, false)['body'];
    check('an incomplete custom range shows a note and falls back to this month',
        str_contains($body, 'For a custom range, choose both') && str_starts_with(stat_value($body, 'stat-gross-sales'), '123.456'));
    check('Arabic labels are present for switching', str_contains($body, 'data-ar="صافي مبيعات الفترة" data-en="Net sales in the period"')
        && str_contains($body, 'data-ar="المبالغ المستردة" data-en="Completed refunds"'));

    // Refund rules on real rows, inside a transaction that is rolled back (no gold rate or sale is left behind)
    $database->beginTransaction();
    try {
        $rate_id = insert_row($database, "INSERT INTO gold_rates (karat, price_per_unit_fils, source) VALUES (24, 40000, 'test')", []);
        $sale_id = add_sale($database, $main, 'A', 'TEST-INV-' . $main['suffix'] . '-R', 30000, 0, date('c'));
        $add_refund = function (string $branch, string $status, int $fils, ?string $refunded_at) use ($database, $main, $sale_id, $rate_id) {
            $item = add_item($database, $main, $branch, 22, 1000, 1000, 'sold');
            $line = add_sale_line($database, $sale_id, $item, 1000, $rate_id);
            insert_row($database, "INSERT INTO return_requests (shop_id, branch_id, sale_id, sale_line_id, item_id, reason, paid_fils, status, requested_by, refund_fils, refunded_at)
                                   VALUES (:shop, :branch, :sale, :line, :item, 'test', :fils, :status, :by, :refund, CAST(:at AS timestamptz))",
                ['shop' => $main['id'], 'branch' => $main['branches'][$branch], 'sale' => $sale_id, 'line' => $line, 'item' => $item,
                 'fils' => $fils, 'status' => $status, 'by' => $main['accounts']['manager'], 'refund' => $refunded_at === null ? null : $fils, 'at' => $refunded_at]);
        };
        $add_refund('A', 'refunded', 20000, date('c'));                          // completed now, branch A
        $add_refund('B', 'refunded', 7000, date('c', strtotime('-40 days')));    // completed 40 days ago, branch B
        $add_refund('A', 'approved', 5000, null);                                // approved, not refunded yet

        $month = get_period_sales_summary($main['id'], null, resolve_report_period(['period' => 'this_month']));
        check('this month: gross 153.456, 1 completed refund of 20.000, net 133.456 (approved-only and older refunds excluded)',
            $month['gross_fils'] === 153456 && $month['refunds'] === 1 && $month['refund_fils'] === 20000 && $month['net_fils'] === 133456);
        $branch_b = get_period_sales_summary($main['id'], $main['branches']['B'], resolve_report_period(['period' => 'custom', 'from' => $old_day, 'to' => $old_day]));
        check('custom day 40 days ago, branch B: gross 50.000, refund 7.000, net 43.000',
            $branch_b['gross_fils'] === 50000 && $branch_b['refund_fils'] === 7000 && $branch_b['net_fils'] === 43000);
        $branch_a_old = get_period_sales_summary($main['id'], $main['branches']['A'], resolve_report_period(['period' => 'custom', 'from' => $old_day, 'to' => $old_day]));
        check('branch A on that day: no refunds (branch B\'s refund is not counted)', $branch_a_old['refund_fils'] === 0 && $branch_a_old['refunds'] === 0);
        $other_shop = get_period_sales_summary($other['id'], null, resolve_report_period(['period' => 'this_month']));
        check("the other shop's summary has none of this shop's refunds", $other_shop['refund_fils'] === 0 && $other_shop['gross_fils'] === 999999);
        // The dashboard and the sales reports must give the same totals for the same period and branch
        $branches = list_shop_branches($main['id']);
        $sellers = list_shop_sellers($main['id']);
        foreach ([
            'this month, all branches' => ['period' => 'this_month'],
            'today, branch A'          => ['period' => 'today', 'branch' => (string) $main['branches']['A']],
            'old day, branch B'        => ['period' => 'custom', 'from' => $old_day, 'to' => $old_day, 'branch' => (string) $main['branches']['B']],
            'this year, all branches'  => ['period' => 'this_year'],
        ] as $label => $query) {
            $filters = read_sales_filters($query, $branches, $sellers);
            $report = build_sales_report($main['id'], $filters, $branches);
            $dash = get_period_sales_summary($main['id'], $filters['branch_id'], $filters['period']);
            check("dashboard = sales reports ({$label}): gross, invoices and refunds",
                $dash['gross_fils'] === (int) $report['summary']['total_fils'] && $dash['invoices'] === (int) $report['summary']['invoices']
                && $dash['refund_fils'] === (int) $report['refunds']['refund_fils'] && $dash['refunds'] === (int) $report['refunds']['refunds']);
        }
        $filters = read_sales_filters(['period' => 'today'], $branches, $sellers);
        $report = build_sales_report($main['id'], $filters, $branches);
        check('sales reports include a sale and a refund recorded in this same second (microsecond period end)',
            (int) $report['summary']['total_fils'] === 153456 && (int) $report['refunds']['refund_fils'] === 20000);
        $today_a = get_period_sales_summary($main['id'], $main['branches']['A'], resolve_report_period(['period' => 'today']));
        $add_refund('A', 'refunded', 200000, date('c'));
        $negative = get_period_sales_summary($main['id'], $main['branches']['A'], resolve_report_period(['period' => 'today']));
        check('net can go below zero when refunds exceed the period\'s sales', $negative['net_fils'] === $today_a['net_fils'] - 200000 && $negative['net_fils'] < 0);
    } finally {
        $database->rollBack();
    }
}

function test_branch_card_is_shop_wide(array $main): void
{
    echo "\nDashboard: active branches is shop-wide\n";
    $manager = signed_in($main, 'manager', 'musagh_lang=en');
    $all = http_request($manager, 'GET', '/overview.php', null, false)['body'];
    $branch_a = http_request($manager, 'GET', '/overview.php?branch=' . $main['branches']['A'], null, false)['body'];
    check('the card is labelled as whole shop in both languages',
        str_contains($all, 'data-ar="الفروع النشطة (كل المحل)" data-en="Active branches (whole shop)"'));
    check('the hint says the branch filter does not change it', str_contains(stat_hint($all, 'stat-branches'), 'Shop-wide, not affected by the branch filter'));
    check('the numbers stay 2 / 3 when one branch is selected', stat_value($branch_a, 'stat-branches') === '2 / 3' && stat_value($all, 'stat-branches') === '2 / 3');
}

function test_readable_event_names(PDO $database, array $main): void
{
    echo "\nReadable event names (dashboard and activity log)\n";
    add_activity($database, $main, 'seller', 'A', 'sale_completed', 'INV-READABLE');
    add_activity($database, $main, 'seller', 'A', 'transfer_dispatched', '');
    add_activity($database, $main, 'manager', null, 'password_reset_requested', 'link_sent');
    add_activity($database, $main, 'manager', null, 'mystery_event', '');

    $english = signed_in($main, 'manager', 'musagh_lang=en');
    $dashboard = section_html(http_request($english, 'GET', '/overview.php', null, false)['body'], 'dashboard-activity');
    check('dashboard: sale, transfer and password reset events have readable names',
        str_contains($dashboard, '>Sale completed<') && str_contains($dashboard, '>Transfer dispatched<') && str_contains($dashboard, '>Password reset requested<'));
    check('dashboard: the reset detail code is translated', str_contains($dashboard, '>Reset link sent<') && !str_contains($dashboard, 'link_sent'));
    check('dashboard: an unknown event shows "Other event" with its code', str_contains($dashboard, '>Other event<') && str_contains($dashboard, 'mystery_event'));
    check('dashboard: no raw identifier is shown as an event name', !preg_match('/<strong>\s*(sale_completed|transfer_dispatched|password_reset_requested)\s*</', $dashboard));

    $log = http_request($english, 'GET', '/activity.php', null, false)['body'];
    check('activity log: readable names in the table', str_contains($log, '>Sale completed<') && str_contains($log, '>Password reset requested<'));
    check('activity log: the event filter lists readable names', str_contains($log, 'data-en="Sale completed"') && str_contains($log, 'data-en="Refund completed"'));
    check('activity log: Arabic names are present', str_contains($log, 'data-ar="إتمام عملية بيع"') && str_contains($log, 'data-ar="أُرسل رابط إعادة التعيين"'));
    $filtered = http_request($english, 'GET', '/activity.php?action=sale_completed', null, false)['body'];
    check('activity log: filtering by a newly named event works', activity_total($filtered) === 1 && str_contains($filtered, 'INV-READABLE'));
}

/* ---------- Run ---------- */

$database = get_database_connection();
$real_counts = fn () => $database->query(
    "SELECT (SELECT COUNT(*) FROM shops WHERE cr_number NOT LIKE 'TEST-%') || '/' ||
            (SELECT COUNT(*) FROM accounts WHERE email NOT LIKE '%" . TEST_EMAIL_DOMAIN . "') || '/' ||
            (SELECT COUNT(*) FROM gold_rates) || '/' || (SELECT COUNT(*) FROM sales WHERE invoice_no NOT LIKE 'TEST-INV-%') || '/' ||
            (SELECT COUNT(*) FROM items WHERE code NOT LIKE 'TST-%')"
)->fetchColumn();
$before = $real_counts();

try {
    // MAIN: branches A, B (active) and C (inactive); OTHER: branch X; EMPTY: no branches at all
    $main = create_shop($database, 'MAIN', $suffix, ['A' => ['A', true], 'B' => ['B', true], 'C' => ['C', false]]);
    add_account($database, $main, 'seller', 'branch', $main['branches']['A']);
    add_account($database, $main, 'stock', 'branch', $main['branches']['B']);
    add_account($database, $main, 'invited', 'branch', $main['branches']['C'], 'invited');   // One account per branch
    $other = create_shop($database, 'OTHER', $suffix, ['X' => ['X', true]]);
    $empty = create_shop($database, 'EMPTY', $suffix, []);

    // MAIN stock: A = 21K 10 g, 18K 5.5 g, 24K 2 g (+ 1 sold 22K 4 g); B = 21K 7.25 g, 22K 3 g (+ 1 in transit 18K 1 g)
    add_item($database, $main, 'A', 21, 10000, 100000);
    add_item($database, $main, 'A', 18, 5500, 50000);
    add_item($database, $main, 'A', 24, 2000, 80000);
    $sold_item = add_item($database, $main, 'A', 22, 4000, 60000, 'sold');
    add_item($database, $main, 'B', 21, 7250, 70000);
    add_item($database, $main, 'B', 22, 3000, 30000);
    $moving_item = add_item($database, $main, 'B', 18, 1000, 10000, 'in_transit');
    add_item($database, $other, 'X', 21, 999000, 9990000);

    // Sales: MAIN today in A, MAIN 40 days ago in B, OTHER today
    $data = [
        'invoice_today' => 'TEST-INV-' . $suffix . '-1',
        'invoice_old'   => 'TEST-INV-' . $suffix . '-2',
        'invoice_other' => 'TEST-INV-' . $suffix . '-9',
    ];
    $sale_today = add_sale($database, $main, 'A', $data['invoice_today'], 123456, 1234, date('c'));
    add_sale($database, $main, 'B', $data['invoice_old'], 50000, 500, date('c', strtotime('-40 days')));
    add_sale($database, $other, 'X', $data['invoice_other'], 999999, 9999, date('c'));
    $rate = get_latest_gold_rate();
    $data['has_sale_lines'] = $rate !== null;   // sale_lines need a real gold rate (none is ever created by this test)
    if ($rate !== null) {
        $line = add_sale_line($database, $sale_today, $sold_item, 4000, (int) $rate['id']);
        insert_row($database, "INSERT INTO return_requests (shop_id, branch_id, sale_id, sale_line_id, item_id, reason, paid_fils, requested_by)
                               VALUES (:shop, :branch, :sale, :line, :item, 'test', 1, :by)",
            ['shop' => $main['id'], 'branch' => $main['branches']['A'], 'sale' => $sale_today, 'line' => $line, 'item' => $sold_item, 'by' => $main['accounts']['seller']]);
    }

    // Requests: 1 pending + 1 approved discount, 1 transfer in transit (B -> A)
    foreach (['pending', 'approved'] as $status) {
        insert_row($database, "INSERT INTO discount_approvals (shop_id, branch_id, requested_by, item_ids, subtotal_fils, discount_fils, quote_key, status)
                               VALUES (:shop, :branch, :by, '{1}', 1000, 100, :key, :status)",
            ['shop' => $main['id'], 'branch' => $main['branches']['A'], 'by' => $main['accounts']['seller'], 'key' => 'test-' . $status . $suffix, 'status' => $status]);
    }
    insert_row($database, 'INSERT INTO transfers (shop_id, item_id, from_branch_id, to_branch_id, dispatched_by) VALUES (:shop, :item, :from, :to, :by)',
        ['shop' => $main['id'], 'item' => $moving_item, 'from' => $main['branches']['B'], 'to' => $main['branches']['A'], 'by' => $main['accounts']['stock']]);

    // Activity: named events, one in January, one with HTML, 30 sign-ins for paging, and the other shop's secret
    add_activity($database, $main, 'manager', null, 'branch_created', 'Branch A');
    add_activity($database, $main, 'seller', 'A', 'item_registered', 'MAIN-EVENT-' . $suffix . ' · 21K · 10.000 g');
    add_activity($database, $main, 'manager', null, 'settings_changed', 'JANUARY-EVENT', '2026-01-15 10:00:00+03');
    add_activity($database, $main, 'stock', 'B', 'item_edited', '<script>alert(1)</script>');
    for ($i = 0; $i < 30; $i++) {
        add_activity($database, $main, $i % 2 === 0 ? 'seller' : 'stock', $i % 2 === 0 ? 'A' : 'B', 'login_succeeded', '');
    }
    add_activity($database, $other, 'manager', 'X', 'item_registered', 'OTHER-SECRET-' . $suffix);

    test_filter_reading();
    test_access($main);
    test_dashboard_numbers($database, $main, $other, $data);
    test_dashboard_branch_filter($main);
    test_dashboard_empty_and_language($empty, $main);
    test_activity_log($database, $main, $other);
    test_dashboard_period_sales($database, $main, $other, $data);
    test_branch_card_is_shop_wide($main);
    test_readable_event_names($database, $main);
} finally {
    delete_test_data($database, $suffix);
}

echo "\nCleanup\n";
check('all test shops, accounts, items, sales and events were removed',
    (int) $database->query("SELECT COUNT(*) FROM shops WHERE cr_number LIKE 'TEST-%-{$suffix}'")->fetchColumn() === 0
    && (int) $database->query("SELECT COUNT(*) FROM sales WHERE invoice_no LIKE 'TEST-INV-{$suffix}-%'")->fetchColumn() === 0
    && (int) $database->query("SELECT COUNT(*) FROM items WHERE code LIKE 'TST-{$suffix}-%'")->fetchColumn() === 0);
check('real shops, accounts, gold rates, sales and items are untouched', $real_counts() === $before);

print_summary_and_exit();
