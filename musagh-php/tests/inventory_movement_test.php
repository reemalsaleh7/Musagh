<?php
/*
 * Inventory movements report (reports-movements.php) and its CSV files.
 *
 * 1. Start the app:  musagh-php\scripts\start-app.cmd
 * 2. Run:            C:\xampp\php\php.exe musagh-php/tests/inventory_movement_test.php
 *
 * Checks the periods (Bahrain time, week from Sunday), registrations per period / day / month,
 * the breakdown by branch, karat and type, the warnings for edited or moved items, all recorded
 * movements (sales, transfers dispatched / received / returned to source, refunds back in stock or
 * to inspection) without double counting, that releases after inspection, adjustments and balances
 * are shown as "Not available" (never as zero), permissions, shop isolation, CSV files and languages.
 * Needs a gold rate in the database (sale lines refer to one).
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
        $database->exec("DELETE FROM return_requests WHERE shop_id IN ({$shops})");
        $database->exec("DELETE FROM sale_lines WHERE sale_id IN (SELECT id FROM sales WHERE shop_id IN ({$shops}))");
        $database->exec("DELETE FROM sales WHERE shop_id IN ({$shops})");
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
    check('the chosen branch is saved: the next visit without ?branch= still shows branch B (2 items)',
        stat_value($get('period=custom&from=2026-03-01&to=2026-03-31'), 'movement-items') === '2');
    check('branch=all brings back every branch (5 items)', stat_value($get('period=custom&from=2026-03-01&to=2026-03-31&branch=all'), 'movement-items') === '5');
    check("the shop's own type in March: 1 item", stat_value($get('period=custom&from=2026-03-01&to=2026-03-31&branch=all&type=' . $data['custom_type']), 'movement-items') === '1');
    // A foreign ?branch= is ignored and the saved choice (all branches, chosen just above) stays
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
    check('releases after inspection, adjustments and balances are marked "Not available" with a reason',
        substr_count($section[1] ?? '', 'data-en="Not available"') === 3
        && str_contains($section[1], 'data-movement="inspection_release"') && str_contains($section[1], 'data-movement="balances"'));
    check('registrations, sales, transfers and refunds are marked "Available"', substr_count($section[1] ?? '', 'data-en="Available"') === 4
        && str_contains($section[1], 'data-movement="sales"') && str_contains($section[1], 'data-movement="transfers"')
        && str_contains($section[1], 'data-movement="returns"'));
    check('the old "added once the module records" notes are gone', !str_contains($body, 'Added once the sales module')
        && !str_contains($body, 'Added once the transfers module') && !str_contains($body, 'Added once the returns module'));
    check('no opening / closing balance figure is shown anywhere (only named in the "Not available" list)',
        substr_count($body, 'Opening and closing stock balances') === 1 && !str_contains($body, 'id="movement-opening"'));
    check('no stock adjustment or release number is shown', !preg_match('/data-kind="(adjust|release)/', $body));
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

/* ---------- 7. All recorded movements ---------- */

function add_sale_with_lines(PDO $database, array $shop, string $branch, string $at, array $lines, int $rate_id): array
{
    static $number = 0;
    $number++;
    $invoice = 'TMV-INV-' . $shop['suffix'] . '-' . $number;
    $total = array_sum(array_map(fn ($line) => 10000, $lines));
    $sale_id = insert_row($database,
        "INSERT INTO sales (invoice_no, shop_id, branch_id, account_id, payment_method, idempotency_key,
                            gold_fils, making_fils, fees_fils, subtotal_fils, discount_fils, vat_fils, total_fils,
                            tax_enabled, tax_rate_bp, tax_base, shop_name_ar, shop_name_en, shop_cr_number, shop_address_ar, shop_address_en,
                            shop_phone, shop_email, branch_name_ar, branch_name_en, branch_address_ar, branch_address_en, branch_phone,
                            seller_name_ar, seller_name_en, created_at)
         VALUES (:invoice, :shop, :branch, :account, 'cash', :key, :total, 0, 0, :total, 0, 0, :total,
                 't', 1000, 'value_add', 'محل', 'Shop', 'TEST', '', '', '', '', 'فرع', 'Branch', '', '', '', 'بائع', 'Seller', CAST(:at AS timestamptz))",
        ['invoice' => $invoice, 'shop' => $shop['id'], 'branch' => $shop['branches'][$branch], 'account' => $shop['accounts']['manager'],
         'key' => 'test-' . $invoice, 'total' => $total, 'at' => $at]);
    $line_ids = [];
    foreach ($lines as [$item_id, $type, $karat, $weight]) {
        $line_ids[$item_id] = insert_row($database,
            "INSERT INTO sale_lines (sale_id, item_id, item_code, item_type, description_ar, description_en, karat, weight_mg, gold_rate_id,
                                     rate_source, rate_fetched_at, karat_rate_fils, rate_derived, making_basis, making_value, gold_fils,
                                     making_fils, fees_fils, subtotal_fils, discount_fils, taxable_fils, vat_fils, total_fils, cost_fils)
             VALUES (:sale, :item, 'TMV', :type, '', '', :karat, :weight, :rate, 'test', now(), 40000, 't', 'per_gram', 0, 10000,
                     0, 0, 10000, 0, 0, 0, 10000, 1)",
            ['sale' => $sale_id, 'item' => $item_id, 'type' => $type, 'karat' => $karat, 'weight' => $weight, 'rate' => $rate_id]);
    }
    return ['id' => $sale_id, 'lines' => $line_ids];
}

function add_return(PDO $database, array $shop, string $branch, array $sale, int $item_id, string $status, ?string $refunded_at, ?bool $restocked): void
{
    insert_row($database,
        "INSERT INTO return_requests (shop_id, branch_id, sale_id, sale_line_id, item_id, reason, paid_fils, status, requested_by,
                                      refund_fils, refund_method, refunded_by, refunded_at, restocked, item_condition)
         VALUES (:shop, :branch, :sale, :line, :item, 'test', 10000, :status, :by, :refund, :method, :refunded_by,
                 CAST(:at AS timestamptz), CAST(:restocked AS boolean), :condition)",
        ['shop' => $shop['id'], 'branch' => $shop['branches'][$branch], 'sale' => $sale['id'], 'line' => $sale['lines'][$item_id],
         'item' => $item_id, 'status' => $status, 'by' => $shop['accounts']['manager'],
         'refund' => $refunded_at === null ? null : 10000, 'method' => $refunded_at === null ? null : 'cash',
         'refunded_by' => $refunded_at === null ? null : $shop['accounts']['manager'], 'at' => $refunded_at,
         'restocked' => $restocked === null ? null : ($restocked ? 't' : 'f'),
         'condition' => $restocked === null ? null : ($restocked ? 'good' : 'needs_inspection')]);
}

function add_transfer(PDO $database, array $shop, int $item_id, string $from, string $to, string $dispatched_at, array $extra = []): void
{
    $columns = ['shop_id', 'item_id', 'from_branch_id', 'to_branch_id', 'dispatched_by', 'dispatched_at'];
    $values = ['s' => $shop['id'], 'i' => $item_id, 'f' => $shop['branches'][$from], 't' => $shop['branches'][$to],
               'by' => $shop['accounts']['manager'], 'd' => $dispatched_at];
    $placeholders = [':s', ':i', ':f', ':t', ':by', 'CAST(:d AS timestamptz)'];
    foreach ($extra as $column => $value) {
        $columns[] = $column;
        $values[$column] = $value;
        $placeholders[] = str_ends_with($column, '_at') ? "CAST(:{$column} AS timestamptz)" : ":{$column}";
        if (in_array($column, ['received_by', 'resolved_by', 'issue_reported_by'], true)) {
            $values[$column] = $shop['accounts']['manager'];
        }
    }
    insert_row($database, 'INSERT INTO transfers (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')', $values);
}

/** May 2026 movements of items registered in June 2025 (so the registration checks above are unchanged). */
function add_movement_fixtures(PDO $database, array $main, array $other, int $rate_id): void
{
    $old = '2025-06-01 10:00:00+03';
    $p1 = add_item($database, $main, 'A', 'ring', 21, 2000, 20000, $old, 'available');
    $p2 = add_item($database, $main, 'A', 'bracelet', 22, 3000, 30000, $old, 'pending_inspection');
    $p3 = add_item($database, $main, 'A', 'ring', 18, 1000, 10000, $old, 'sold');
    $p4 = add_item($database, $main, 'A', 'necklace', 24, 4000, 40000, $old);
    $p5 = add_item($database, $main, 'B', 'ring', 21, 1500, 15000, $old);
    $p6 = add_item($database, $main, 'A', 'ring', 22, 2500, 25000, $old);
    $p7 = add_item($database, $main, 'B', 'ring', 21, 500, 5000, $old);

    // Sales in A: p1 + p2 on 5 May, p3 on 10 May. Refunds: p1 back in stock (6 May), p2 to inspection (7 May); p3 only approved.
    $sale = add_sale_with_lines($database, $main, 'A', '2026-05-05 10:00:00+03', [[$p1, 'ring', 21, 2000], [$p2, 'bracelet', 22, 3000]], $rate_id);
    $second = add_sale_with_lines($database, $main, 'A', '2026-05-10 10:00:00+03', [[$p3, 'ring', 18, 1000]], $rate_id);
    add_return($database, $main, 'A', $sale, $p1, 'refunded', '2026-05-06 10:00:00+03', true);
    add_return($database, $main, 'A', $sale, $p2, 'refunded', '2026-05-07 10:00:00+03', false);
    add_return($database, $main, 'A', $second, $p3, 'approved', null, null);

    // Transfers: p4 B->A received; p5 A->B issue resolved as received; p6 A->B returned to source;
    // p7 dispatched 30 April 23:30 and received 1 May 00:10 (Bahrain): only the receipt is in May.
    add_transfer($database, $main, $p4, 'B', 'A', '2026-05-12 09:00:00+03', ['status' => 'received', 'received_by' => 0, 'received_at' => '2026-05-13 09:00:00+03']);
    add_transfer($database, $main, $p5, 'A', 'B', '2026-05-14 09:00:00+03', ['status' => 'resolved', 'issue_reported_by' => 0, 'issue_reported_at' => '2026-05-14 12:00:00+03',
        'issue_reason' => 'test', 'resolution_outcome' => 'received', 'resolved_by' => 0, 'resolved_at' => '2026-05-15 09:00:00+03']);
    add_transfer($database, $main, $p6, 'A', 'B', '2026-05-16 09:00:00+03', ['status' => 'resolved', 'issue_reported_by' => 0, 'issue_reported_at' => '2026-05-16 12:00:00+03',
        'issue_reason' => 'test', 'resolution_outcome' => 'returned_to_source', 'resolved_by' => 0, 'resolved_at' => '2026-05-17 09:00:00+03']);
    add_transfer($database, $main, $p7, 'B', 'A', '2026-04-30 23:30:00+03', ['status' => 'received', 'received_by' => 0, 'received_at' => '2026-05-01 00:10:00+03']);

    // The other shop: a 999 g sale in May
    $x = add_item($database, $other, 'X', 'ring', 21, 999000, 1, $old, 'sold');
    add_sale_with_lines($database, $other, 'X', '2026-05-05 11:00:00+03', [[$x, 'ring', 21, 999000]], $rate_id);
}

/** kind => [count, weight] from the "All recorded movements" table. */
function movement_kinds(string $body): array
{
    preg_match_all('/<tr data-kind="([a-z_]+)">(.*?)<\/tr>/s', $body, $rows, PREG_SET_ORDER);
    $result = [];
    foreach ($rows as [, $kind, $html]) {
        preg_match_all('/<td[^>]*>(.*?)<\/td>/s', $html, $cells);
        $result[$kind] = [trim(strip_tags($cells[1][0] ?? '')), trim(strip_tags($cells[1][1] ?? ''))];
    }
    return $result;
}

function test_all_movements(array $main, array $other, array $data): void
{
    echo "\n7. All recorded movements (sales, transfers, refunds)\n";
    $manager = signed_in($main, 'manager', 'musagh_lang=en');
    $get = fn (string $query) => http_request($manager, 'GET', '/reports-movements.php?' . $query, null, false)['body'];
    $may = 'period=custom&from=2026-05-01&to=2026-05-31';

    $body = $get($may);
    $kinds = movement_kinds($body);
    check('May: no registrations (the items were registered in June 2025)', ($kinds['registered'] ?? []) === ['0', '0.000']);
    check('May: 3 items sold, 6.000 g (weights saved on the invoice lines)', ($kinds['sold'] ?? []) === ['3', '6.000']);
    check('May: 3 transfers dispatched, 8.000 g (the one dispatched on 30 April is not counted)', ($kinds['dispatched'] ?? []) === ['3', '8.000']);
    check('May: 3 received, 6.000 g (normal receipt, issue resolved as received, and the 1 May receipt)', ($kinds['received'] ?? []) === ['3', '6.000']);
    check('May: 1 transfer returned to source, 2.500 g', ($kinds['transfer_returned'] ?? []) === ['1', '2.500']);
    check('May: 2 refunds completed, 5.000 g (the approved, unrefunded return is not counted)', ($kinds['refunded'] ?? []) === ['2', '5.000']);
    check('refunds split (not added): 1 back in stock, 1 to inspection',
        preg_match('/id="movement-refund-split">\s*<span class="num">1<\/span>.*?<span class="num">1<\/span>/s', $body) === 1);
    check('the registrations-in-detail section still shows 0 for May', stat_value($body, 'movement-items') === '0');
    check("the other shop's 999 g sale never appears", !str_contains($body, '999.000'));
    check('each kind says which time, branch and values it uses', str_contains($body, 'Invoice time · selling branch · values saved on the invoice')
        && str_contains($body, 'Receipt time (or issue resolved as received)'));

    $branch = table_rows($body, 'table-movements-branch');
    $by_name = [];
    foreach ($branch as $row) {
        $by_name[str_contains($row[0], 'Branch A') ? 'A' : 'B'] = array_map(fn ($cell) => explode(' ', $cell)[0], array_slice($row, 1));
    }
    // columns: registered, sold, dispatched, received, transfer_returned, refunded
    check('by branch, A: sold 3, dispatched 2, received 2, returned to source 1, refunds 2', ($by_name['A'] ?? []) === ['0', '3', '2', '2', '1', '2']);
    check('by branch, B: dispatched 1, received 1 (the branch where each movement happened)', ($by_name['B'] ?? []) === ['0', '0', '1', '1', '0', '0']);
    $timeline = table_rows($body, 'table-movements-timeline');
    check('per day: 31 days; sold on 5 May = 2 and 10 May = 1; received on 1 May = 1', count($timeline) === 31
        && explode(' ', $timeline[4][2])[0] === '2' && explode(' ', $timeline[9][2])[0] === '1' && explode(' ', $timeline[0][4])[0] === '1'
        && array_sum(array_map(fn ($row) => (int) explode(' ', $row[2])[0], $timeline)) === 3);

    echo "\n8. Movement filters, isolation and CSV\n";
    $kinds = movement_kinds($get($may . '&karat=21'));
    check('karat 21: sold 1, dispatched 1, received 2, refunds 1', ($kinds['sold'][0] ?? '') === '1' && ($kinds['dispatched'][0] ?? '') === '1'
        && ($kinds['received'][0] ?? '') === '2' && ($kinds['refunded'][0] ?? '') === '1' && ($kinds['transfer_returned'][0] ?? '') === '0');
    $kinds = movement_kinds($get($may . '&type=bracelet'));
    check('type bracelet: sold 1 and refunded 1 only', ($kinds['sold'][0] ?? '') === '1' && ($kinds['refunded'][0] ?? '') === '1'
        && ($kinds['dispatched'][0] ?? '') === '0' && ($kinds['received'][0] ?? '') === '0');
    $kinds = movement_kinds($get($may . '&branch=' . $main['branches']['B']));
    check('branch B: dispatched 1, received 1, nothing sold', ($kinds['dispatched'][0] ?? '') === '1' && ($kinds['received'][0] ?? '') === '1'
        && ($kinds['sold'][0] ?? '') === '0');
    $get($may . '&branch=all');   // every branch first: the foreign ?branch= below is ignored and this choice stays
    $kinds = movement_kinds($get($may . '&branch=' . $other['branches']['X']));
    check("another shop's branch is ignored (all of this shop's branches)", ($kinds['sold'][0] ?? '') === '3' && ($kinds['received'][0] ?? '') === '3');
    $other_manager = signed_in($other, 'manager', 'musagh_lang=en');
    $kinds = movement_kinds(http_request($other_manager, 'GET', '/reports-movements.php?' . $may, null, false)['body']);
    check("the other shop's manager sees only their own sale", ($kinds['sold'] ?? []) === ['1', '999.000'] && ($kinds['received'][0] ?? '') === '0');
    $april = movement_kinds($get('period=custom&from=2026-04-01&to=2026-04-30&branch=all'));
    check('April: only the 30 April dispatch (its receipt is in May)', ($april['dispatched'][0] ?? '') === '1' && ($april['received'][0] ?? '') === '0');

    $csv = download_csv($manager, 'section=events&branch=all&' . $may);
    check('events CSV: 12 movements in May (3 sold + 3 dispatched + 3 received + 1 returned + 2 refunds), oldest first',
        $csv['status'] === 200 && str_contains($csv['disposition'], 'musagh-movements-events-2026-05-01_2026-05-31.csv')
        && count($csv['rows']) === 13 && ($csv['rows'][1][0] ?? '') === '2026-05-01 00:10' && ($csv['rows'][1][1] ?? '') === 'Transfers received');
    check('events CSV says what happened after each refund', in_array('Back in stock', array_column($csv['rows'], 7), true)
        && in_array('To inspection', array_column($csv['rows'], 7), true));
    $csv = download_csv($manager, 'section=movements&branch=all&' . $may);
    check('movements CSV matches the page (sold 3, 6.000 g; refunds 2 with 1 / 1)', ($csv['rows'][2] ?? []) === ['Sold', '3', '6.000', '', '']
        && ($csv['rows'][6] ?? []) === ['Refunds completed', '2', '5.000', '1', '1']);
    $csv = download_csv($other_manager, 'section=events&' . $may);
    check("the other shop's events CSV has only its own sale", count($csv['rows']) === 2);
    $arabic_manager = signed_in($main, 'manager');
    $arabic = http_request($arabic_manager, 'GET', '/reports-movements.php?' . $may, null, false)['body'];
    check('Arabic labels are present', str_contains($arabic, 'data-ar="مبيعات" data-en="Sold"') && str_contains($arabic, 'data-ar="استردادات مكتملة"'));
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

    $rate_id = (int) $database->query('SELECT id FROM gold_rates ORDER BY fetched_at DESC LIMIT 1')->fetchColumn();
    if ($rate_id === 0) {
        check('a gold rate exists for the movement fixtures (sale lines need one)', false);
    } else {
        add_movement_fixtures($database, $main, $other, $rate_id);
        test_all_movements($main, $other, []);
    }
} finally {
    delete_test_data($database, $suffix);
}

echo "\nCleanup\n";
check('all test shops, items, transfers and types were removed',
    (int) $database->query("SELECT COUNT(*) FROM shops WHERE cr_number LIKE 'TEST-%-{$suffix}'")->fetchColumn() === 0
    && (int) $database->query("SELECT COUNT(*) FROM items WHERE code LIKE 'TMV-{$suffix}-%'")->fetchColumn() === 0);
check('real shops, accounts, items, transfers, item types and branches are untouched', $real_counts() === $before);

print_summary_and_exit();
