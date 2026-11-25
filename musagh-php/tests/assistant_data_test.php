<?php
/*
 * MUSAGH assistant: sales, refunds, net sales, branch sales, pending approvals and transfers.
 *
 * 1. Start the app:  musagh-php\scripts\start-app.cmd   (or set MUSAGH_TEST_URL)
 * 2. Run:            C:\xampp\php\php.exe musagh-php/tests/assistant_data_test.php
 *
 * Part 1 (no database): Arabic and English questions -> the new intents.
 * Part 2 (test shops): every figure equals the recorded rows through the PR #11 services; "no data"
 * (nothing ever recorded) is said in words with no figure, while a real zero is shown as 0.000;
 * other shops never leak in; branch filters; nothing is written; profit is the gross sales profit (sales_profit_test.php).
 *
 * Test data only: shops TEST-..., emails @musagh-test.invalid, one gold rate with source
 * "assistant-test" (sale lines need one). Everything is deleted at the end.
 */

require_once __DIR__ . '/test_helpers.php';
require_once __DIR__ . '/../src/assistant.php';

date_default_timezone_set('Asia/Bahrain');
$suffix = bin2hex(random_bytes(4));

/* ---------- 1. Understanding questions ---------- */

echo "1. Understanding questions\n";
$branches = [['id' => 1, 'name_ar' => 'المنامة', 'name_en' => 'Manama'], ['id' => 2, 'name_ar' => 'الرفاع', 'name_en' => 'Riffa']];
$types = list_item_types(0);
$cases = [
    ['كم صافي المبيعات هذا الشهر؟', 'sales', ['period' => 'this_month']],
    ['What are net sales this month?', 'sales', ['period' => 'this_month']],
    ['كم مبيعات اليوم؟', 'sales', ['period' => 'today']],
    ['كم مبيعات فرع الرفاع الشهر الماضي؟', 'sales', ['branch' => 'Riffa', 'period' => 'last_month']],
    ['how many invoices this week', 'sales', ['period' => 'this_week']],
    ['كم المرتجعات هذا الشهر؟', 'refunds', ['period' => 'this_month']],
    ['How much was refunded this month?', 'refunds', []],
    ['أي فرع باع أكثر هذا الشهر؟', 'branch_sales', []],
    ['Which branch sold the most this month?', 'branch_sales', []],
    ['compare branch sales', 'branch_sales', []],
    ['أداء الفروع', 'branch_sales', []],
    ['كم طلب ينتظر موافقتي؟', 'approvals', []],
    ['How many requests are waiting for my approval?', 'approvals', []],
    ['pending approvals in Riffa', 'approvals', ['branch' => 'Riffa']],
    ['كم قطعة بانتظار الفحص؟', 'approvals', []],
    ['ما حالة التحويلات بين الفروع؟', 'transfers', []],
    ['How many items are in transit?', 'transfers', []],
    ['what is the profit this month', 'profit', []],
    ['كم الأرباح؟', 'profit', []],
    ['أي فرع فيه أكثر ذهب؟', 'branch_compare', []],   // Stock comparison is unchanged
    ['list the unsold items', 'stock_count', []],       // "unsold" is not "sold"
];
foreach ($cases as [$question, $intent, $expected]) {
    $understood = assistant_understand($question, $branches, $types);
    $ok = $understood['intent'] === $intent;
    foreach ($expected as $key => $value) {
        $actual = $understood['entities'][$key];
        $ok = $ok && ($key === 'branch' ? ($actual['name_en'] ?? null) === $value : $actual === $value);
    }
    check("\"{$question}\" -> {$intent}", $ok);
}
check('every example question has both languages and an intent the assistant answers',
    count(assistant_examples()) === 13 && array_filter(assistant_examples(), fn ($q) => $q[0] === '' || $q[1] === ''
        || in_array(assistant_understand($q[1], $branches, $types)['intent'], ['unknown', 'help'], true)) === []);

/* ---------- 2. Test shops ---------- */

function insert_row(PDO $database, string $sql, array $params): int
{
    $statement = $database->prepare($sql . ' RETURNING id');
    $statement->execute($params);
    return (int) $statement->fetchColumn();
}

function create_shop(PDO $database, string $label, string $suffix, array $branches): array
{
    $shop = ['suffix' => $suffix, 'password' => random_password(), 'branches' => [], 'emails' => [], 'accounts' => []];
    $hash = password_hash($shop['password'], PASSWORD_DEFAULT);
    $shop['id'] = insert_row($database, "INSERT INTO shops (name_ar, name_en, cr_number, status) VALUES (:n, :n, :cr, 'active')",
        ['n' => 'Shop ' . $label, 'cr' => 'TEST-' . $label . '-' . $suffix]);
    $database->prepare('INSERT INTO shop_settings (shop_id) VALUES (:id)')->execute(['id' => $shop['id']]);
    foreach ($branches as $key => [$ar, $en]) {
        $shop['branches'][$key] = insert_row($database, 'INSERT INTO branches (shop_id, name_ar, name_en) VALUES (:s, :ar, :en)',
            ['s' => $shop['id'], 'ar' => $ar, 'en' => $en]);
    }
    $shop['emails']['manager'] = 'manager-' . $label . '-' . $suffix . TEST_EMAIL_DOMAIN;
    $shop['accounts']['manager'] = insert_row($database,
        "INSERT INTO accounts (role, shop_id, branch_id, display_name_ar, display_name_en, email, password_hash, status)
         VALUES ('manager', :s, NULL, 'مدير', 'Manager', :e, :h, 'active')",
        ['s' => $shop['id'], 'e' => $shop['emails']['manager'], 'h' => $hash]);
    return $shop;
}

function add_item(PDO $database, array $shop, string $branch, string $status): int
{
    return insert_row($database,
        "INSERT INTO items (code, shop_id, branch_id, item_type, karat, weight_mg, cost_fils, making_basis, making_value, status, created_by, created_at)
         VALUES (:code, :s, :b, 'ring', 21, 4000, 40000, 'per_gram', 2000, :status, :by, now() - interval '400 days')",
        ['code' => 'MS-8' . random_int(10000000, 99999999), 's' => $shop['id'], 'b' => $shop['branches'][$branch],
         'status' => $status, 'by' => $shop['accounts']['manager']]);
}

/** One invoice with one line; returns [sale id, line id]. */
function add_sale(PDO $database, array $shop, string $branch, int $total_fils, string $at, int $rate_id): array
{
    $item_id = add_item($database, $shop, $branch, 'sold');
    $sale_id = insert_row($database,
        "INSERT INTO sales (invoice_no, shop_id, branch_id, account_id, payment_method, idempotency_key,
                            gold_fils, making_fils, fees_fils, subtotal_fils, discount_fils, vat_fils, total_fils,
                            tax_enabled, tax_rate_bp, tax_base, shop_name_ar, shop_name_en, shop_cr_number, shop_address_ar, shop_address_en,
                            shop_phone, shop_email, branch_name_ar, branch_name_en, branch_address_ar, branch_address_en, branch_phone,
                            seller_name_ar, seller_name_en, created_at)
         VALUES (:invoice, :shop, :branch, :account, 'cash', :key, :total, 0, 0, :total, 0, 0, :total,
                 'f', 0, 'value_add', 'محل', 'Shop', 'TEST', '', '', '', '', 'فرع', 'Branch', '', '', '', 'بائع', 'Seller', CAST(:at AS timestamptz))",
        ['invoice' => 'TEST-AI-' . bin2hex(random_bytes(5)), 'shop' => $shop['id'], 'branch' => $shop['branches'][$branch],
         'account' => $shop['accounts']['manager'], 'key' => 'test-ai-' . bin2hex(random_bytes(8)), 'total' => $total_fils, 'at' => $at]);
    $line_id = insert_row($database,
        "INSERT INTO sale_lines (sale_id, item_id, item_code, item_type, description_ar, description_en, karat, weight_mg, gold_rate_id,
                                 rate_source, rate_fetched_at, karat_rate_fils, rate_derived, making_basis, making_value, gold_fils,
                                 making_fils, fees_fils, subtotal_fils, discount_fils, taxable_fils, vat_fils, total_fils, cost_fils)
         VALUES (:sale, :item, 'TAI', 'ring', '', '', 21, 4000, :rate, 'test', now(), 25000, 't', 'per_gram', 0, :total,
                 0, 0, :total, 0, 0, 0, :total, 40000)",
        ['sale' => $sale_id, 'item' => $item_id, 'rate' => $rate_id, 'total' => $total_fils]);
    return [$sale_id, $line_id, $item_id];
}

function add_return(PDO $database, array $shop, string $branch, array $sale, string $status, ?int $refund_fils): void
{
    [$sale_id, $line_id, $item_id] = $sale;
    insert_row($database,
        "INSERT INTO return_requests (shop_id, branch_id, sale_id, sale_line_id, item_id, reason, paid_fils, status, requested_by,
                                      refund_fils, refund_method, refunded_by, refunded_at, restocked, item_condition)
         VALUES (:shop, :branch, :sale, :line, :item, 'test', 10000, :status, :by, :refund, :method, :refunded_by,
                 CAST(:at AS timestamptz), CAST(:restocked AS boolean), :condition)",
        ['shop' => $shop['id'], 'branch' => $shop['branches'][$branch], 'sale' => $sale_id, 'line' => $line_id, 'item' => $item_id,
         'status' => $status, 'by' => $shop['accounts']['manager'], 'refund' => $refund_fils,
         'method' => $refund_fils === null ? null : 'cash', 'refunded_by' => $refund_fils === null ? null : $shop['accounts']['manager'],
         'at' => $refund_fils === null ? null : date('c'), 'restocked' => $refund_fils === null ? null : 't',
         'condition' => $refund_fils === null ? null : 'good']);
}

function add_transfer(PDO $database, array $shop, string $from, string $to, string $status): void
{
    $item_id = add_item($database, $shop, $to, $status === 'received' ? 'available' : 'in_transit');
    $issue = $status === 'issue_reported';
    insert_row($database,
        "INSERT INTO transfers (shop_id, item_id, from_branch_id, to_branch_id, status, dispatched_by, received_by, received_at,
                                issue_reason, issue_reported_by, issue_reported_at)
         VALUES (:s, :i, :f, :t, :status, :by, :rby, CAST(:rat AS timestamptz), :reason, :iby, CAST(:iat AS timestamptz))",
        ['s' => $shop['id'], 'i' => $item_id, 'f' => $shop['branches'][$from], 't' => $shop['branches'][$to], 'status' => $status,
         'by' => $shop['accounts']['manager'],
         'rby' => $status === 'received' ? $shop['accounts']['manager'] : null, 'rat' => $status === 'received' ? date('c') : null,
         'reason' => $issue ? 'Seal broken' : null, 'iby' => $issue ? $shop['accounts']['manager'] : null, 'iat' => $issue ? date('c') : null]);
}

function delete_test_data(PDO $database, string $suffix): void
{
    $shop_ids = $database->query("SELECT id FROM shops WHERE cr_number LIKE 'TEST-%-{$suffix}'")->fetchAll(PDO::FETCH_COLUMN);
    if ($shop_ids !== []) {
        $shops = implode(',', array_map('intval', $shop_ids));
        foreach (['return_requests', 'discount_approvals', 'transfers'] as $table) {
            $database->exec("DELETE FROM {$table} WHERE shop_id IN ({$shops})");
        }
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
    $database->exec("DELETE FROM gold_rates WHERE source = 'assistant-test' AND NOT EXISTS (SELECT 1 FROM sale_lines l WHERE l.gold_rate_id = gold_rates.id)");
    $database->prepare('DELETE FROM login_attempts WHERE email LIKE :p')->execute(['p' => '%' . TEST_EMAIL_DOMAIN]);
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

function signed_in(array $shop): array
{
    $browser = new_browser();
    log_in($browser, $shop['emails']['manager'], $shop['password']);
    return $browser;
}

$database = get_database_connection();
$table_counts = fn () => $database->query(
    "SELECT (SELECT COUNT(*) FROM sales) || '/' || (SELECT COUNT(*) FROM sale_lines) || '/' || (SELECT COUNT(*) FROM return_requests) || '/' ||
            (SELECT COUNT(*) FROM discount_approvals) || '/' || (SELECT COUNT(*) FROM transfers) || '/' || (SELECT COUNT(*) FROM items) || '/' ||
            (SELECT COUNT(*) FROM activity_log)"
)->fetchColumn();
$real_before = $database->query("SELECT (SELECT COUNT(*) FROM shops WHERE cr_number NOT LIKE 'TEST-%') || '/' || (SELECT COUNT(*) FROM sales) || '/' || (SELECT COUNT(*) FROM transfers)")->fetchColumn();

try {
    $main = create_shop($database, 'AIMAIN', $suffix, ['A' => ['المنامة', 'Manama'], 'B' => ['الرفاع', 'Riffa']]);
    $other = create_shop($database, 'AIOTHER', $suffix, ['X' => ['المنامة', 'Manama'], 'Y' => ['الرفاع', 'Riffa']]);
    $browser = signed_in($main);
    $other_browser = signed_in($other);   // Signed in now: signing in writes to the activity log

    echo "\n2. No data is not zero (nothing recorded yet)\n";
    $a = ask($browser, 'What are net sales this month?');
    check('sales with no sale ever recorded: says "no data" in words, with no figure and no card', $a['intent'] === 'sales'
        && $a['figures'] === [] && $a['highlights'] === [] && str_contains($a['text'][1], 'no data') && $a['text'][0] !== '');
    $a = ask($browser, 'Which branch sold the most this month?');
    check('branch sales with no sale ever recorded: "no data", no figure', $a['intent'] === 'branch_sales' && $a['figures'] === [] && str_contains($a['text'][1], 'no data'));
    $a = ask($browser, 'ما حالة التحويلات بين الفروع؟');
    check('transfers with none ever recorded: says so, no figure', $a['intent'] === 'transfers' && $a['figures'] === [] && str_contains($a['text'][1], 'no transfer data'));
    $a = ask($browser, 'How many requests are waiting for my approval?');
    check('approvals with nothing pending: a real zero ("Nothing is waiting"), four 0 cards', $a['intent'] === 'approvals'
        && str_contains($a['text'][1], 'Nothing is waiting') && array_column($a['highlights'], 'number') === ['0', '0', '0', '0']);

    echo "\n3. Sales, refunds and net sales\n";
    $rate_id = insert_row($database, "INSERT INTO gold_rates (karat, price_per_unit_fils, source, fetched_at) VALUES (24, 30000, 'assistant-test', now() - interval '30 days')", []);
    $now = date('c');
    $last_month = (new DateTimeImmutable('first day of last month 12:00', new DateTimeZone('Asia/Bahrain')))->format('c');
    $a1 = add_sale($database, $main, 'A', 100000, $now, $rate_id);
    add_sale($database, $main, 'A', 50000, $now, $rate_id);
    add_sale($database, $main, 'B', 30000, $now, $rate_id);
    $old = add_sale($database, $main, 'A', 200000, $last_month, $rate_id);
    add_return($database, $main, 'B', $old, 'refunded', 20000);      // Last month's invoice, refunded today at Riffa
    add_return($database, $main, 'A', $a1, 'pending', null);         // Waiting for the manager
    add_sale($database, $other, 'X', 999000, $now, $rate_id);       // Another shop: never counted
    $before = $table_counts();

    $a = ask($browser, 'What are net sales this month?');
    check('this month: 3 invoices, gross 180.000, refunds 20.000 (completed this month), net 160.000', $a['intent'] === 'sales'
        && figure($a, 'Invoices') === '3' && figure($a, 'Gross sales') === '180.000 BHD' && figure($a, 'Refunds completed') === '1'
        && figure($a, 'Refunded amount') === '20.000 BHD' && figure($a, 'Net sales') === '160.000 BHD');
    check('cards: net, gross, refunds in BHD and the invoice count', array_column($a['highlights'], 'number') === ['160.000', '180.000', '20.000', '3']
        && array_column(array_column($a['highlights'], 'unit'), 1) === ['BHD', 'BHD', 'BHD', 'invoices']);
    check('both languages, the period range in Bahrain time, the sales report link, and no old "profit not shown" note', $a['text'][0] !== '' && str_contains($a['text'][0], '160.000')
        && str_contains($a['sources'][0][1], 'Bahrain time') && $a['link'] === '/sales-reports.php' && $a['link_label'][1] === 'Open the sales report'
        && count(array_filter($a['notes'], fn ($n) => str_contains($n[1], 'Profit is not shown'))) === 0);

    $a = ask($browser, 'كم مبيعات فرع الرفاع هذا الشهر؟');
    check('Riffa this month: gross 30.000, the refund it completed 20.000, net 10.000', $a['intent'] === 'sales'
        && figure($a, 'Gross sales') === '30.000 BHD' && figure($a, 'Refunded amount') === '20.000 BHD' && figure($a, 'Net sales') === '10.000 BHD'
        && str_contains($a['sources'][1][1], 'Riffa'));
    $a = ask($browser, 'net sales last month');
    check('last month: 1 invoice, gross 200.000, no refund then, net 200.000', figure($a, 'Invoices') === '1' && figure($a, 'Net sales') === '200.000 BHD'
        && figure($a, 'Refunded amount') === '0.000 BHD');
    $a = ask($browser, 'كم مبيعات فرع الرفاع الشهر الماضي؟');
    check('a period with nothing recorded (but sales exist): a real zero, shown as 0.000 with its cards', str_contains($a['text'][1], 'No invoices or refunds were recorded last month')
        && figure($a, 'Net sales') === '0.000 BHD' && count($a['highlights']) === 4);
    $a = ask($browser, 'How much was refunded this month?');
    check('refunds: the refund cards come first (20.000 BHD, 1 refund), then net', $a['intent'] === 'refunds'
        && array_column($a['highlights'], 'number') === ['20.000', '1', '160.000'] && str_contains($a['text'][1], '1 refunds totalling 20.000 BHD'));
    $a = ask($browser, 'What are net sales?');
    check('no period named: this month is used and a note says so', figure($a, 'Net sales') === '160.000 BHD'
        && count(array_filter($a['notes'], fn ($n) => str_contains($n[1], 'No period was named'))) === 1);

    echo "\n4. Branch sales performance\n";
    $a = ask($browser, 'Which branch sold the most this month?');
    check('Manama first (net 150.000, 2 invoices), then Riffa (net 10.000 after its refund)', $a['intent'] === 'branch_sales'
        && str_contains($a['text'][1], 'Manama') && $a['figures'][0][0][1] === 'Manama'
        && figure($a, 'Manama') === 'Net 150.000 BHD · gross 150.000 BHD · refunds 0.000 BHD · 2 invoices'
        && figure($a, 'Riffa') === 'Net 10.000 BHD · gross 30.000 BHD · refunds 20.000 BHD · 1 invoices'
        && array_column($a['highlights'], 'number') === ['150.000', '2']);

    echo "\n5. Pending approvals\n";
    $items_b = add_item($database, $main, 'B', 'pending_inspection');
    insert_row($database, 'INSERT INTO discount_approvals (shop_id, branch_id, requested_by, item_ids, subtotal_fils, discount_fils, quote_key, note)
                           VALUES (:s, :b, :by, :ids, 100000, 5000, :key, \'\')',
        ['s' => $main['id'], 'b' => $main['branches']['A'], 'by' => $main['accounts']['manager'], 'ids' => '{' . $items_b . '}', 'key' => 'test-ai-quote-' . $suffix]);
    add_transfer($database, $main, 'A', 'B', 'issue_reported');
    add_transfer($database, $main, 'A', 'B', 'in_transit');
    add_transfer($database, $main, 'B', 'A', 'received');
    add_transfer($database, $other, 'X', 'Y', 'issue_reported');   // Another shop: never counted
    $before = $table_counts();

    $a = ask($browser, 'كم طلب ينتظر موافقتي؟');
    check('1 discount, 1 return, 1 transfer issue, 1 item awaiting inspection (other shop not counted)', $a['intent'] === 'approvals'
        && figure($a, 'Discount requests') === '1' && figure($a, 'Return requests') === '1' && figure($a, 'Transfer issues') === '1'
        && figure($a, 'Items awaiting inspection') === '1' && str_contains($a['text'][1], '4 requests') && $a['link'] === '/approvals.php');
    $a = ask($browser, 'pending approvals in Riffa');
    check('Riffa only: the transfer issue (it is the receiving branch) and the inspection, no discount or return', figure($a, 'Discount requests') === '0'
        && figure($a, 'Return requests') === '0' && figure($a, 'Transfer issues') === '1' && figure($a, 'Items awaiting inspection') === '1');

    echo "\n6. Transfers\n";
    $a = ask($browser, 'ما حالة التحويلات بين الفروع؟');
    check('now: 1 in transit, 1 issue; this month: 3 sent, 1 received, 0 returned', $a['intent'] === 'transfers'
        && figure($a, 'In transit now') === '1' && figure($a, 'Transfer issues waiting for you') === '1'
        && str_starts_with((string) figure($a, 'Sent in the period'), '3 items') && str_starts_with((string) figure($a, 'Received in the period'), '1 items')
        && str_starts_with((string) figure($a, 'Returned to the sending branch'), '0 items') && $a['link'] === '/reports-movements.php');
    $a = ask($browser, 'transfers in Riffa this month');
    check('Riffa: sent 1 (the transfer it dispatched), received 0 (its incoming transfers are still on the way)', str_starts_with((string) figure($a, 'Sent in the period'), '1 items')
        && str_starts_with((string) figure($a, 'Received in the period'), '0 items'));

    echo "\n7. Isolation, honesty, read only\n";
    $a = ask($other_browser, 'What are net sales this month?');
    check("the other shop's manager sees only their own sales (999.000)", figure($a, 'Net sales') === '999.000 BHD' && figure($a, 'Invoices') === '1');
    $a = ask($other_browser, 'كم طلب ينتظر موافقتي؟');
    check("the other shop's manager sees only their own requests (1 transfer issue)", figure($a, 'Transfer issues') === '1' && figure($a, 'Return requests') === '0');
    $a = ask($browser, 'what is the profit this month');
    check('profit: answered as the gross sales profit (manager), with the operating-expenses note', $a['intent'] === 'profit' && figure($a, 'Gross sales profit') !== null
        && count(array_filter($a['notes'], fn ($n) => str_contains($n[1], 'operating expenses'))) === 1);
    check('nothing was written by any question (sales, lines, returns, approvals, transfers, items, activity)', $table_counts() === $before);
} finally {
    delete_test_data($database, $suffix);
}

echo "\nCleanup\n";
check('all test shops and the test gold rate were removed', (int) $database->query("SELECT COUNT(*) FROM shops WHERE cr_number LIKE 'TEST-%-{$suffix}'")->fetchColumn() === 0
    && (int) $database->query("SELECT COUNT(*) FROM gold_rates WHERE source = 'assistant-test'")->fetchColumn() === 0);
check('real shops, sales and transfers are untouched', $database->query("SELECT (SELECT COUNT(*) FROM shops WHERE cr_number NOT LIKE 'TEST-%') || '/' || (SELECT COUNT(*) FROM sales) || '/' || (SELECT COUNT(*) FROM transfers)")->fetchColumn() === $real_before);

print_summary_and_exit();
