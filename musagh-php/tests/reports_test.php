<?php
/*
 * Shop manager phase 2A: inventory reports (reports.php) and their CSV files (reports-export.php).
 *
 * 1. Start the app:  musagh-php\scripts\start-app.cmd
 * 2. Run:            C:\xampp\php\php.exe musagh-php/tests/reports_test.php
 *
 * Checks every number (by branch, karat, item type, stock age, oldest items, gold value, cost),
 * the filters, permissions, shop isolation, CSV files (Arabic, Excel, formula safety), print,
 * languages, and that the dashboard and activity log still work.
 *
 * Test data only: shops TEST-..., emails @musagh-test.invalid, item codes TRP-.... Deleted at the
 * end (also when a check fails). No gold rate is created.
 */

require_once __DIR__ . '/test_helpers.php';
require_once __DIR__ . '/../src/database.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/inventory_reports.php';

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
    foreach ($branches as $key => $active) {
        $shop['branches'][$key] = insert_row($database, 'INSERT INTO branches (shop_id, name_ar, name_en, is_active) VALUES (:s, :ar, :en, :a)',
            ['s' => $shop['id'], 'ar' => 'فرع ' . $key . ' ' . $suffix, 'en' => 'Branch ' . $key . ' ' . $suffix, 'a' => $active ? 't' : 'f']);
    }
    $people = ['manager' => ['manager', null]];
    if (isset($shop['branches']['A'])) {
        $people['seller'] = ['branch', $shop['branches']['A']];
    }
    foreach ($people as $key => [$role, $branch_id]) {
        $shop['emails'][$key] = $key . '-' . $label . '-' . $suffix . TEST_EMAIL_DOMAIN;
        $shop['accounts'][$key] = insert_row($database,
            "INSERT INTO accounts (role, shop_id, branch_id, display_name_ar, display_name_en, email, password_hash, status, can_sell, can_register_inventory)
             VALUES (:r, :s, :b, :n, :n, :e, :h, 'active', 't', 't')",
            ['r' => $role, 's' => $shop['id'], 'b' => $branch_id, 'n' => $key, 'e' => $shop['emails'][$key], 'h' => $hash]);
    }
    return $shop;
}

/** An item registered $days_ago days ago. */
function add_item(PDO $database, array $shop, string $branch, string $type, int $karat, int $weight_mg, int $cost_fils,
                  string $status, int $days_ago, string $description = ''): int
{
    static $number = 0;
    $number++;
    return insert_row($database,
        "INSERT INTO items (code, shop_id, branch_id, item_type, description_ar, description_en, karat, weight_mg, cost_fils,
                            making_basis, making_value, status, created_by, created_at)
         VALUES (:code, :shop, :branch, :type, :d, :d, :karat, :weight, :cost, 'per_gram', 2000, :status, :by,
                 now() - make_interval(days => :days))",
        ['code' => 'TRP-' . $shop['suffix'] . '-' . $number, 'shop' => $shop['id'], 'branch' => $shop['branches'][$branch], 'type' => $type,
         'd' => $description, 'karat' => $karat, 'weight' => $weight_mg, 'cost' => $cost_fils, 'status' => $status,
         'by' => $shop['accounts']['manager'], 'days' => $days_ago]);
}

function delete_test_data(PDO $database, string $suffix): void
{
    $shop_ids = $database->query("SELECT id FROM shops WHERE cr_number LIKE 'TEST-%-{$suffix}'")->fetchAll(PDO::FETCH_COLUMN);
    if ($shop_ids !== []) {
        $shops = implode(',', array_map('intval', $shop_ids));
        foreach (['activity_log', 'items', 'item_types'] as $table) {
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

/* ---------- Reading the page ---------- */

function stat_value(string $body, string $id): string
{
    preg_match('/id="' . $id . '".*?class="stat-card-value num">(.*?)<\/div>/s', $body, $m);
    return trim(preg_replace('/\s+/', ' ', strip_tags($m[1] ?? 'MISSING')));
}

function stat_hint(string $body, string $id): string
{
    preg_match('/id="' . $id . '".*?class="stat-card-hint[^"]*">(.*?)<\/div>/s', $body, $m);
    return trim(preg_replace('/\s+/', ' ', strip_tags($m[1] ?? 'MISSING')));
}

/** Table rows as lists of cell texts (header row excluded). */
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

/** Bar widths of a chart, in order. */
function bar_percents(string $body, string $id): array
{
    preg_match('/<figure class="bar-chart" id="' . $id . '">(.*?)<\/figure>/s', $body, $m);
    preg_match_all('/--bar-percent: (\d+)/', $m[1] ?? '', $p);
    return array_map('intval', $p[1]);
}

/** Downloads a CSV and parses it. Returns ['status', 'type', 'disposition', 'bom', 'rows']. */
function download_csv(array &$browser, string $query): array
{
    $curl = curl_init(BASE_URL . '/reports-export.php?' . $query);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_COOKIEFILE => $browser['cookie_file'], CURLOPT_COOKIEJAR => $browser['cookie_file']]);
    if ($browser['extra_cookie'] !== '') {
        curl_setopt($curl, CURLOPT_COOKIE, $browser['extra_cookie']);
    }
    $response = (string) curl_exec($curl);
    $size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $result = ['status' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'type' => (string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE)];
    curl_close($curl);
    $headers = substr($response, 0, $size);
    $body = substr($response, $size);
    preg_match('/^Content-Disposition:\s*(.+)$/mi', $headers, $d);
    $result['disposition'] = trim($d[1] ?? '');
    $result['location'] = preg_match('/^Location:\s*(\S+)/mi', $headers, $l) ? $l[1] : null;
    $result['bom'] = str_starts_with($body, "\xEF\xBB\xBF");
    $result['crlf'] = str_contains($body, "\r\n");
    $lines = preg_split('/\r\n/', rtrim(substr($body, $result['bom'] ? 3 : 0), "\r\n"));
    $result['rows'] = $lines === [''] ? [] : array_map(fn ($line) => str_getcsv($line, ',', '"', ''), $lines);
    return $result;
}

/* ---------- Tests ---------- */

function test_access(array $main, array $other): void
{
    echo "\nPermissions and menu\n";
    $visitor = new_browser();
    $response = http_request($visitor, 'GET', '/reports.php', null, false);
    check('visitors are sent to sign in', $response['status'] === 302 && $response['location'] === '/index.php');
    check('visitors cannot download a CSV (sent to sign in)', download_csv($visitor, 'section=branch')['location'] === '/index.php');
    $seller = signed_in($main, 'seller');
    check('a branch account cannot open the reports (403)', http_request($seller, 'GET', '/reports.php', null, false)['status'] === 403);
    check('a branch account cannot download a CSV (403)', download_csv($seller, 'section=branch')['status'] === 403);
    check('the branch menu has no Reports item', !str_contains(http_request($seller, 'GET', '/inventory.php', null, false)['body'], 'href="/reports.php"'));
    check('only active shop managers have the reports capability', account_can(['role' => 'manager', 'status' => 'active', 'shop_id' => $main['id']], 'reports')
        && !account_can(['role' => 'admin', 'status' => 'active'], 'reports') && !account_can(['role' => 'manager', 'status' => 'disabled'], 'reports'));

    $manager = signed_in($main, 'manager');
    $page = http_request($manager, 'GET', '/reports.php', null, false);
    check('the manager opens Reports (200), marked in the menu', $page['status'] === 200
        && str_contains($page['body'], 'href="/reports.php" class="sidebar-link is-current"'));
    // Insights is its own page: it now hosts the MUSAGH assistant (it replaced the old "being migrated" placeholder)
    check('Insights is still a separate page (the assistant)', str_contains($page['body'], 'href="/insights.php"')
        && str_contains(http_request($manager, 'GET', '/insights.php', null, false)['body'], 'id="assistant-scroll"'));
    $dashboard = http_request($manager, 'GET', '/overview.php', null, false);
    // Menu item + the "Stock by karat" panel (the quick-action duplicates of menu items were removed)
    check('the dashboard still works and links to the reports', $dashboard['status'] === 200 && substr_count($dashboard['body'], 'href="/reports.php"') >= 2);
    check('the activity log still works', http_request($manager, 'GET', '/activity.php', null, false)['status'] === 200);
}

function test_default_report(array $main, array $other, array $data): void
{
    echo "\nDefault report: all unsold stock\n";
    $manager = signed_in($main, 'manager');
    $body = http_request($manager, 'GET', '/reports.php', null, false)['body'];

    check('items = 6 (the sold item is not counted)', stat_value($body, 'report-items') === '6');
    check('status split: 4 available, 1 in transit, 1 awaiting inspection', preg_match('/^4 .+ · 1 .+ · 1 /u', stat_hint($body, 'report-items')) === 1);
    check('total weight = 28.750 g', str_starts_with(stat_value($body, 'report-weight'), '28.750'));
    check('inventory cost = 340.000 BHD', str_starts_with(stat_value($body, 'report-cost'), '340.000'));
    check('average age = 133 days, oldest item 400 days', str_starts_with(stat_value($body, 'report-age'), '133') && str_contains(stat_hint($body, 'report-age'), '400'));

    $rate = get_latest_gold_rate();
    if ($rate === null) {
        check('without a gold rate the value shows "—"', stat_value($body, 'report-value') === '—');
    } else {
        $r = (int) $rate['price_per_unit_fils'];
        $value = round_div(2000 * $r, 1000) + round_div(3000 * karat_rate_from_24k($r, 22), 1000)
            + round_div(17250 * karat_rate_from_24k($r, 21), 1000) + round_div(6500 * karat_rate_from_24k($r, 18), 1000);
        check('estimated gold value = weight x (24K x karat / 24) = ' . format_fils_as_bhd_display($value) . ' BHD (shown with a thousands separator)',
            shown_amount_equals(stat_value($body, 'report-value'), $value));
    }

    $branch = table_rows($body, 'table-branch');
    check('branch A: 3 items, 17.500 g, 60.9%, cost 230.000, 3 available', ($branch[0][0] ?? '') === 'فرع A ' . $main['suffix']
        && array_slice($branch[0], 1, 4) === ['3', '17.500', '60.9%', '230.000'] && array_slice($branch[0], -3) === ['3', '0', '0']);
    check('branch B: 3 items, 11.250 g, cost 110.000, 1 available / 1 in transit / 1 awaiting inspection',
        array_slice($branch[1], 1, 4) === ['3', '11.250', '39.1%', '110.000'] && array_slice($branch[1], -3) === ['1', '1', '1']);
    check('the inactive branch C is listed with 0 items and marked inactive', str_starts_with($branch[2][0] ?? '', 'فرع C') && str_contains($branch[2][0], 'موقوف')
        && $branch[2][1] === '0');
    check('the total row adds up (6 items, 28.750 g, 340.000)', array_slice($branch[3] ?? [], 1, 4) === ['6', '28.750', '100%', '340.000']);
    check('the branch chart: A is the longest bar, B 64%, C empty', bar_percents($body, 'chart-branch') === [100, 64, 0]);

    $karat = table_rows($body, 'table-karat');
    check('karats in order 24, 22, 21, 18 with their weights', array_column($karat, 0) === ['24K', '22K', '21K', '18K']
        && array_column($karat, 2) === ['2.000', '3.000', '17.250', '6.500'] && array_column($karat, 1) === ['1', '1', '2', '2']);
    check('the karat chart is scaled to the heaviest karat (21K)', bar_percents($body, 'chart-karat') === [12, 17, 100, 38]);

    $types = table_rows($body, 'table-type');
    check('item types, largest first: ring (3 items, 13.000 g) first', str_contains($types[0][0] ?? '', 'خاتم') && array_slice($types[0], 1, 2) === ['3', '13.000']);
    check("the shop's own type is listed with its name", str_contains(implode('|', array_column($types, 0)), 'خلخال ' . $main['suffix']));
    check('4 types in total, every item counted once', count($types) === 4 && array_sum(array_column($types, 1)) === 6);

    $age = table_rows($body, 'table-age');
    check('stock age bands: 2 / 1 / 1 / 1 / 1 items', array_column($age, 1) === ['2', '1', '1', '1', '1']);
    check('the age chart keeps the natural order (not sorted)', bar_percents($body, 'chart-age') === [100, 50, 50, 50, 50]);

    $oldest = table_rows($body, 'table-oldest');
    check('oldest unsold items: 6 rows, oldest first (400, 200, 120, 60, 11, 5 days)', array_column($oldest, 8) === ['400', '200', '120', '60', '11', '5']);
    check('the sold item (500 days) is not in the oldest list', !str_contains($body, $data['sold_code']));
    check('oldest items link to the item page', str_contains($body, 'href="/item.php?id=' . $data['oldest_id'] . '"'));

    echo "\nShop isolation\n";
    check("nothing from the other shop appears (its 999 g item, branch or type)", !str_contains($body, 'Branch X ' . $other['suffix'])
        && !str_contains($body, '999.000') && !str_contains($body, 'OTHER-TYPE') && !str_contains($body, $data['other_code']));
    $foreign = http_request($manager, 'GET', '/reports.php?branch=' . $other['branches']['X'] . '&type=' . $data['other_type'], null, false)['body'];
    check("another shop's branch and type in the link are ignored", stat_value($foreign, 'report-items') === '6' && !str_contains($foreign, 'Branch X'));
    $other_manager = signed_in($other, 'manager');
    $other_body = http_request($other_manager, 'GET', '/reports.php', null, false)['body'];
    check("the other shop's manager sees only their own item", stat_value($other_body, 'report-items') === '1'
        && !str_contains($other_body, 'Branch A ' . $main['suffix']) && !str_contains($other_body, 'خلخال ' . $main['suffix']));
}

function test_filters(array $main, array $data): void
{
    echo "\nFilters\n";
    $manager = signed_in($main, 'manager');
    $get = fn (string $query) => http_request($manager, 'GET', '/reports.php?' . $query, null, false)['body'];

    $body = $get('branch=' . $main['branches']['A']);
    check('branch A: 3 items, 17.500 g, only branch A in the table', stat_value($body, 'report-items') === '3'
        && str_starts_with(stat_value($body, 'report-weight'), '17.500') && count(table_rows($body, 'table-branch')) === 2);
    // The branch choice is saved (top-bar scope): a later visit without ?branch= stays on branch A until "all" is chosen
    $body = $get('');
    check('the chosen branch is saved: the next visit without ?branch= still shows branch A only', stat_value($body, 'report-items') === '3'
        && count(table_rows($body, 'table-branch')) === 2);
    $body = $get('branch=all');
    check('branch=all brings back every branch (6 items)', stat_value($body, 'report-items') === '6');
    // The filters below are about every branch, so each request names branch=all explicitly
    $body = $get('branch=all&karat=21');
    check('karat 21: 2 items, 17.250 g, only 21K in the karat table', stat_value($body, 'report-items') === '2'
        && array_column(table_rows($body, 'table-karat'), 0) === ['21K']);
    $body = $get('branch=all&type=' . $data['custom_type']);
    check("the shop's own type: 1 item (7.250 g)", stat_value($body, 'report-items') === '1' && str_starts_with(stat_value($body, 'report-weight'), '7.250'));
    $body = $get('branch=all&status=available');
    check('status available: 4 items', stat_value($body, 'report-items') === '4');
    $body = $get('branch=all&status=in_transit');
    check('status in transit: 1 item', stat_value($body, 'report-items') === '1');
    $body = $get('branch=all&status=sold');
    check('status sold: 1 item; no gold value; stock age explained instead of shown', stat_value($body, 'report-items') === '1'
        && stat_value($body, 'report-value') === '—' && str_contains($body, 'Stock age covers unsold items only') && !str_contains($body, 'id="table-oldest"'));
    $body = $get('branch=all&status=all');
    check('all statuses: 7 items, 32.750 g, with a Sold column; no gold value', stat_value($body, 'report-items') === '7'
        && str_starts_with(stat_value($body, 'report-weight'), '32.750') && count(table_rows($body, 'table-branch')[0]) === 1 + 4 + 4
        && stat_value($body, 'report-value') === '—');
    $body = $get('branch=' . $main['branches']['B'] . '&karat=21&status=stock');
    check('filters combine: branch B + 21K = 1 item', stat_value($body, 'report-items') === '1' && str_contains($body, 'id="report-clear"'));
    $body = $get('branch=all&karat=14&status=bogus&type=' . urlencode('<script>alert(1)</script>'));
    check('unknown values (14K, a made-up status or type) are ignored: default report, no active filters',
        stat_value($body, 'report-items') === '6' && !str_contains($body, 'id="report-clear"') && !str_contains($body, 'alert(1)'));
    $body = $get('branch=' . $main['branches']['C']);
    check('a filter with no items shows a clear empty state', str_contains($body, 'id="report-empty"') && str_contains($body, 'No items match the filters'));
    $body = $get('branch=all&karat=18');
    check('the selected filter stays selected, and the scope line names it', preg_match('/value="18" selected/', $body) === 1
        && preg_match('/id="report-scope".*?18K/s', $body) === 1);
}

function test_csv(array $main, array $other, array $data): void
{
    echo "\nCSV files\n";
    $manager = signed_in($main, 'manager');

    $csv = download_csv($manager, 'section=branch');
    check('a CSV download (text/csv, attachment, .csv name with the date)', $csv['status'] === 200 && str_starts_with($csv['type'], 'text/csv')
        && preg_match('/attachment; filename="musagh-inventory-branch-\d{4}-\d{2}-\d{2}\.csv"/', $csv['disposition']) === 1);
    check('UTF-8 with a byte order mark and CRLF lines (Excel shows Arabic correctly)', $csv['bom'] && $csv['crlf']);
    check('Arabic column titles by default, with the cost column', ($csv['rows'][0][0] ?? '') === 'الفرع' && in_array('التكلفة (د.ب)', $csv['rows'][0], true));
    check('the same numbers as the page (branch A: 3, 17.500, 60.9, 230.000)', array_slice($csv['rows'][1] ?? [], 0, 5)
        === ['فرع A ' . $main['suffix'], '3', '17.500', '60.9', '230.000']);
    check('a total row at the end (6 items, 28.750 g)', array_slice(end($csv['rows']), 0, 3) === ['الإجمالي', '6', '28.750']);

    $english = signed_in($main, 'manager', 'musagh_lang=en');
    $csv = download_csv($english, 'section=karat&status=stock');
    check('English column titles when English is chosen', ($csv['rows'][0][0] ?? '') === 'Karat' && ($csv['rows'][0][2] ?? '') === 'Weight (g)');
    check('karat rows match the page', array_column(array_slice($csv['rows'], 1), 0) === ['24K', '22K', '21K', '18K']
        && array_column(array_slice($csv['rows'], 1), 2) === ['2.000', '3.000', '17.250', '6.500']);

    $csv = download_csv($manager, 'section=age');
    check('stock age CSV: 5 bands, 2/1/1/1/1 items', count($csv['rows']) === 6 && array_column(array_slice($csv['rows'], 1), 1) === ['2', '1', '1', '1', '1']);

    $csv = download_csv($manager, 'section=type&status=all');   // The "=SUM" type is on the sold item
    $type_names = array_column(array_slice($csv['rows'], 1), 0);
    check("a type name starting with '=' is written as text, not a formula", in_array("'=SUM(1+1) " . $main['suffix'], $type_names, true));

    $csv = download_csv($manager, 'section=oldest');
    check('oldest items CSV: 6 items, oldest first, with registration date and age', count($csv['rows']) === 7
        && ($csv['rows'][1][8] ?? '') === '400' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $csv['rows'][1][7] ?? '') === 1);
    check("a description starting with '=' or '@' is written as text", in_array("'=HYPERLINK(\"http://evil\")", array_column($csv['rows'], 2), true)
        && in_array("'@cmd", array_column($csv['rows'], 2), true));

    $csv = download_csv($manager, 'section=branch&branch=' . $main['branches']['A'] . '&karat=21');
    check('the CSV follows the filters (branch A + 21K = 1 item)', ($csv['rows'][1][1] ?? '') === '1' && count($csv['rows']) === 3);
    $csv = download_csv($manager, 'section=branch&status=sold');
    check('with sold items: no gold value column', !in_array('القيمة التقديرية للذهب (د.ب)', $csv['rows'][0], true));
    check('an unknown section is refused (404)', download_csv($manager, 'section=passwords')['status'] === 404);

    $other_manager = signed_in($other, 'manager');
    $csv = download_csv($other_manager, 'section=oldest');
    check("the other shop's CSV has only its own item", count($csv['rows']) === 2 && ($csv['rows'][1][0] ?? '') === $data['other_code']);
    $csv = download_csv($other_manager, 'section=branch&branch=' . $main['branches']['A']);
    $text = json_encode($csv['rows'], JSON_UNESCAPED_UNICODE);
    check("another shop's branch in the CSV link is ignored (only its own branch X)", str_contains($text, 'فرع X') && !str_contains($text, 'فرع A'));
}

function test_page_details(array $main): void
{
    echo "\nPrint, languages and layout\n";
    $manager = signed_in($main, 'manager');
    $body = http_request($manager, 'GET', '/reports.php', null, false)['body'];
    check('a Print button, the print title and reports.js', str_contains($body, 'data-action="print-report"') && str_contains($body, 'class="report-print-title"')
        && str_contains($body, '/assets/js/reports.js'));
    check('filters and export buttons are hidden when printing', str_contains($body, 'class="panel filter-bar report-filters no-print"')
        && substr_count($body, 'no-print" href="/reports-export.php?section=') === 5);
    check('the scope line says what the report covers and when', str_contains($body, 'id="report-scope"') && str_contains($body, 'كل الفروع'));
    check('charts have a title and a tooltip on every bar', str_contains($body, 'class="bar-chart-title"') && preg_match('/class="bar-chart-row" title="[^"]+: 3 /u', $body) === 1);
    check('the raw gold value note (no making charges, VAT or margin)', str_contains($body, 'Raw gold value only') || str_contains($body, 'بآخر سعر محفوظ')
        || str_contains($body, 'No gold rate'));
    check('Arabic by default (right-to-left)', str_contains($body, '<html lang="ar" dir="rtl">') && str_contains($body, '>تقارير المخزون<'));
    $english = signed_in($main, 'manager', 'musagh_lang=en');
    $body = http_request($english, 'GET', '/reports.php', null, false)['body'];
    check('English (left-to-right) with English labels', str_contains($body, '<html lang="en" dir="ltr">') && str_contains($body, '>Inventory reports<')
        && str_contains($body, '>Up to 30 days<'));
    check('labels carry both languages for switching without reloading', str_contains($body, 'data-ar="المخزون حسب الفرع" data-en="Stock by branch"'));
}

/* ---------- Run ---------- */

$database = get_database_connection();
$real_counts = fn () => $database->query(
    "SELECT (SELECT COUNT(*) FROM shops WHERE cr_number NOT LIKE 'TEST-%') || '/' ||
            (SELECT COUNT(*) FROM accounts WHERE email NOT LIKE '%" . TEST_EMAIL_DOMAIN . "') || '/' ||
            (SELECT COUNT(*) FROM items WHERE code NOT LIKE 'TRP-%') || '/' || (SELECT COUNT(*) FROM item_types) || '/' ||
            (SELECT COUNT(*) FROM gold_rates) || '/' || (SELECT COUNT(*) FROM branches)"
)->fetchColumn();
$before = $real_counts();
$before_types = (int) $database->query('SELECT COUNT(*) FROM item_types')->fetchColumn();
$before_branches = (int) $database->query('SELECT COUNT(*) FROM branches')->fetchColumn();

try {
    $main = create_shop($database, 'MAIN', $suffix, ['A' => true, 'B' => true, 'C' => false]);
    $other = create_shop($database, 'OTHER', $suffix, ['X' => true]);
    $custom = insert_row($database, 'INSERT INTO item_types (shop_id, name_ar, name_en, name_ar_key, name_en_key, created_by) VALUES (:s, :ar, :en, :ak, :ek, :by)',
        ['s' => $main['id'], 'ar' => 'خلخال ' . $suffix, 'en' => 'Anklet ' . $suffix, 'ak' => 'k1' . $suffix, 'ek' => 'k1' . $suffix, 'by' => $main['accounts']['manager']]);
    $formula = insert_row($database, 'INSERT INTO item_types (shop_id, name_ar, name_en, name_ar_key, name_en_key, created_by) VALUES (:s, :ar, :en, :ak, :ek, :by)',
        ['s' => $main['id'], 'ar' => '=SUM(1+1) ' . $suffix, 'en' => '=SUM(1+1) ' . $suffix, 'ak' => 'k2' . $suffix, 'ek' => 'k2' . $suffix, 'by' => $main['accounts']['manager']]);
    $other_type = insert_row($database, 'INSERT INTO item_types (shop_id, name_ar, name_en, name_ar_key, name_en_key, created_by) VALUES (:s, :n, :n, :k, :k, :by)',
        ['s' => $other['id'], 'n' => 'OTHER-TYPE ' . $suffix, 'k' => 'k3' . $suffix, 'by' => $other['accounts']['manager']]);

    // MAIN: 6 unsold items (5 to 400 days old) and 1 sold item (500 days old)
    add_item($database, $main, 'A', 'ring', 21, 10000, 100000, 'available', 5);
    add_item($database, $main, 'A', 'necklace', 18, 5500, 50000, 'available', 60, '=HYPERLINK("http://evil")');
    $oldest_id = add_item($database, $main, 'A', 'ring', 24, 2000, 80000, 'available', 400, '@cmd');
    $sold_id = add_item($database, $main, 'A', 'custom_' . $formula, 22, 4000, 60000, 'sold', 500);
    add_item($database, $main, 'B', 'custom_' . $custom, 21, 7250, 70000, 'available', 200);
    add_item($database, $main, 'B', 'bracelet', 22, 3000, 30000, 'in_transit', 120);
    add_item($database, $main, 'B', 'ring', 18, 1000, 10000, 'pending_inspection', 11);
    // OTHER: one heavy, very old item that must never appear in MAIN's reports
    add_item($database, $other, 'X', 'custom_' . $other_type, 21, 999000, 9990000, 'available', 1000);

    $code = fn (int $id) => (string) $database->query('SELECT code FROM items WHERE id = ' . $id)->fetchColumn();
    $data = [
        'custom_type' => 'custom_' . $custom, 'other_type' => 'custom_' . $other_type, 'oldest_id' => $oldest_id,
        'sold_code' => $code($sold_id),
        'other_code' => (string) $database->query("SELECT code FROM items WHERE shop_id = {$other['id']}")->fetchColumn(),
    ];

    test_access($main, $other);
    test_default_report($main, $other, $data);
    test_filters($main, $data);
    test_csv($main, $other, $data);
    test_page_details($main);
} finally {
    delete_test_data($database, $suffix);
}

echo "\nCleanup\n";
check('all test shops, items and types were removed', (int) $database->query("SELECT COUNT(*) FROM shops WHERE cr_number LIKE 'TEST-%-{$suffix}'")->fetchColumn() === 0
    && (int) $database->query("SELECT COUNT(*) FROM items WHERE code LIKE 'TRP-{$suffix}-%'")->fetchColumn() === 0
    && (int) $database->query('SELECT COUNT(*) FROM item_types')->fetchColumn() === $before_types
    && (int) $database->query('SELECT COUNT(*) FROM branches')->fetchColumn() === $before_branches);
check('real shops, accounts, items, item types, branches and gold rates are untouched', $real_counts() === $before);

print_summary_and_exit();
