<?php
/*
 * Gross sales profit (src/sales_profit.php): the calculation, refunds, filters, the sales page, CSV, PDF content,
 * the assistant, and that branch accounts never get costs or profit (server side).
 *
 * ISOLATED TEST DATABASE ONLY: refuses to run unless the configured database name contains "test".
 *   MUSAGH_TEST_URL=http://127.0.0.1:8002 C:\xampp\php\php.exe musagh-php/tests/sales_profit_test.php
 *
 * Test data only: shop TEST-PROFIT-..., emails @musagh-test.invalid, invoices TEST-INV-..., items TSP-....
 * Everything it creates is deleted at the end. Amounts in fils (1 BHD = 1000).
 */

require_once __DIR__ . '/test_helpers.php';
require_once __DIR__ . '/../src/database.php';
require_once __DIR__ . '/../src/sales_profit.php';
require_once __DIR__ . '/../src/report_documents.php';
require_once __DIR__ . '/../src/views/i18n.php';

date_default_timezone_set('Asia/Bahrain');
$database = get_database_connection();
$database_name = (string) $database->query('SELECT current_database()')->fetchColumn();
if (!str_contains($database_name, 'test')) {
    fwrite(STDERR, "Refusing to run: database '{$database_name}' is not a test database.\n");
    exit(2);
}
$suffix = bin2hex(random_bytes(4));

function p_insert(PDO $database, string $sql, array $params): int
{
    $statement = $database->prepare($sql . ' RETURNING id');
    $statement->execute($params);
    return (int) $statement->fetchColumn();
}

/** Shop with branches A and B, a manager and one branch account per branch. */
function p_shop(PDO $database, string $suffix): array
{
    $shop = ['password' => random_password(), 'branches' => [], 'accounts' => [], 'emails' => []];
    $hash = password_hash($shop['password'], PASSWORD_DEFAULT);
    $shop['id'] = p_insert($database, "INSERT INTO shops (name_ar, name_en, cr_number, status) VALUES (:n, :n, :cr, 'active')",
        ['n' => 'Profit shop ' . $suffix, 'cr' => 'TEST-PROFIT-' . $suffix]);
    $database->prepare('INSERT INTO shop_settings (shop_id) VALUES (:id)')->execute(['id' => $shop['id']]);
    foreach (['A', 'B'] as $key) {
        $shop['branches'][$key] = p_insert($database, 'INSERT INTO branches (shop_id, name_ar, name_en) VALUES (:s, :ar, :en)',
            ['s' => $shop['id'], 'ar' => 'فرع ' . $key . ' ' . $suffix, 'en' => 'Branch ' . $key . ' ' . $suffix]);
    }
    foreach (['manager' => ['manager', null], 'branchA' => ['branch', 'A']] as $who => [$role, $branch]) {
        $shop['emails'][$who] = $who . '-profit-' . $suffix . TEST_EMAIL_DOMAIN;
        $shop['accounts'][$who] = p_insert($database,
            "INSERT INTO accounts (role, shop_id, branch_id, display_name_ar, display_name_en, email, password_hash, status,
                                   can_sell, can_register_inventory, can_transfer, can_print_invoices, can_use_support)
             VALUES (:r, :s, :b, :n, :n, :e, :h, 'active', 't', 't', 't', 't', 't')",
            ['r' => $role, 's' => $shop['id'], 'b' => $branch === null ? null : $shop['branches'][$branch], 'n' => 'User ' . $who,
             'e' => $shop['emails'][$who], 'h' => $hash]);
    }
    return $shop;
}

/**
 * One invoice at an exact time with its lines. Line: [subtotal, discount, vat, total, cost].
 * (gold = subtotal for simplicity; making / fees do not matter here: the revenue is total − VAT.)
 */
function p_sale(PDO $database, array $shop, string $branch, string $payment, string $at, array $lines, int $rate_id): array
{
    static $number = 0;
    $number++;
    $invoice = 'TEST-INV-P' . $number . '-' . substr((string) $shop['id'], -4) . '-' . bin2hex(random_bytes(2));
    $sum = fn (int $i) => array_sum(array_column($lines, $i));
    $sale = p_insert($database,
        "INSERT INTO sales (invoice_no, shop_id, branch_id, account_id, payment_method, idempotency_key, gold_fils, making_fils, fees_fils,
                            subtotal_fils, discount_fils, vat_fils, total_fils, tax_enabled, tax_rate_bp, tax_base, shop_name_ar, shop_name_en,
                            shop_cr_number, shop_address_ar, shop_address_en, shop_phone, shop_email, branch_name_ar, branch_name_en,
                            branch_address_ar, branch_address_en, branch_phone, seller_name_ar, seller_name_en, created_at)
         VALUES (:inv, :s, :b, :a, :pay, :key, :sub, 0, 0, :sub, :disc, :vat, :total, 't', 1000, 'value_add', '', '', '', '', '', '', '',
                 :bn, :bn, '', '', '', 'بائع', 'Seller', CAST(:at AS timestamptz))",
        ['inv' => $invoice, 's' => $shop['id'], 'b' => $shop['branches'][$branch], 'a' => $shop['accounts']['branchA'], 'pay' => $payment,
         'key' => 'test-' . $invoice, 'sub' => $sum(0), 'disc' => $sum(1), 'vat' => $sum(2), 'total' => $sum(3), 'bn' => 'Branch ' . $branch, 'at' => $at]);
    $out = ['id' => $sale, 'branch' => $branch, 'lines' => []];
    foreach ($lines as $i => [$subtotal, $discount, $vat, $total, $cost]) {
        $item = p_insert($database,
            "INSERT INTO items (code, shop_id, branch_id, item_type, karat, weight_mg, cost_fils, making_basis, making_value, status, created_by)
             VALUES (:code, :s, :b, 'ring', 21, 5000, :cost, 'per_gram', 0, 'sold', :by)",
            ['code' => 'TSP-' . $number . '-' . $i . '-' . bin2hex(random_bytes(3)), 's' => $shop['id'], 'b' => $shop['branches'][$branch],
             'cost' => max(0, $cost), 'by' => $shop['accounts']['manager']]);
        $line = p_insert($database,
            "INSERT INTO sale_lines (sale_id, item_id, item_code, item_type, description_ar, description_en, karat, weight_mg, gold_rate_id, rate_source,
                                     rate_fetched_at, karat_rate_fils, rate_derived, making_basis, making_value, gold_fils, making_fils, fees_fils,
                                     subtotal_fils, discount_fils, taxable_fils, vat_fils, total_fils, cost_fils)
             VALUES (:sale, :item, 'TSP', 'ring', '', '', 21, 5000, :rate, 'test', now(), 1, 't', 'per_gram', 0, :sub, 0, 0, :sub, :disc, :vat10, :vat, :total, :cost)",
            ['sale' => $sale, 'item' => $item, 'rate' => $rate_id, 'sub' => $subtotal, 'disc' => $discount, 'vat10' => $vat * 10, 'vat' => $vat,
             'total' => $total, 'cost' => $cost]);
        $out['lines'][] = ['line' => $line, 'item' => $item, 'total' => $total];
    }
    return $out;
}

/** A return request on one line: status 'refunded' (completed at $at) or 'approved' (not completed). */
function p_return(PDO $database, array $shop, array $sale, int $index, string $status, ?string $at): void
{
    $line = $sale['lines'][$index];
    p_insert($database,
        "INSERT INTO return_requests (shop_id, branch_id, sale_id, sale_line_id, item_id, reason, paid_fils, status, requested_by,
                                      decided_by, decided_at, refund_fils, refund_method, item_condition, restocked, refunded_by, refunded_at)
         VALUES (:s, :b, :sale, :line, :item, 'test', :paid, :status, :req, :mgr, now(), :refund, :method, :cond, :restocked, :by, CAST(:at AS timestamptz))",
        ['s' => $shop['id'], 'b' => $shop['branches'][$sale['branch']], 'sale' => $sale['id'], 'line' => $line['line'], 'item' => $line['item'],
         'paid' => $line['total'], 'status' => $status, 'req' => $shop['accounts']['branchA'], 'mgr' => $shop['accounts']['manager'],
         'refund' => $status === 'refunded' ? $line['total'] : null, 'method' => $status === 'refunded' ? 'cash' : null,
         'cond' => $status === 'refunded' ? 'good' : null, 'restocked' => $status === 'refunded' ? 't' : null,
         'by' => $status === 'refunded' ? $shop['accounts']['branchA'] : null, 'at' => $at]);
}

function p_cleanup(PDO $database, string $suffix): void
{
    $ids = $database->query("SELECT id FROM shops WHERE cr_number = 'TEST-PROFIT-{$suffix}'")->fetchAll(PDO::FETCH_COLUMN);
    if ($ids === []) {
        return;
    }
    $shops = implode(',', array_map('intval', $ids));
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
    $database->prepare('DELETE FROM login_attempts WHERE email LIKE :p')->execute(['p' => '%-profit-' . $suffix . TEST_EMAIL_DOMAIN]);
}

function p_filters(string $from, string $to, ?int $branch = null, ?string $payment = null): array
{
    return ['period' => resolve_report_period(['period' => 'custom', 'from' => $from, 'to' => $to]), 'branch_id' => $branch,
            'payment' => $payment, 'seller_id' => null, 'search' => '', 'page' => 1];
}

function p_rows(string $body, string $id): array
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

function ask(array &$browser, string $question): array
{
    return post_api($browser, '/api/assistant/ask.php', ['question' => $question])['json']['answer'] ?? [];
}

function figure(array $answer, string $label_en): ?string
{
    foreach ($answer['figures'] ?? [] as [$label, $value]) {
        if ($label[1] === $label_en) {
            return $value[1];
        }
    }
    return null;
}

function p_csv(array &$browser, string $query): array
{
    $response = http_request($browser, 'GET', '/sales-reports-export.php?' . $query, null, false);
    $body = $response['body'];
    $body = str_starts_with($body, "\xEF\xBB\xBF") ? substr($body, 3) : $body;
    $lines = preg_split('/\r\n/', rtrim($body, "\r\n"));
    return ['status' => $response['status'], 'rows' => array_map(fn ($l) => str_getcsv($l, ',', '"', ''), $lines)];
}

$passed = 0;
$failed = 0;
$counts_before = $database->query("SELECT (SELECT COUNT(*) FROM sales) || '/' || (SELECT COUNT(*) FROM sale_lines) || '/' || (SELECT COUNT(*) FROM return_requests)")->fetchColumn();

try {
    $rate_id = (int) $database->query('SELECT id FROM gold_rates ORDER BY id LIMIT 1')->fetchColumn();
    if ($rate_id === 0) {
        throw new RuntimeException('The test database has no gold rate to attach the sold lines to');
    }
    $shop = p_shop($database, $suffix);

    // ----- Data (March 2026 is the main period) -----
    // S1 (A, cash, 5 March): L1 subtotal 199.125, discount 5.000, VAT 0.600, total 194.725, cost 150.000 -> revenue 194.125, profit 44.125
    //                        L2 total 100.000, no VAT, cost 80.000                                     -> profit 20.000
    $s1 = p_sale($database, $shop, 'A', 'cash', '2026-03-05 10:00:00+03', [[199125, 5000, 600, 194725, 150000], [100000, 0, 0, 100000, 80000]], $rate_id);
    // S2 (B, cash, 10 March): L3 revenue 50.000 with NO reliable cost (0) -> excluded, never a zero cost
    p_sale($database, $shop, 'B', 'cash', '2026-03-10 12:00:00+03', [[52500, 0, 2500, 52500, 0]], $rate_id);
    // S3 (A, cash, 20 Feb): L4 total 110.000, VAT 1.000, cost 70.000; refunded 12 March -> reversed in March (-109.000 / -70.000)
    $s3 = p_sale($database, $shop, 'A', 'cash', '2026-02-20 09:00:00+03', [[110000, 0, 1000, 110000, 70000]], $rate_id);
    p_return($database, $shop, $s3, 0, 'refunded', '2026-03-12 11:00:00+03');
    // S4 (A, card, 15 March): L5 total 60.000, cost 50.000; refunded 2 April -> reversed in April, not March
    $s4 = p_sale($database, $shop, 'A', 'card', '2026-03-15 16:00:00+03', [[60000, 0, 0, 60000, 50000]], $rate_id);
    p_return($database, $shop, $s4, 0, 'refunded', '2026-04-02 10:00:00+03');
    // S5 (A, cash, 20 March): L6 total 30.000, cost 20.000; return APPROVED but not refunded -> not reversed
    $s5 = p_sale($database, $shop, 'A', 'cash', '2026-03-20 13:00:00+03', [[30000, 0, 0, 30000, 20000]], $rate_id);
    p_return($database, $shop, $s5, 0, 'approved', null);
    // The item's CURRENT cost changes after the sale: the profit of the old invoice must not change
    $database->prepare('UPDATE items SET cost_fils = 999999 WHERE id = :id')->execute(['id' => $s1['lines'][0]['item']]);

    echo "1. The calculation (March 2026)\n";
    $p = build_sales_profit($shop['id'], p_filters('2026-03-01', '2026-03-31'));
    check('sales: 4 lines with a reliable cost, revenue without VAT 384.125, cost 300.000, profit 84.125',
        $p['sales'] === ['lines' => 4, 'revenue_fils' => 384125, 'cost_fils' => 300000, 'profit_fils' => 84125]);
    check('the discount is deducted and VAT is left out (line 1: 194.725 − 0.600 = 194.125); making stays revenue', $p['sales']['revenue_fils'] === 194125 + 100000 + 60000 + 30000);
    check('the saved cost is used, not the item\'s changed current cost (999.999)', $p['sales']['cost_fils'] === 300000);
    check('refund completed in March of a February invoice is reversed in March: 1 line, 109.000 / 70.000 / 39.000',
        $p['refunds'] === ['lines' => 1, 'revenue_fils' => 109000, 'cost_fils' => 70000, 'profit_fils' => 39000]);
    check('an approved but not refunded return is not reversed; an April refund is not reversed in March', $p['refunds']['lines'] === 1);
    check('gross sales profit 45.125 = 275.125 − 230.000, margin 16.4%',
        $p['net']['revenue_fils'] === 275125 && $p['net']['cost_fils'] === 230000 && $p['net']['profit_fils'] === 45125
        && $p['net']['margin_bp'] === 1640 && format_profit_margin($p['net']['margin_bp']) === '16.4');
    check('the line without a reliable cost is excluded and counted (1 line, 50.000), not treated as zero',
        $p['excluded']['sale_lines'] === 1 && $p['excluded']['sale_revenue_fils'] === 50000 && $p['excluded']['total_lines'] === 1
        && str_contains(sales_profit_exclusion_text($p)[1], '1 sold line'));

    echo "\n2. Filters\n";
    $a = build_sales_profit($shop['id'], p_filters('2026-03-01', '2026-03-31', $shop['branches']['A']));
    $b = build_sales_profit($shop['id'], p_filters('2026-03-01', '2026-03-31', $shop['branches']['B']));
    check('branch A: the same 45.125 (every reliable line is in A), nothing excluded', $a['net']['profit_fils'] === 45125 && $a['excluded']['total_lines'] === 0);
    check('branch B: profit 0 and its 1 excluded line', $b['net']['profit_fils'] === 0 && $b['net']['revenue_fils'] === 0 && $b['excluded']['sale_lines'] === 1);
    check('branch totals add up to the shop total', ($p['by_branch'][$shop['branches']['A']]['profit_fils'] ?? null) === 45125 && !isset($p['by_branch'][$shop['branches']['B']]));
    $card = build_sales_profit($shop['id'], p_filters('2026-03-01', '2026-03-31', null, 'card'));
    check('payment "card": only line 5 (10.000), and the cash invoice\'s refund is not reversed', $card['net']['profit_fils'] === 10000 && $card['refunds']['lines'] === 0);
    $april = build_sales_profit($shop['id'], p_filters('2026-04-01', '2026-04-30'));
    check('April: no sales, the 2 April refund reverses 60.000 / 50.000 -> profit −10.000, no margin',
        $april['sales']['lines'] === 0 && $april['net']['profit_fils'] === -10000 && $april['net']['revenue_fils'] === -60000 && $april['net']['margin_bp'] === null);
    $feb = build_sales_profit($shop['id'], p_filters('2026-02-01', '2026-02-28'));
    check('February: the invoice\'s own profit 39.000 stays (the later refund does not rewrite February)', $feb['net']['profit_fils'] === 39000 && $feb['refunds']['lines'] === 0);
    $year = build_sales_profit($shop['id'], p_filters('2026-01-01', '2026-12-31'));
    check('the whole year: sold 493.125 / 370.000, refunds 169.000 / 120.000, profit 74.125',
        $year['sales']['revenue_fils'] === 493125 && $year['sales']['cost_fils'] === 370000 && $year['refunds']['revenue_fils'] === 169000
        && $year['refunds']['cost_fils'] === 120000 && $year['net']['profit_fils'] === 74125);

    echo "\n3. Who may see it (server side)\n";
    $manager_row = $database->query('SELECT * FROM accounts WHERE id = ' . $shop['accounts']['manager'])->fetch();
    $branch_row = $database->query('SELECT * FROM accounts WHERE id = ' . $shop['accounts']['branchA'])->fetch();
    check('the manager may see profit; the branch account may not', sales_profit_allowed($manager_row) && !sales_profit_allowed($branch_row));
    $manager = new_browser('musagh_lang=en');
    check('manager signs in', log_in($manager, $shop['emails']['manager'], $shop['password'])['status'] === 200);
    $branch = new_browser('musagh_lang=en');
    check('branch account signs in', log_in($branch, $shop['emails']['branchA'], $shop['password'])['status'] === 200);
    $march = 'period=custom&from=2026-03-01&to=2026-03-31&branch=all';
    check('branch account: the sales page is refused (403)', http_request($branch, 'GET', '/sales-reports.php?' . $march, null, false)['status'] === 403);
    check('branch account: the profit CSV is refused (403)', p_csv($branch, 'section=profit&' . $march)['status'] === 403);
    check('branch account: the PDF is refused (403)', http_request($branch, 'GET', '/report-pdf.php?report=sales&' . $march . '&sections=summary', null, false)['status'] === 403);
    $asked = post_api($branch, '/api/assistant/ask.php', ['question' => 'what is the gross sales profit this year']);
    check('branch account: the assistant is refused (403), no answer sent', $asked['status'] === 403 && !isset($asked['json']['answer']));
    $branch_doc = sales_report_document($branch_row, ['period' => 'custom', 'from' => '2026-03-01', 'to' => '2026-03-31']);
    check('PDF content built for a branch account has no profit (no table, no figure, no note)',
        !in_array('profit', array_column($branch_doc['tables'], 'key'), true)
        && !str_contains(json_encode($branch_doc, JSON_UNESCAPED_UNICODE), 'Gross sales profit') && !str_contains(json_encode($branch_doc, JSON_UNESCAPED_UNICODE), 'إجمالي ربح المبيعات'));

    echo "\n4. The sales page, CSV and PDF content (manager)\n";
    $page = http_request($manager, 'GET', '/sales-reports.php?' . $march, null, false);
    $body = $page['body'];
    preg_match('/id="sales-profit".*?class="stat-card-value num">(.*?)<\/div>/s', $body, $card_value);
    check('page 200 with the "Gross sales profit" card: 45.125 BHD, margin 16.4%', $page['status'] === 200
        && str_starts_with(trim(strip_tags($card_value[1] ?? '')), '45.125') && str_contains($body, '16.4%'));
    $rows = p_rows($body, 'table-sales-profit');
    check('profit table: sales 4 · 384.125 · 300.000 · 84.125; refunds 1 · −109.000 · −70.000 · −39.000; total 275.125 · 230.000 · 45.125',
        ($rows[0] ?? []) === ['Sales in the period', '4', '384.125', '300.000', '84.125']
        && ($rows[1] ?? []) === ['Refunds completed in the period (reversed)', '1', '-109.000', '-70.000', '-39.000']
        && array_slice($rows[2] ?? [], 2) === ['275.125', '230.000', '45.125']);
    check('the page says it excludes salaries, rent and operating expenses, and names the excluded line',
        str_contains($body, 'salaries, rent or other operating expenses') && str_contains($body, 'id="sales-profit-excluded"') && str_contains($body, '1 sold line'));
    check('the old "profit is not shown" text is gone', !str_contains($body, 'Profit is not shown'));
    $arabic = new_browser();
    log_in($arabic, $shop['emails']['manager'], $shop['password']);
    $ar_body = http_request($arabic, 'GET', '/sales-reports.php?' . $march, null, false)['body'];
    check('Arabic page: «إجمالي ربح المبيعات» and «لا يشمل الرواتب والإيجار والمصاريف التشغيلية»',
        str_contains($ar_body, 'إجمالي ربح المبيعات') && str_contains($ar_body, 'لا يشمل الرواتب والإيجار والمصاريف التشغيلية'));
    $b_page = http_request($manager, 'GET', '/sales-reports.php?period=custom&from=2026-03-01&to=2026-03-31&branch=' . $shop['branches']['B'], null, false)['body'];
    $b_rows = p_rows($b_page, 'table-sales-profit');
    check('page with branch B: profit 0.000 and the excluded line noted', array_slice($b_rows[2] ?? [], 2) === ['0.000', '0.000', '0.000'] && str_contains($b_page, 'id="sales-profit-excluded"'));
    $csv = p_csv($manager, 'section=profit&' . $march);
    check('profit CSV (manager): sales, refunds reversed, total 45.125 with margin 16.4, excluded count 1, operating expenses note',
        $csv['status'] === 200 && ($csv['rows'][1][4] ?? '') === '84.125' && ($csv['rows'][2][4] ?? '') === '-39.000'
        && ($csv['rows'][3][4] ?? '') === '45.125' && ($csv['rows'][3][5] ?? '') === '16.4' && ($csv['rows'][4][1] ?? '') === '1'
        && str_contains($csv['rows'][5][0] ?? '', 'operating expenses'));
    $doc = sales_report_document($manager_row, ['period' => 'custom', 'from' => '2026-03-01', 'to' => '2026-03-31']);
    $profit_table = array_values(array_filter($doc['tables'], fn ($t) => $t['key'] === 'profit'))[0] ?? null;
    check('PDF content (manager): a profit figure, the profit table (total 45.125) and the definition note',
        $profit_table !== null && ($profit_table['foot'][4] ?? '') === '45.125'
        && count(array_filter($doc['kpis'], fn ($k) => str_starts_with($k[1], '45.125'))) === 1 && count($doc['notes']) === 3);

    echo "\n5. The assistant (manager)\n";
    $expected_year = build_sales_profit($shop['id'], ['period' => resolve_report_period(['period' => 'this_year']), 'branch_id' => null,
        'payment' => null, 'seller_id' => null, 'search' => '', 'page' => 1]);
    $answer = ask($manager, 'what is the gross sales profit this year');
    check('answers profit (no longer "not shown"), with the same figure as the report for this year',
        ($answer['intent'] ?? '') === 'profit' && figure($answer, 'Gross sales profit') === format_fils_as_bhd($expected_year['net']['profit_fils']) . ' BHD'
        && !str_contains(json_encode($answer), 'do not show profit'));
    check('this year includes the scenario: profit 74.125 BHD from 324.125 revenue and 250.000 cost',
        $expected_year['net']['profit_fils'] === 74125 && ($answer['highlights'][0]['number'] ?? '') === '74.125'
        && ($answer['highlights'][1]['number'] ?? '') === '324.125' && ($answer['highlights'][2]['number'] ?? '') === '250.000');
    check('the answer explains the definition, the operating expenses and the excluded line',
        count(array_filter($answer['notes'] ?? [], fn ($n) => str_contains($n[1], 'operating expenses'))) === 1
        && count(array_filter($answer['notes'] ?? [], fn ($n) => str_contains($n[1], '1 sold line'))) === 1);
    $ar_answer = ask($arabic, 'كم إجمالي ربح المبيعات هذه السنة؟');
    check('Arabic question gets the same profit, in Arabic', ($ar_answer['intent'] ?? '') === 'profit' && str_contains($ar_answer['text'][0] ?? '', '74.125')
        && str_contains($ar_answer['text'][0] ?? '', 'إجمالي ربح المبيعات'));
    $net_answer = ask($manager, 'What are net sales this year?');
    check('the sales answer no longer says "Profit is not shown"', ($net_answer['intent'] ?? '') === 'sales'
        && count(array_filter($net_answer['notes'] ?? [], fn ($n) => str_contains($n[1], 'Profit is not shown'))) === 0);
    $forecast = ask($manager, 'will the price go up next week');
    check('forecasts stay unavailable (no figure)', ($forecast['intent'] ?? '') === 'forecast' && ($forecast['figures'] ?? null) === []);

    $counts_during = $database->query("SELECT (SELECT COUNT(*) FROM sales) || '/' || (SELECT COUNT(*) FROM sale_lines) || '/' || (SELECT COUNT(*) FROM return_requests)")->fetchColumn();
    check('reading profit wrote nothing (sales / lines / returns unchanged by the page, CSV, PDF and assistant)', $counts_during === (function () use ($counts_before) {
        [$s, $l, $r] = array_map('intval', explode('/', $counts_before));
        return ($s + 5) . '/' . ($l + 6) . '/' . ($r + 3);
    })());
} finally {
    p_cleanup($database, $suffix);
    $after = $database->query("SELECT (SELECT COUNT(*) FROM sales) || '/' || (SELECT COUNT(*) FROM sale_lines) || '/' || (SELECT COUNT(*) FROM return_requests)")->fetchColumn();
    check('all test data was removed', $after === $counts_before);
}
print_summary_and_exit();
