<?php
/*
 * Inventory movements report (reports-movements.php) and its CSV files.
 *
 * 1. Start the app:  musagh-php\scripts\start-app.cmd
 * 2. Run:            C:\xampp\php\php.exe musagh-php/tests/inventory_movement_test.php
 *
 * Checks the periods (Bahrain time, week from Sunday), registrations per period / day / month,
 * the breakdown by branch, karat and type, the warnings for edited or moved items, that sales,
 * transfers, returns, adjustments and balances are shown as "Not available" (never as zero),
 * permissions, shop isolation, CSV files and languages.
 *
 * Test data only: shops TEST-..., emails @musagh-test.invalid, item codes TMV-.... Deleted at the end.
 */

require_once __DIR__ . '/test_helpers.php';
require_once __DIR__ . '/../src/database.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/inventory_movements.php';

date_default_timezone_set('Asia/Bahrain');
$suffix = bin2hex(random_bytes(4));

/* ---------- Test data ---------- */

function insert_row(PDO $database, string $sql, array $params): int
{
    $statement = $database->prepare($sql . ' RETURNING id');
    $statement->execute($params);
    return (int) $statement->fetchColumn();
}

function create_shop(PDO $database, string $label, string $suffix, array $branches): array
{
    $shop = ['label' => $label, 'suffix' => $suffix, 'password' => random_password(), 'branches' => [], 'emails' => [], 'accounts' => []];
    $hash = password_hash($shop['password'], PASSWORD_DEFAULT);
    $shop['id'] = insert_row($database, "INSERT INTO shops (name_ar, name_en, cr_number, status) VALUES (:n, :n, :cr, 'active')",
        ['n' => 'Shop ' . $label . ' ' . $suffix, 'cr' => 'TEST-' . $label . '-' . $suffix]);
    $database->prepare('INSERT INTO shop_settings (shop_id) VALUES (:id)')->execute(['id' => $shop['id']]);
    foreach ($branches as $key) {
        $shop['branches'][$key] = insert_row($database, "INSERT INTO branches (shop_id, name_ar, name_en) VALUES (:s, :ar, :en)",
            ['s' => $shop['id'], 'ar' => 'فرع ' . $key . ' ' . $suffix, 'en' => 'Branch ' . $key . ' ' . $suffix]);
    }
    $people = ['manager' => ['manager', null]] + (isset($shop['branches']['A']) ? ['seller' => ['branch', $shop['branches']['A']]] : []);
    foreach ($people as $key => [$role, $branch_id]) {
        $shop['emails'][$key] = $key . '-' . $label . '-' . $suffix . TEST_EMAIL_DOMAIN;
        $shop['accounts'][$key] = insert_row($database,
            "INSERT INTO accounts (role, shop_id, branch_id, display_name_ar, display_name_en, email, password_hash, status, can_sell, can_register_inventory)
             VALUES (:r, :s, :b, :n, :n, :e, :h, 'active', 't', 't')",
            ['r' => $role, 's' => $shop['id'], 'b' => $branch_id, 'n' => $key, 'e' => $shop['emails'][$key], 'h' => $hash]);
    }
    return $shop;
}

/** An item registered at an exact time ($registered: a timestamp with time zone, or null = now). */
function add_item(PDO $database, array $shop, string $branch, string $type, int $karat, int $weight_mg, int $cost_fils,
                  ?string $registered, string $status = 'available', string $description = ''): int
{
    static $number = 0;
    $number++;
    return insert_row($database,
        "INSERT INTO items (code, shop_id, branch_id, item_type, description_ar, description_en, karat, weight_mg, cost_fils,
                            making_basis, making_value, status, created_by, created_at)
         VALUES (:code, :shop, :branch, :type, :d, :d, :karat, :weight, :cost, 'per_gram', 2000, :status, :by,
                 COALESCE(CAST(:registered AS timestamptz), now()))",
        ['code' => 'TMV-' . $shop['suffix'] . '-' . $number, 'shop' => $shop['id'], 'branch' => $shop['branches'][$branch], 'type' => $type,
         'd' => $description, 'karat' => $karat, 'weight' => $weight_mg, 'cost' => $cost_fils, 'status' => $status,
         'by' => $shop['accounts']['manager'], 'registered' => $registered]);
}

function delete_test_data(PDO $database, string $suffix): void
{
    $shop_ids = $database->query("SELECT id FROM shops WHERE cr_number LIKE 'TEST-%-{$suffix}'")->fetchAll(PDO::FETCH_COLUMN);
    if ($shop_ids !== []) {
        $shops = implode(',', array_map('intval', $shop_ids));
        foreach (['transfers', 'activity_log', 'items', 'item_types'] as $table) {
            $database->exec("DELETE FROM {$table} WHERE shop_id IN ({$shops})");
        }
        $database->exec("DELETE FROM accounts WHERE shop_id IN ({$shops})");
        foreach (['branches', 'shop_settings'] as $table) {
            $database->exec("DELETE FROM {$table} WHERE shop_id IN ({$shops})");
        }
        $database->exec("DELETE FROM shops WHERE id IN ({$shops})");
    }
    $database->prepare('DELETE FROM login_attempts WHERE email LIKE :p')->execute(['p' => '%' . TEST_EMAIL_DOMAIN]);
}

function signed_in(array $shop, string $who, string $cookie = ''): array
{
    $browser = new_browser($cookie);
    log_in($browser, $shop['emails'][$who], $shop['password']);
    return $browser;
}

function stat_value(string $body, string $id): string
{
    preg_match('/id="' . $id . '".*?class="stat-card-value num">(.*?)<\/div>/s', $body, $m);
    return trim(preg_replace('/\s+/', ' ', strip_tags($m[1] ?? 'MISSING')));
}

function table_rows(string $body, string $id): array
{
    if (!preg_match('/<table class="data-table" id="' . $id . '">(.*?)<\/table>/s', $body, $m)) {
        return [];
    }
    preg_match_all('/<tr>(.*?)<\/tr>/s', preg_replace('/<thead>.*?<\/thead>/s', '', $m[1]), $rows);
    return array_map(function ($row) {
        preg_match_all('/<t[hd][^>]*>(.*?)<\/t[hd]>/s', $row, $cells);
        return array_map(fn ($cell) => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($cell)))), $cells[1]);
    }, $rows[1]);
}

function download_csv(array &$browser, string $query): array
{
    $curl = curl_init(BASE_URL . '/reports-movements-export.php?' . $query);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_COOKIEFILE => $browser['cookie_file'], CURLOPT_COOKIEJAR => $browser['cookie_file']]);
    if ($browser['extra_cookie'] !== '') {
        curl_setopt($curl, CURLOPT_COOKIE, $browser['extra_cookie']);
    }
    $response = (string) curl_exec($curl);
    $size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    $headers = substr($response, 0, $size);
    $body = substr($response, $size);
    preg_match('/^Content-Disposition:\s*(.+)$/mi', $headers, $d);
    $bom = str_starts_with($body, "\xEF\xBB\xBF");
    $lines = preg_split('/\r\n/', rtrim(substr($body, $bom ? 3 : 0), "\r\n"));
    return ['status' => $status, 'disposition' => trim($d[1] ?? ''), 'bom' => $bom,
            'rows' => $lines === [''] ? [] : array_map(fn ($line) => str_getcsv($line, ',', '"', ''), $lines)];
}

/* ---------- 1. Periods (no database) ---------- */

function test_periods(): void
{
    echo "1. Periods in Bahrain time\n";
    $bahrain = new DateTimeZone('Asia/Bahrain');
    $now = new DateTimeImmutable('2026-11-17 14:30:00', $bahrain);   // A Tuesday
    $range = fn (array $q, $at = null) => (function ($p) {
        return $p['start']->format('Y-m-d H:i') . ' -> ' . $p['end']->format('Y-m-d H:i');
    })(resolve_report_period($q, $at ?? $now));

    check('today: 00:00 -> now', $range(['period' => 'today']) === '2026-11-17 00:00 -> 2026-11-17 14:30');
    check('this week starts on Sunday (15 Nov)', $range(['period' => 'this_week']) === '2026-11-15 00:00 -> 2026-11-17 14:30');
    check('on a Sunday, this week starts that same day',
        $range(['period' => 'this_week'], new DateTimeImmutable('2026-11-15 09:00:00', $bahrain)) === '2026-11-15 00:00 -> 2026-11-15 09:00');
    check('on a Saturday, this week started the Sunday before',
        $range(['period' => 'this_week'], new DateTimeImmutable('2026-11-21 20:00:00', $bahrain)) === '2026-11-15 00:00 -> 2026-11-21 20:00');
    check('this month: the 1st -> now', $range(['period' => 'this_month']) === '2026-11-01 00:00 -> 2026-11-17 14:30');
    check('last month: the whole of October', $range(['period' => 'last_month']) === '2026-10-01 00:00 -> 2026-11-01 00:00');
    check('last month in January is December of the year before',
        $range(['period' => 'last_month'], new DateTimeImmutable('2026-01-05 10:00:00', $bahrain)) === '2025-12-01 00:00 -> 2026-01-01 00:00');
    check('this year: 1 January -> now', $range(['period' => 'this_year']) === '2026-01-01 00:00 -> 2026-11-17 14:30');
    check('custom: both days included', $range(['period' => 'custom', 'from' => '2026-03-01', 'to' => '2026-03-31']) === '2026-03-01 00:00 -> 2026-04-01 00:00');
    check('custom dates in the wrong order are swapped', $range(['period' => 'custom', 'from' => '2026-03-31', 'to' => '2026-03-01']) === '2026-03-01 00:00 -> 2026-04-01 00:00');
    check('a custom range reaching the future stops at now', $range(['period' => 'custom', 'from' => '2026-11-10', 'to' => '2026-12-31']) === '2026-11-10 00:00 -> 2026-11-17 14:30');
    $invalid = resolve_report_period(['period' => 'custom', 'from' => '2026-02-30'], $now);
    check('an impossible custom date falls back to this month, flagged', $invalid['key'] === 'this_month' && $invalid['custom_invalid'] === true);
    check('an unknown period is the default (this month)', resolve_report_period(['period' => 'forever'], $now)['key'] === 'this_month');
    check('periods are in Bahrain time even when given another time zone',
        resolve_report_period(['period' => 'today'], new DateTimeImmutable('2026-11-16 22:00:00', new DateTimeZone('UTC')))['first_day'] === '2026-11-17');
    $month = resolve_report_period(['period' => 'custom', 'from' => '2026-03-01', 'to' => '2026-03-31'], $now);
    check('up to 62 days: one bar per day (31 for March)', $month['granularity'] === 'day' && count(period_buckets($month)) === 31);
    $year = resolve_report_period(['period' => 'this_year'], $now);
    check('this year: one bar per month (January to November)', $year['granularity'] === 'month'
        && period_buckets($year) === ['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06', '2026-07', '2026-08', '2026-09', '2026-10', '2026-11']);
}

/* ---------- 2. The page ---------- */

function test_access(array $main): void
{
    echo "\n2. Permissions and tabs\n";
    $visitor = new_browser();
    $response = http_request($visitor, 'GET', '/reports-movements.php', null, false);
    check('visitors are sent to sign in', $response['status'] === 302 && $response['location'] === '/index.php');
    $seller = signed_in($main, 'seller');
    check('a branch account cannot open the movements report (403)', http_request($seller, 'GET', '/reports-movements.php', null, false)['status'] === 403);
    check('a branch account cannot download its CSV (403)', download_csv($seller, 'section=items')['status'] === 403);

    $manager = signed_in($main, 'manager');
    $page = http_request($manager, 'GET', '/reports-movements.php', null, false);
    check('the manager opens the movements report (200), "Reports" marked in the menu', $page['status'] === 200
        && str_contains($page['body'], 'href="/reports.php" class="sidebar-link is-current"'));
    check('two tabs: Current inventory and Inventory movements (current one marked)', str_contains($page['body'], 'href="/reports.php"')
        && preg_match('/class="report-tab is-current" href="\/reports-movements.php" aria-current="page"/', $page['body']) === 1);
    $current = http_request($manager, 'GET', '/reports.php', null, false)['body'];
    check('the current inventory page has the same tabs, with itself marked', preg_match('/class="report-tab is-current" href="\/reports.php"/', $current) === 1
        && str_contains($current, 'href="/reports-movements.php"'));
}

function test_registrations(array $main, array $other, array $data): void
{
    echo "\n3. Registrations by period, day and group\n";
    $manager = signed_in($main, 'manager');
    $get = fn (string $query) => http_request($manager, 'GET', '/reports-movements.php?' . $query, null, false)['body'];

    $day = $get('period=custom&from=2026-03-11&to=2026-03-11');
    check('11 March (Bahrain): 2 items - 00:00:30 and 21:30 UTC the day before (= 00:30 Bahrain); not the one at 23:59:30 on 10 March',
        stat_value($day, 'movement-items') === '2' && str_starts_with(stat_value($day, 'movement-weight'), '7.000'));
    check('the period line shows the exact Bahrain times', str_contains($day, '2026-03-11 00:00') && str_contains($day, '2026-03-11 23:59')
        && str_contains($day, 'Bahrain time'));
    check('warning: 1 item edited after registration (weight, karat or type may have changed)', preg_match('/id="movement-change-warning".*?<span class="num">1<\/span>.*?edited after registration/s', $day) === 1);
    check('warning: 1 item moved between branches (the branch shown is the current one)', preg_match('/<span class="num">1<\/span>\s*<span[^>]*data-en="of these items were moved/s', $day) === 1);

    $march = $get('period=custom&from=2026-03-01&to=2026-03-31');
    check('March: 5 items, 11.500 g, cost 205.000 BHD (a sold item still counts as registered)', stat_value($march, 'movement-items') === '5'
        && str_starts_with(stat_value($march, 'movement-weight'), '11.500') && str_starts_with(stat_value($march, 'movement-cost'), '205.000'));
    $timeline = table_rows($march, 'table-timeline');
    $per_day = array_combine(array_column($timeline, 0), array_column($timeline, 1));
    check('per day: 31 days; 10 Mar = 1, 11 Mar = 2, 20 Mar = 1, 25 Mar = 1, the rest 0', count($timeline) === 31
        && $per_day['2026-03-10'] === '1' && $per_day['2026-03-11'] === '2' && $per_day['2026-03-20'] === '1' && $per_day['2026-03-25'] === '1'
        && array_sum(array_map('intval', $per_day)) === 5);
    preg_match_all('/--column-percent: (\d+)/', $march, $percent);
    check('the chart has 31 columns; the busiest day (11 Mar) is the full height', count($percent[1]) === 31 && (int) $percent[1][10] === 100
        && (int) $percent[1][9] === 50 && (int) $percent[1][0] === 0);
    $branch = table_rows($march, 'table-movement-branch');
    check('by branch: A 3 items 9.000 g, B 2 items 2.500 g', array_slice($branch[0], 1, 2) === ['3', '9.000'] && array_slice($branch[1], 1, 2) === ['2', '2.500']);
    $karat = table_rows($march, 'table-movement-karat');
    check('by karat: 24K 1, 22K 1, 21K 1, 18K 2', array_column($karat, 1) === ['1', '1', '1', '2']);
    $type = table_rows($march, 'table-movement-type');
    check('by type, largest first: ring 3 items (8.500 g)', str_contains($type[0][0] ?? '', 'خاتم') && array_slice($type[0], 1, 2) === ['3', '8.500']);

    $months = $get('period=custom&from=2025-12-01&to=2026-03-31');
    $per_month = table_rows($months, 'table-timeline');
    check('a 4-month range is shown per month: Dec 1, Jan 0, Feb 0, Mar 5', array_column($per_month, 1) === ['1', '0', '0', '5']
        && str_contains($per_month[0][0], '2025'));

    $today = $get('period=today');
    check("today: only the item registered today", stat_value($today, 'movement-items') === '1' && str_starts_with(stat_value($today, 'movement-weight'), '1.500'));
    check('this week and this month: 1; this year: 6 (with the 5 from March 2026, not the one from December 2025)',
        stat_value($get('period=this_week'), 'movement-items') === '1' && stat_value($get('period=this_month'), 'movement-items') === '1'
        && stat_value($get('period=this_year'), 'movement-items') === '6');
    $last = $get('period=last_month');
    check('a period with no registrations says so (a true zero: registrations are recorded)', stat_value($last, 'movement-items') === '0'
        && str_contains($last, 'id="movement-empty"'));
    $invalid = $get('period=custom&from=2026-03-01');
    check('a custom range without an end date explains that "This month" is shown', str_contains($invalid, 'id="movement-custom-invalid"')
        && stat_value($invalid, 'movement-items') === '1');

    echo "\n4. Filters and shop isolation\n";
    check('karat 21 in March: 1 item', stat_value($get('period=custom&from=2026-03-01&to=2026-03-31&karat=21'), 'movement-items') === '1');
    check('branch B in March: 2 items', stat_value($get('period=custom&from=2026-03-01&to=2026-03-31&branch=' . $main['branches']['B']), 'movement-items') === '2');
    check("the shop's own type in March: 1 item", stat_value($get('period=custom&from=2026-03-01&to=2026-03-31&type=' . $data['custom_type']), 'movement-items') === '1');
    $foreign = $get('period=custom&from=2026-03-01&to=2026-03-31&branch=' . $other['branches']['X']);
    check("another shop's branch is ignored, and its 999 g item never appears", stat_value($foreign, 'movement-items') === '5'
        && !str_contains($foreign, '999.000') && !str_contains($foreign, 'Branch X'));
    $other_manager = signed_in($other, 'manager');
    $other_body = http_request($other_manager, 'GET', '/reports-movements.php?period=custom&from=2026-03-01&to=2026-03-31', null, false)['body'];
    check("the other shop's manager sees only their own registration", stat_value($other_body, 'movement-items') === '1' && !str_contains($other_body, 'Branch A ' . $main['suffix']));
}

function test_honesty(array $main): void
{
    echo "\n5. What the report does not claim\n";
    $manager = signed_in($main, 'manager');
    $body = http_request($manager, 'GET', '/reports-movements.php?period=custom&from=2026-03-01&to=2026-03-31', null, false)['body'];
    preg_match('/id="movement-not-available"(.*?)<\/section>/s', $body, $section);
    check('sales, transfers, returns, adjustments and balances are marked "Not available" with a reason',
        substr_count($section[1] ?? '', 'data-en="Not available"') === 5
        && str_contains($section[1], 'data-movement="sales"') && str_contains($section[1], 'data-movement="balances"'));
    check('registrations are marked "Available"', str_contains($section[1] ?? '', 'data-en="Available"'));
    check('no opening / closing balance figure is shown anywhere (only named in the "Not available" list)',
        substr_count($body, 'Opening and closing stock balances') === 1 && !str_contains($body, 'id="movement-opening"'));
    check('no "sold" or "transferred" number is shown as zero', !preg_match('/id="movement-(sold|transfers|returns)"/', $body));
    check('the report says it is not a stock balance for a past date', str_contains($body, 'It is not a stock balance for a past date'));
    $plain = http_request($manager, 'GET', '/reports-movements.php?period=custom&from=2026-03-25&to=2026-03-25', null, false)['body'];
    check('no change warning when no item in the period was edited or moved', stat_value($plain, 'movement-items') === '1'
        && !str_contains($plain, 'id="movement-change-warning"'));
}

function test_csv(array $main, array $other): void
{
    echo "\n6. CSV files, print and languages\n";
    $manager = signed_in($main, 'manager');
    $march = 'period=custom&from=2026-03-01&to=2026-03-31';

    $csv = download_csv($manager, 'section=timeline&' . $march);
    check('timeline CSV: named after the period, UTF-8 with BOM, 31 days + total', $csv['status'] === 200 && $csv['bom']
        && str_contains($csv['disposition'], 'musagh-registrations-timeline-2026-03-01_2026-03-31.csv') && count($csv['rows']) === 33
        && ($csv['rows'][11][1] ?? '') === '2' && end($csv['rows'])[1] === '5');
    $csv = download_csv($manager, 'section=branch&' . $march);
    check('branch CSV matches the page (A: 3, 9.000) with the cost column', array_slice($csv['rows'][1] ?? [], 1, 2) === ['3', '9.000']
        && in_array('التكلفة (د.ب)', $csv['rows'][0], true));
    $csv = download_csv($manager, 'section=items&' . $march);
    $codes = array_column(array_slice($csv['rows'], 1), 0);
    check('items CSV: the 5 items of March, oldest first, with Bahrain registration time', count($codes) === 5
        && ($csv['rows'][1][1] ?? '') === '2026-03-10 23:59' && ($csv['rows'][2][1] ?? '') === '2026-03-11 00:00');
    $flags = array_map(fn ($row) => $row[8] . '/' . $row[9], array_slice($csv['rows'], 1));
    check('items CSV says which items were edited or moved', in_array('نعم/لا', $flags, true) && in_array('لا/نعم', $flags, true));
    check("a description starting with '=' is written as text", in_array("'=cmd|calc", array_column($csv['rows'], 4), true));
    $english = signed_in($main, 'manager', 'musagh_lang=en');
    $csv = download_csv($english, 'section=karat&' . $march);
    check('English column titles when English is chosen', ($csv['rows'][0][0] ?? '') === 'Karat' && ($csv['rows'][0][1] ?? '') === 'Items registered');
    check('an unknown section is refused (404)', download_csv($manager, 'section=balances')['status'] === 404);
    $other_manager = signed_in($other, 'manager');
    $csv = download_csv($other_manager, 'section=items&' . $march);
    check("the other shop's CSV has only its own item", count($csv['rows']) === 2);

    $body = http_request($manager, 'GET', '/reports-movements.php?' . $march, null, false)['body'];
    check('print: button, print title, filters and buttons hidden on paper', str_contains($body, 'data-action="print-report"')
        && str_contains($body, 'class="report-print-title"') && str_contains($body, 'class="panel filter-bar report-filters no-print"'));
    check('Arabic by default (right-to-left)', str_contains($body, '<html lang="ar" dir="rtl">') && str_contains($body, '>حركة المخزون<'));
    $body = http_request($english, 'GET', '/reports-movements.php?period=custom&from=2025-12-01&to=2026-03-31', null, false)['body'];
    check('English (left-to-right), month names in both languages', str_contains($body, '<html lang="en" dir="ltr">')
        && str_contains($body, 'data-ar="ديسمبر 2025" data-en="Dec 2025"'));
}

/* ---------- Run ---------- */

$database = get_database_connection();
$real_counts = fn () => $database->query(
    "SELECT (SELECT COUNT(*) FROM shops WHERE cr_number NOT LIKE 'TEST-%') || '/' ||
            (SELECT COUNT(*) FROM accounts WHERE email NOT LIKE '%" . TEST_EMAIL_DOMAIN . "') || '/' ||
            (SELECT COUNT(*) FROM items WHERE code NOT LIKE 'TMV-%') || '/' || (SELECT COUNT(*) FROM transfers) || '/' ||
            (SELECT COUNT(*) FROM item_types) || '/' || (SELECT COUNT(*) FROM branches)"
)->fetchColumn();
$before = $real_counts();

test_periods();
try {
    $main = create_shop($database, 'MAIN', $suffix, ['A', 'B']);
    $other = create_shop($database, 'OTHER', $suffix, ['X']);
    $custom = insert_row($database, 'INSERT INTO item_types (shop_id, name_ar, name_en, name_ar_key, name_en_key, created_by) VALUES (:s, :ar, :en, :k, :k, :by)',
        ['s' => $main['id'], 'ar' => 'خلخال ' . $suffix, 'en' => 'Anklet ' . $suffix, 'k' => 'mv' . $suffix, 'by' => $main['accounts']['manager']]);

    $a = add_item($database, $main, 'A', 'ring', 21, 5000, 50000, '2026-03-11 00:00:30+03');
    $b = add_item($database, $main, 'B', 'custom_' . $custom, 18, 2000, 20000, '2026-03-10 21:30:00+00');   // = 11 March 00:30 Bahrain
    add_item($database, $main, 'A', 'ring', 22, 3000, 30000, '2026-03-10 23:59:30+03');
    add_item($database, $main, 'A', 'bracelet', 24, 1000, 100000, '2026-03-25 12:00:00+03', 'sold');
    add_item($database, $main, 'B', 'ring', 18, 500, 5000, '2026-03-20 10:00:00+03', 'available', '=cmd|calc');
    add_item($database, $main, 'B', 'ring', 21, 4000, 40000, '2025-12-31 23:59:00+03');
    add_item($database, $main, 'A', 'necklace', 21, 1500, 15000, null);   // Registered now
    add_item($database, $other, 'X', 'ring', 21, 999000, 9990000, '2026-03-11 12:00:00+03');

    $database->prepare('UPDATE items SET updated_at = now() WHERE id = :id')->execute(['id' => $b]);   // Edited after registration (test item)
    insert_row($database, 'INSERT INTO transfers (shop_id, item_id, from_branch_id, to_branch_id, dispatched_by) VALUES (:s, :i, :f, :t, :by)',
        ['s' => $main['id'], 'i' => $a, 'f' => $main['branches']['A'], 't' => $main['branches']['B'], 'by' => $main['accounts']['manager']]);

    test_access($main);
    test_registrations($main, $other, ['custom_type' => 'custom_' . $custom]);
    test_honesty($main);
    test_csv($main, $other);
} finally {
    delete_test_data($database, $suffix);
}

echo "\nCleanup\n";
check('all test shops, items, transfers and types were removed',
    (int) $database->query("SELECT COUNT(*) FROM shops WHERE cr_number LIKE 'TEST-%-{$suffix}'")->fetchColumn() === 0
    && (int) $database->query("SELECT COUNT(*) FROM items WHERE code LIKE 'TMV-{$suffix}-%'")->fetchColumn() === 0);
check('real shops, accounts, items, transfers, item types and branches are untouched', $real_counts() === $before);

print_summary_and_exit();
