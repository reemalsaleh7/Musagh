<?php
/*
 * Sales and invoice monitoring (sales-reports.php) and its CSV files.
 *
 * 1. Start the app:  musagh-php\scripts\start-app.cmd
 * 2. Run:            C:\xampp\php\php.exe musagh-php/tests/sales_reports_test.php
 *
 * Checks that every number equals what the invoices record (totals, VAT per rule, discounts,
 * gold sold, refunds), the period in Bahrain time, filters, permissions, shop isolation, empty
 * states (never zeros for "not recorded"), CSV files and languages.
 *
 * Test data only: shops TEST-..., emails @musagh-test.invalid, invoices TEST-INV-..., items TSR-....
 * Deleted at the end. No gold rate is created (sold lines use an existing one).
 */

require_once __DIR__ . '/test_helpers.php';
require_once __DIR__ . '/../src/database.php';
require_once __DIR__ . '/../src/gold_rates.php';

date_default_timezone_set('Asia/Bahrain');
$suffix = bin2hex(random_bytes(4));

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
    $people = ['manager' => ['manager', null]];
    foreach ($branches as $key) {
        $shop['branches'][$key] = insert_row($database, 'INSERT INTO branches (shop_id, name_ar, name_en) VALUES (:s, :ar, :en)',
            ['s' => $shop['id'], 'ar' => 'فرع ' . $key . ' ' . $suffix, 'en' => 'Branch ' . $key . ' ' . $suffix]);
        $people['seller' . $key] = ['branch', $shop['branches'][$key]];
    }
    foreach ($people as $key => [$role, $branch_id]) {
        $shop['emails'][$key] = $key . '-' . $label . '-' . $suffix . TEST_EMAIL_DOMAIN;
        $shop['accounts'][$key] = insert_row($database,
            "INSERT INTO accounts (role, shop_id, branch_id, display_name_ar, display_name_en, email, password_hash, status, can_sell)
             VALUES (:r, :s, :b, :n, :n, :e, :h, 'active', 't')",
            ['r' => $role, 's' => $shop['id'], 'b' => $branch_id, 'n' => 'User ' . $key, 'e' => $shop['emails'][$key], 'h' => $hash]);
    }
    return $shop;
}

/** A sale recorded at an exact time, with its lines: [karat, weight_mg, gold_fils, taxable_fils, vat_fils, total_fils]. */
function add_sale(PDO $database, array $shop, string $branch, string $seller, string $seller_name, string $payment, string $at,
                  array $totals, bool $tax, array $lines, int $rate_id): array
{
    static $number = 0;
    $number++;
    $invoice = 'TEST-INV-' . $shop['suffix'] . '-' . $number;
    $sale = insert_row($database,
        "INSERT INTO sales (invoice_no, shop_id, branch_id, account_id, payment_method, idempotency_key, gold_fils, making_fils, fees_fils,
                            subtotal_fils, discount_fils, vat_fils, total_fils, tax_enabled, tax_rate_bp, tax_base, shop_name_ar, shop_name_en,
                            shop_cr_number, shop_address_ar, shop_address_en, shop_phone, shop_email, branch_name_ar, branch_name_en,
                            branch_address_ar, branch_address_en, branch_phone, seller_name_ar, seller_name_en, created_at)
         VALUES (:inv, :s, :b, :a, :pay, :key, :gold, 0, 0, :sub, :disc, :vat, :total, :tax, :rate, 'value_add', '', '', '', '', '', '', '',
                 :bar, :ben, '', '', '', :sar, :sen, CAST(:at AS timestamptz))",
        ['inv' => $invoice, 's' => $shop['id'], 'b' => $shop['branches'][$branch], 'a' => $shop['accounts'][$seller], 'pay' => $payment,
         'key' => 'test-' . $invoice, 'gold' => $totals[0], 'sub' => $totals[0], 'disc' => $totals[1], 'vat' => $totals[2], 'total' => $totals[3],
         'tax' => $tax ? 't' : 'f', 'rate' => $tax ? 1000 : 0, 'bar' => 'فرع ' . $branch, 'ben' => 'Branch ' . $branch,
         'sar' => $seller_name, 'sen' => $seller_name, 'at' => $at]);
    $line_ids = [];
    foreach ($lines as [$karat, $weight, $gold, $taxable, $vat, $total]) {
        $item = insert_row($database,
            "INSERT INTO items (code, shop_id, branch_id, item_type, karat, weight_mg, cost_fils, making_basis, making_value, status, created_by)
             VALUES (:code, :s, :b, 'ring', :k, :w, 1, 'per_gram', 0, 'sold', :by)",
            ['code' => 'TSR-' . $shop['suffix'] . '-' . $number . '-' . count($line_ids), 's' => $shop['id'], 'b' => $shop['branches'][$branch],
             'k' => $karat, 'w' => $weight, 'by' => $shop['accounts']['manager']]);
        $line_ids[] = ['line' => insert_row($database,
            "INSERT INTO sale_lines (sale_id, item_id, item_code, item_type, description_ar, description_en, karat, weight_mg, gold_rate_id, rate_source,
                                     rate_fetched_at, karat_rate_fils, rate_derived, making_basis, making_value, gold_fils, making_fils, fees_fils,
                                     subtotal_fils, discount_fils, taxable_fils, vat_fils, total_fils, cost_fils)
             VALUES (:sale, :item, 'TSR', 'ring', '', '', :k, :w, :rate, 'test', now(), 1, 't', 'per_gram', 0, :gold, 0, 0, :gold, 0, :taxable, :vat, :total, 1)",
            ['sale' => $sale, 'item' => $item, 'k' => $karat, 'w' => $weight, 'rate' => $rate_id, 'gold' => $gold, 'taxable' => $taxable,
             'vat' => $vat, 'total' => $total]), 'item' => $item];
    }
    return ['id' => $sale, 'invoice' => $invoice, 'lines' => $line_ids];
}

function delete_test_data(PDO $database, string $suffix): void
{
    $shop_ids = $database->query("SELECT id FROM shops WHERE cr_number LIKE 'TEST-%-{$suffix}'")->fetchAll(PDO::FETCH_COLUMN);
    if ($shop_ids !== []) {
        $shops = implode(',', array_map('intval', $shop_ids));
        $database->exec("DELETE FROM return_requests WHERE shop_id IN ({$shops})");
        $database->exec("DELETE FROM sale_lines WHERE sale_id IN (SELECT id FROM sales WHERE shop_id IN ({$shops}))");
        foreach (['sales', 'activity_log', 'items'] as $table) {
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
    preg_match_all('/<tr[^>]*>(.*?)<\/tr>/s', preg_replace('/<thead>.*?<\/thead>/s', '', $m[1]), $rows);
    return array_map(function ($row) {
        preg_match_all('/<t[hd][^>]*>(.*?)<\/t[hd]>/s', $row, $cells);
        return array_map(fn ($cell) => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($cell)))), $cells[1]);
    }, $rows[1]);
}

function download_csv(array &$browser, string $query): array
{
    $curl = curl_init(BASE_URL . '/sales-reports-export.php?' . $query);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_COOKIEFILE => $browser['cookie_file'], CURLOPT_COOKIEJAR => $browser['cookie_file']]);
    if ($browser['extra_cookie'] !== '') {
        curl_setopt($curl, CURLOPT_COOKIE, $browser['extra_cookie']);
    }
    $response = (string) curl_exec($curl);
    $size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    preg_match('/^Content-Disposition:\s*(.+)$/mi', substr($response, 0, $size), $d);
    $body = substr($response, $size);
    $bom = str_starts_with($body, "\xEF\xBB\xBF");
    $lines = preg_split('/\r\n/', rtrim(substr($body, $bom ? 3 : 0), "\r\n"));
    return ['status' => $status, 'disposition' => trim($d[1] ?? ''), 'bom' => $bom,
            'rows' => $lines === [''] ? [] : array_map(fn ($line) => str_getcsv($line, ',', '"', ''), $lines)];
}

/* ---------- Run ---------- */

$database = get_database_connection();
$real_counts = fn () => $database->query(
    "SELECT (SELECT COUNT(*) FROM shops WHERE cr_number NOT LIKE 'TEST-%') || '/' ||
            (SELECT COUNT(*) FROM accounts WHERE email NOT LIKE '%" . TEST_EMAIL_DOMAIN . "') || '/' ||
            (SELECT COUNT(*) FROM sales WHERE invoice_no NOT LIKE 'TEST-INV-%') || '/' || (SELECT COUNT(*) FROM items WHERE code NOT LIKE 'TSR-%') || '/' ||
            (SELECT COUNT(*) FROM return_requests) || '/' || (SELECT COUNT(*) FROM gold_rates)"
)->fetchColumn();
$before = $real_counts();
$rate = get_latest_gold_rate();
if ($rate === null) {
    echo "No gold rate in the database (sold lines need one). Open the app once to fetch a rate.\n";
    exit(1);
}
$march = 'period=custom&from=2026-03-01&to=2026-03-31';

try {
    $main = create_shop($database, 'MAIN', $suffix, ['A', 'B']);
    $other = create_shop($database, 'OTHER', $suffix, ['X']);
    $empty = create_shop($database, 'EMPTY', $suffix, ['E']);
    $r = (int) $rate['id'];

    // March: s1 (A, cash, 10% VAT, discount 10.000) and s2 (B, card, no VAT)
    $s1 = add_sale($database, $main, 'A', 'sellerA', 'بائع A', 'cash', '2026-03-05 10:00:00+03', [200000, 10000, 5000, 195000], true,
        [[21, 10000, 150000, 30000, 3000, 148000], [18, 5000, 40000, 20000, 2000, 47000]], $r);
    $s2 = add_sale($database, $main, 'B', 'sellerB', '=HACK()', 'card', '2026-03-20 18:30:00+03', [100000, 0, 0, 100000], false,
        [[22, 4000, 90000, 0, 0, 100000]], $r);
    // Outside March: 23:59:30 on 28 Feb, and 21:30 UTC on 31 Mar (= 1 April 00:30 in Bahrain)
    add_sale($database, $main, 'A', 'sellerA', 'بائع A', 'cash', '2026-02-28 23:59:30+03', [50000, 0, 0, 50000], false, [[24, 1000, 50000, 0, 0, 50000]], $r);
    add_sale($database, $main, 'A', 'sellerA', 'بائع A', 'cash', '2026-03-31 21:30:00+00', [70000, 0, 0, 70000], false, [[21, 2000, 70000, 0, 0, 70000]], $r);
    // A refund completed in March for the 18K line of s1
    insert_row($database,
        "INSERT INTO return_requests (shop_id, branch_id, sale_id, sale_line_id, item_id, reason, paid_fils, status, requested_by, refund_fils, refunded_at, refund_method, item_condition, restocked)
         VALUES (:s, :b, :sale, :line, :item, 'test', 47000, 'refunded', :by, 47000, '2026-03-25 12:00:00+03', 'cash', 'good', 't')",
        ['s' => $main['id'], 'b' => $main['branches']['A'], 'sale' => $s1['id'], 'line' => $s1['lines'][1]['line'], 'item' => $s1['lines'][1]['item'],
         'by' => $main['accounts']['sellerA']]);
    // The other shop: a large sale in March that must never appear
    $sx = add_sale($database, $other, 'X', 'sellerX', 'Other seller', 'cash', '2026-03-10 12:00:00+03', [999999, 0, 0, 999999], false, [[21, 999000, 999999, 0, 0, 999999]], $r);

    echo "Permissions\n";
    $visitor = new_browser();
    $response = http_request($visitor, 'GET', '/sales-reports.php', null, false);
    check('visitors are sent to sign in', $response['status'] === 302 && $response['location'] === '/index.php');
    $seller = signed_in($main, 'sellerA');
    check('a branch account cannot open the sales reports (403)', http_request($seller, 'GET', '/sales-reports.php', null, false)['status'] === 403);
    check('a branch account cannot download its CSV (403)', download_csv($seller, 'section=invoices')['status'] === 403);
    $manager = signed_in($main, 'manager');
    $get = fn (string $query) => http_request($manager, 'GET', '/sales-reports.php?' . $query, null, false)['body'];
    $page = http_request($manager, 'GET', '/sales-reports.php?' . $march, null, false);
    check('the manager opens the sales reports (200), as "Sales & invoices" in the menu', $page['status'] === 200
        && str_contains($page['body'], 'href="/sales-reports.php" class="sidebar-link is-current"'));
    check('the dashboard links to the sales reports', str_contains(http_request($manager, 'GET', '/overview.php', null, false)['body'], 'href="/sales-reports.php"'));

    echo "\nMarch, exactly as recorded on the invoices\n";
    $body = $page['body'];
    check('2 invoices (not the one at 23:59:30 on 28 Feb, nor the one at 00:30 on 1 April Bahrain time)', stat_value($body, 'sales-invoices') === '2');
    check('total sales 295.000 BHD; average invoice 147.500', str_starts_with(stat_value($body, 'sales-total'), '295.000') && str_contains($body, '147.500'));
    check('VAT 5.000 BHD, as recorded', str_starts_with(stat_value($body, 'sales-vat'), '5.000'));
    check('discounts 10.000 BHD of 300.000 before discounts', str_starts_with(stat_value($body, 'sales-discounts'), '10.000') && str_contains($body, '300.000'));
    check('refunds completed in March: 1, 47.000 BHD', str_starts_with(stat_value($body, 'sales-refunds'), '47.000'));
    check('gross sales profit shown to the manager, with what it does not include', str_contains($body, 'id="sales-profit"') && str_contains($body, 'id="sales-profit-section"')
        && str_contains($body, 'operating expenses') && !str_contains($body, 'Profit is not shown'));
    $branch = table_rows($body, 'table-sales-branch');
    check('by branch: A 1 invoice 195.000 (VAT 5.000, discount 10.000), B 1 invoice 100.000', ($branch[0] ?? []) === ['فرع A ' . $suffix, '1', '195.000', '5.000', '10.000']
        && array_slice($branch[1] ?? [], 1, 2) === ['1', '100.000']);
    $vat = table_rows($body, 'table-sales-vat');
    check('VAT by rule: 10% on making charges and fees - taxable 50.000, VAT 5.000; no VAT - 1 invoice', count($vat) === 2
        && str_contains($vat[0][0], '10%') && array_slice($vat[0], 1) === ['1', '50.000', '5.000'] && array_slice($vat[1], 1) === ['1', '0.000', '0.000']);
    $payment = table_rows($body, 'table-sales-payment');
    check('payment methods: cash 1 (195.000, 66.1%), card 1 (100.000, 33.9%), bank transfer 0', array_column($payment, 1) === ['1', '1', '0']
        && $payment[0][2] === '195.000' && $payment[0][3] === '66.1%' && $payment[1][3] === '33.9%');
    $karat = table_rows($body, 'table-sales-karat');
    check('gold sold: 21K 10.000 g, 18K 5.000 g, 22K 4.000 g, 24K none', array_column($karat, 2) === ['0.000', '4.000', '10.000', '5.000']
        && array_column($karat, 1) === ['0', '1', '1', '1']);
    $sellers = table_rows($body, 'table-sales-seller');
    check('by seller (name as recorded on the invoice), largest first', ($sellers[0][0] ?? '') === 'بائع A' && ($sellers[1][0] ?? '') === '=HACK()');
    $invoices = table_rows($body, 'table-sales-invoices');
    check('invoices, newest first, with items, discount, VAT and total', count($invoices) === 2 && str_contains($invoices[0][0], $s2['invoice'])
        && str_contains($invoices[1][0], $s1['invoice']) && array_slice($invoices[1], 5) === ['2', '10.000', '5.000', '195.000']);
    check('an invoice with a completed refund is marked', str_contains($invoices[1][0], 'فيها استرداد') && !str_contains($invoices[0][0], 'فيها استرداد'));
    $timeline = table_rows($body, 'table-sales-timeline');
    $per_day = array_combine(array_column($timeline, 0), array_column($timeline, 1));
    check('per day: 31 days, 5 Mar = 1, 20 Mar = 1, the rest 0', count($timeline) === 31 && $per_day['2026-03-05'] === '1' && $per_day['2026-03-20'] === '1'
        && array_sum(array_map('intval', $per_day)) === 2);

    echo "\nFilters, periods and isolation\n";
    check('branch A: 1 invoice', stat_value($get($march . '&branch=' . $main['branches']['A']), 'sales-invoices') === '1');
    // The branch choice is saved (top-bar scope) until "all" is chosen; the checks after it are about every branch
    check('the chosen branch is saved: the next visit without ?branch= still shows branch A (1 invoice)', stat_value($get($march), 'sales-invoices') === '1');
    $all = $march . '&branch=all';
    check('branch=all brings back every branch (2 invoices)', stat_value($get($all), 'sales-invoices') === '2');
    check('payment card: 1 invoice (100.000)', str_starts_with(stat_value($get($all . '&payment=card'), 'sales-total'), '100.000'));
    check('seller B: 1 invoice', stat_value($get($all . '&seller=' . $main['accounts']['sellerB']), 'sales-invoices') === '1');
    check('invoice number search', stat_value($get($all . '&q=' . urlencode(substr($s1['invoice'], -6))), 'sales-invoices') === '1');
    check('"%" is searched as a character', stat_value($get($all . '&q=%25'), 'sales-invoices') === '0');
    check('this year (2026): 4 invoices, per month', stat_value($get('period=this_year&branch=all'), 'sales-invoices') === '4'
        && str_contains($get('period=this_year&branch=all'), 'Sales per month'));
    $none = $get('period=custom&from=2025-01-01&to=2025-01-31&branch=all');
    check('a period without invoices says so (true zero: the shop does record sales)', stat_value($none, 'sales-invoices') === '0' && str_contains($none, 'id="sales-empty"'));
    $get($all);   // every branch first: a foreign ?branch= is ignored and the saved choice (all) stays
    $foreign = $get($march . '&branch=' . $other['branches']['X'] . '&seller=' . $other['accounts']['sellerX']);
    check("another shop's branch and seller are ignored", stat_value($foreign, 'sales-invoices') === '2');
    check("the other shop's sale (999.999) never appears", !str_contains($body . $foreign, '999.999') && !str_contains($body . $foreign, $sx['invoice']));
    $other_manager = signed_in($other, 'manager');
    check("the other shop's manager sees only their own sale", stat_value(http_request($other_manager, 'GET', '/sales-reports.php?' . $march, null, false)['body'], 'sales-invoices') === '1');
    $empty_manager = signed_in($empty, 'manager');
    $empty_body = http_request($empty_manager, 'GET', '/sales-reports.php?period=this_year', null, false)['body'];
    check('a shop with no recorded sales sees "No sales have been recorded yet" - no zero totals', str_contains($empty_body, 'id="sales-not-recorded"')
        && !str_contains($empty_body, 'id="sales-total"') && !str_contains($empty_body, 'id="sales-vat"'));

    echo "\nCSV files and languages\n";
    $csv = download_csv($manager, 'section=invoices&' . $all);
    check('invoices CSV: named after the period, UTF-8 with BOM, 2 invoices', $csv['status'] === 200 && $csv['bom']
        && str_contains($csv['disposition'], 'musagh-sales-invoices-2026-03-01_2026-03-31.csv') && count($csv['rows']) === 3);
    check('a seller name starting with "=" is written as text', in_array("'=HACK()", array_column($csv['rows'], 3), true));
    $csv = download_csv($manager, 'section=vat&' . $all);
    check('VAT CSV: two rules and a total row (taxable 50.000, VAT 5.000)', count($csv['rows']) === 4 && end($csv['rows'])[4] === '50.000' && end($csv['rows'])[5] === '5.000');
    $csv = download_csv($manager, 'section=branch&' . $all);
    check('branch CSV matches the page, with a total row (295.000)', ($csv['rows'][1][2] ?? '') === '195.000' && end($csv['rows'])[2] === '295.000');
    check('an unknown section is refused (404)', download_csv($manager, 'section=nonsense')['status'] === 404);
    check('the profit CSV is offered to the manager (200)', download_csv($manager, 'section=profit')['status'] === 200);
    $english = signed_in($main, 'manager', 'musagh_lang=en');
    $csv = download_csv($english, 'section=timeline&' . $march);
    check('English column titles; 31 days', ($csv['rows'][0][0] ?? '') === 'Date' && count($csv['rows']) === 32);
    $body = http_request($english, 'GET', '/sales-reports.php?' . $march, null, false)['body'];
    check('English page (left-to-right)', str_contains($body, '<html lang="en" dir="ltr">') && str_contains($body, '>Sales and invoice reports<'));
    check('Arabic is the default (right-to-left)', str_contains($page['body'], '<html lang="ar" dir="rtl">'));
} finally {
    delete_test_data($database, $suffix);
}

echo "\nCleanup\n";
check('all test shops, sales, refunds and items were removed', (int) $database->query("SELECT COUNT(*) FROM shops WHERE cr_number LIKE 'TEST-%-{$suffix}'")->fetchColumn() === 0
    && (int) $database->query("SELECT COUNT(*) FROM sales WHERE invoice_no LIKE 'TEST-INV-{$suffix}-%'")->fetchColumn() === 0);
check('real shops, accounts, sales, items, returns and gold rates are untouched', $real_counts() === $before);

print_summary_and_exit();
