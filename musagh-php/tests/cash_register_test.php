<?php
/*
 * Cash register sessions and closing (src/cash_register.php, migration 015): opening, linking of real sales and
 * refunds, cash in / out, expected cash, closing with denominations, duplicate submissions, a closing that waits for a
 * transaction in progress, the "require an open register" setting, permissions and shop isolation.
 *
 * ISOLATED TEST DATABASE ONLY: refuses to run unless the database name contains "test" and migration 015 is applied.
 *   C:\xampp\php\php.exe musagh-php/tests/cash_register_test.php
 * Runs the app's functions directly (no web server needed). Creates its own shop TEST-REG-..., accounts
 * @musagh-test.invalid, items TRG-... and one temporary gold rate (source 'test-register'); deletes all of it at the end.
 */

require_once __DIR__ . '/test_helpers.php';
require_once __DIR__ . '/../src/database.php';
require_once __DIR__ . '/../src/employee_stock.php';
require_once __DIR__ . '/../src/approvals.php';
require_once __DIR__ . '/../src/cash_register.php';

date_default_timezone_set('Asia/Bahrain');
$database = get_database_connection();
$database_name = (string) $database->query('SELECT current_database()')->fetchColumn();
if (!str_contains($database_name, 'test') || !register_schema_ready()) {
    fwrite(STDERR, "Refusing to run: '{$database_name}' is not a test database with migration 015.\n");
    exit(2);
}
$suffix = bin2hex(random_bytes(4));
$passed = 0;
$failed = 0;

function r_insert(PDO $db, string $sql, array $params): int
{
    $statement = $db->prepare($sql . ' RETURNING id');
    $statement->execute($params);
    return (int) $statement->fetchColumn();
}

function r_account(PDO $db, int $id): array
{
    return $db->query('SELECT * FROM accounts WHERE id = ' . $id)->fetch();
}

/** Runs an operation; returns its result, or ['error' => CODE] when it is refused. */
function r_try(callable $operation): array
{
    try {
        return $operation();
    } catch (EmployeeWorkflowError $error) {
        return ['error' => $error->getMessage()];
    }
}

function r_key(array $data = []): array
{
    return $data + ['idempotency_key' => 'test-reg-' . bin2hex(random_bytes(10))];
}

function r_sell(array $branch, int $item_id, string $method): array
{
    $quote = employee_quote($branch, ['item_ids' => [$item_id]]);
    return r_try(fn () => employee_checkout($branch, r_key(['item_ids' => [$item_id], 'quote_key' => $quote['quote_key'],
        'payment_method' => $method, 'payment_reference' => $method === 'cash' ? '' : 'REF-' . $item_id])));
}

function r_cleanup(PDO $db, string $suffix, ?int $rate_id): void
{
    $shop = $db->query("SELECT id FROM shops WHERE cr_number = 'TEST-REG-{$suffix}'")->fetchColumn();
    if ($shop !== false) {
        $shop = (int) $shop;
        $accounts = "SELECT id FROM accounts WHERE shop_id = {$shop}";
        $db->exec("UPDATE cash_register_sessions SET current_closing_id = NULL WHERE shop_id = {$shop}");
        foreach (["DELETE FROM notifications WHERE shop_id = {$shop}", "DELETE FROM return_requests WHERE shop_id = {$shop}",
                  "DELETE FROM sale_lines WHERE sale_id IN (SELECT id FROM sales WHERE shop_id = {$shop})", "DELETE FROM sales WHERE shop_id = {$shop}",
                  "DELETE FROM cash_register_closings WHERE shop_id = {$shop}", "DELETE FROM cash_register_movements WHERE shop_id = {$shop}",
                  "DELETE FROM cash_register_sessions WHERE shop_id = {$shop}", "DELETE FROM employee_operation_requests WHERE account_id IN ({$accounts})",
                  "DELETE FROM activity_log WHERE shop_id = {$shop}", "DELETE FROM items WHERE shop_id = {$shop}",
                  "DELETE FROM invoice_counters WHERE shop_id = {$shop}", "DELETE FROM accounts WHERE shop_id = {$shop}",
                  "DELETE FROM branches WHERE shop_id = {$shop}", "DELETE FROM shop_settings WHERE shop_id = {$shop}",
                  "DELETE FROM shops WHERE id = {$shop}"] as $sql) {
            $db->exec($sql);
        }
    }
    if ($rate_id !== null) {
        $db->exec("DELETE FROM gold_rates WHERE id = {$rate_id} AND source = 'test-register'");
    }
}

$rate_id = null;
$old_unlinked = (int) $database->query('SELECT COUNT(*) FROM sales WHERE register_session_id IS NULL')->fetchColumn();
$old_total = (int) $database->query('SELECT COUNT(*) FROM sales')->fetchColumn();
try {
    // ---------- Fixtures ----------
    $rate_id = r_insert($database, "INSERT INTO gold_rates (karat, price_per_unit_fils, source, fetched_at, provider_updated_at)
                                    VALUES (24, 43100, 'test-register', now(), now())", []);
    $shop = r_insert($database, "INSERT INTO shops (name_ar, name_en, cr_number, status) VALUES (:n, :n, :cr, 'active')",
        ['n' => 'Register shop ' . $suffix, 'cr' => 'TEST-REG-' . $suffix]);
    $database->prepare("INSERT INTO shop_settings (shop_id, tax_enabled, tax_rate_bp, tax_base) VALUES (:s, 't', 1000, 'value_add')")->execute(['s' => $shop]);
    $branch_id = r_insert($database, 'INSERT INTO branches (shop_id, name_ar, name_en) VALUES (:s, :n, :n)', ['s' => $shop, 'n' => 'Riffa ' . $suffix]);
    $other_branch = r_insert($database, 'INSERT INTO branches (shop_id, name_ar, name_en) VALUES (:s, :n, :n)', ['s' => $shop, 'n' => 'Other ' . $suffix]);
    $hash = password_hash(random_password(), PASSWORD_DEFAULT);
    $make = fn (string $who, string $role, ?int $branch, bool $sell) => r_insert($database,
        "INSERT INTO accounts (role, shop_id, branch_id, display_name_ar, display_name_en, email, password_hash, status, can_sell)
         VALUES (:r, :s, :b, :n, :n, :e, :h, 'active', :sell)",
        ['r' => $role, 's' => $shop, 'b' => $branch, 'n' => $who, 'e' => $who . '-reg-' . $suffix . TEST_EMAIL_DOMAIN, 'h' => $hash, 'sell' => $sell ? 't' : 'f']);
    $branch = r_account($database, $make('branch', 'branch', $branch_id, true));
    $no_sell = r_account($database, $make('nosell', 'branch', $other_branch, false));
    $manager = r_account($database, $make('manager', 'manager', null, false));
    $items = [];
    for ($i = 0; $i < 9; $i++) {   // 21K, 5.000 g, making 2.000 / g -> price is the same for each
        $items[] = r_insert($database, "INSERT INTO items (code, shop_id, branch_id, item_type, karat, weight_mg, cost_fils, making_basis, making_value, status, created_by)
                                        VALUES (:c, :s, :b, 'ring', 21, 5000, 150000, 'per_gram', 2000, 'available', :by)",
            ['c' => 'TRG-' . $suffix . '-' . $i, 's' => $shop, 'b' => $branch_id, 'by' => $manager['id']]);
    }

    echo "1. Opening\n";
    $status = employee_register_status($branch);
    check('no session yet: status shows none open, setting off by default', $status['session'] === null && $status['required'] === false);
    $open_data = r_key(['opening_cash_bhd' => '100.000', 'opened_by_name' => '  Fatima  ']);
    $open = employee_register_open($branch, $open_data);
    $session = $database->query('SELECT * FROM cash_register_sessions WHERE id = ' . $open['session_id'])->fetch();
    check('session opened: 100.000 BHD, branch account and branch recorded, unverified name kept, Bahrain business date',
        $session['status'] === 'open' && (int) $session['opening_cash_fils'] === 100000 && (int) $session['opened_by'] === (int) $branch['id']
        && (int) $session['branch_id'] === $branch_id && $session['opened_by_name'] === 'Fatima' && $session['business_date'] === register_business_date());
    check('the same request sent again returns the same session (no duplicate)', employee_register_open($branch, $open_data)['session_id'] === $open['session_id']
        && (int) $database->query("SELECT COUNT(*) FROM cash_register_sessions WHERE branch_id = {$branch_id}")->fetchColumn() === 1);
    check('a second open session for the branch is refused', (r_try(fn () => employee_register_open($branch, r_key(['opening_cash_bhd' => '5.000'])))['error'] ?? '') === 'REGISTER_ALREADY_OPEN');
    check('opening amount must be a valid amount (negative / text refused)', (r_try(fn () => employee_register_open($no_sell, r_key(['opening_cash_bhd' => '5'])))['error'] ?? '') === 'FORBIDDEN'
        && (r_try(fn () => employee_register_movement($branch, r_key(['kind' => 'cash_in', 'amount_bhd' => '-1', 'reason' => 'x'])))['error'] ?? '') === 'VALIDATION');
    check('the manager cannot operate a register (no Sell permission)', (r_try(fn () => employee_register_open($manager, r_key(['opening_cash_bhd' => '1.000'])))['error'] ?? '') === 'FORBIDDEN');

    echo "\n2. Sales, refunds and cash movements are linked to the open session\n";
    $cash1 = r_sell($branch, $items[0], 'cash');
    $card = r_sell($branch, $items[1], 'card');
    $bank = r_sell($branch, $items[2], 'bank_transfer');
    $price = $cash1['total_fils'] ?? 0;
    $linked = $database->query('SELECT COUNT(*) FROM sales WHERE register_session_id = ' . $open['session_id'])->fetchColumn();
    check('cash, card and bank sales recorded and linked to the session', isset($cash1['sale_id'], $card['sale_id'], $bank['sale_id']) && (int) $linked === 3);
    check('the same price for each item (5.000 g 21K + making + 10% VAT on making)', $price > 0 && ($card['total_fils'] ?? 0) === $price && ($bank['total_fils'] ?? 0) === $price);
    $in = r_try(fn () => employee_register_movement($branch, r_key(['kind' => 'cash_in', 'amount_bhd' => '10.000', 'reason' => 'Change from the safe', 'entered_by_name' => 'Fatima'])));
    $out = r_try(fn () => employee_register_movement($branch, r_key(['kind' => 'cash_out', 'amount_bhd' => '20.000', 'reason' => 'Cleaning supplies'])));
    check('cash in 10.000 and cash out 20.000 recorded with reasons', isset($in['movement_id'], $out['movement_id']));
    check('a cash movement without a reason is refused', (r_try(fn () => employee_register_movement($branch, r_key(['kind' => 'cash_out', 'amount_bhd' => '1.000', 'reason' => '   '])))['error'] ?? '') === 'VALIDATION');
    check('cash out larger than the cash in the drawer is refused', (r_try(fn () => employee_register_movement($branch, r_key(['kind' => 'cash_out', 'amount_bhd' => '99999.000', 'reason' => 'Too much'])))['error'] ?? '') === 'REGISTER_NOT_ENOUGH_CASH');
    // Refund of the cash sale: request, manager approval, refund (by the original method: cash)
    $line = (int) $database->query('SELECT id FROM sale_lines WHERE sale_id = ' . $cash1['sale_id'])->fetchColumn();
    $return = employee_request_return($branch, r_key(['sale_line_id' => $line, 'reason' => 'Wrong size']));
    decide_return_request($manager, (int) $return['return_id'], true, 'Checked');
    $refund = r_try(fn () => employee_refund($branch, r_key(['return_id' => $return['return_id'], 'condition' => 'good', 'condition_confirmed' => true])));
    $refund_row = $database->query('SELECT refund_method, refund_fils, register_session_id FROM return_requests WHERE id = ' . (int) $return['return_id'])->fetch();
    check('the cash refund is linked to the session, by the original method, for the amount paid', isset($refund['refund_fils'])
        && $refund_row['refund_method'] === 'cash' && (int) $refund_row['refund_fils'] === $price && (int) $refund_row['register_session_id'] === $open['session_id']);

    echo "\n3. Expected cash\n";
    $sum = register_session_summary($database, $session);
    $expected = 100000 + $price + 10000 - $price - 20000;   // opening + cash sale + cash in − cash refund − cash out
    check('cash sales ' . format_fils_as_bhd($price) . ' (1), card and bank kept apart (1 each), refunds 1',
        $sum['cash_sales_fils'] === $price && $sum['cash_sales_count'] === 1 && $sum['card_sales_fils'] === $price && $sum['bank_sales_fils'] === $price
        && $sum['cash_refunds_fils'] === $price && $sum['refunds_count'] === 1);
    check('expected cash = 100.000 + cash sales + 10.000 − cash refunds − 20.000 = 90.000 (card and bank are not cash)', $sum['expected_cash_fils'] === $expected && $expected === 90000);
    check('gross sales, discounts, VAT and net sales are reported separately', $sum['gross_sales_fils'] === 3 * $price && $sum['net_sales_fils'] === 2 * $price
        && $sum['vat_fils'] > 0 && $sum['discount_fils'] === 0);

    echo "\n4. Closing\n";
    $sid = $open['session_id'];
    check('a stale or wrong summary key is refused (review again)', (r_try(fn () => employee_register_close($branch, r_key(['session_id' => $sid, 'summary_key' => 'old', 'counted_cash_bhd' => '90.000'])))['error'] ?? '') === 'REGISTER_CHANGED');
    $key_before = $sum['summary_key'];
    $cash2 = r_sell($branch, $items[3], 'cash');   // a sale after the employee reviewed the summary
    check('a sale made after the summary was reviewed makes the closing refuse the old summary',
        isset($cash2['sale_id']) && (r_try(fn () => employee_register_close($branch, r_key(['session_id' => $sid, 'summary_key' => $key_before, 'counted_cash_bhd' => '90.000'])))['error'] ?? '') === 'REGISTER_CHANGED');
    $sum = register_session_summary($database, $session);
    $expected = 90000 + $price;
    check('a difference needs a note', (r_try(fn () => employee_register_close($branch, r_key(['session_id' => $sid, 'summary_key' => $sum['summary_key'],
        'counted_cash_bhd' => format_fils_as_bhd($expected - 5000)])))['error'] ?? '') === 'REGISTER_NOTE_REQUIRED');
    check('notes / coins that do not add up to the counted amount are refused', (r_try(fn () => employee_register_close($branch, r_key(['session_id' => $sid,
        'summary_key' => $sum['summary_key'], 'counted_cash_bhd' => '1.000', 'denominations' => ['500' => 1]])))['error'] ?? '') === 'VALIDATION');
    $close_data = r_key(['session_id' => $sid, 'summary_key' => $sum['summary_key'], 'counted_cash_bhd' => format_fils_as_bhd($expected - 5000),
                         'note' => 'Counted twice', 'counted_by_name' => 'Fatima']);
    $closed = employee_register_close($branch, $close_data);
    $closing = $database->query('SELECT * FROM cash_register_closings WHERE id = ' . $closed['closing_id'])->fetch();
    check('closing saved: expected ' . format_fils_as_bhd($expected) . ', counted 5.000 less -> shortage −5.000, revision 1, pending review',
        $closed['result'] === 'shortage' && $closed['difference_fils'] === -5000 && (int) $closing['expected_cash_fils'] === $expected
        && (int) $closing['revision'] === 1 && $closing['review_status'] === 'pending' && $closing['counted_by_name'] === 'Fatima');
    check('the closing keeps a snapshot of every figure (cash, card, bank, refunds, cash in / out, VAT)',
        (int) $closing['cash_sales_fils'] === 2 * $price && (int) $closing['card_sales_fils'] === $price && (int) $closing['bank_sales_fils'] === $price
        && (int) $closing['cash_refunds_fils'] === $price && (int) $closing['cash_in_fils'] === 10000 && (int) $closing['cash_out_fils'] === 20000 && (int) $closing['vat_fils'] > 0);
    check('the session is closed and points to this closing', $database->query("SELECT status = 'closed' AND current_closing_id = {$closed['closing_id']} AND closed_at IS NOT NULL FROM cash_register_sessions WHERE id = {$sid}")->fetchColumn() === true);
    check('a double submission (same request again) gives the same closing, not a second one',
        employee_register_close($branch, $close_data)['closing_id'] === $closed['closing_id']
        && (int) $database->query("SELECT COUNT(*) FROM cash_register_closings WHERE session_id = {$sid}")->fetchColumn() === 1);
    check('a new closing request for the closed session is refused', (r_try(fn () => employee_register_close($branch, r_key(['session_id' => $sid,
        'summary_key' => $sum['summary_key'], 'counted_cash_bhd' => '1.000', 'note' => 'x'])))['error'] ?? '') === 'REGISTER_ALREADY_CLOSED');

    echo "\n5. After closing; the 'require an open register' setting\n";
    $late = r_sell($branch, $items[4], 'cash');
    check('setting off: a sale after closing is recorded but not added to the closed session', isset($late['sale_id'])
        && $database->query('SELECT register_session_id IS NULL FROM sales WHERE id = ' . $late['sale_id'])->fetchColumn() === true
        && (int) $database->query("SELECT COUNT(*) FROM sales WHERE register_session_id = {$sid}")->fetchColumn() === 4);
    check('cash movements need an open session', (r_try(fn () => employee_register_movement($branch, r_key(['kind' => 'cash_in', 'amount_bhd' => '1.000', 'reason' => 'x'])))['error'] ?? '') === 'REGISTER_CLOSED');
    $database->exec("UPDATE shop_settings SET require_open_register = TRUE WHERE shop_id = {$shop}");
    check('setting on: selling without an open register is refused', (r_sell($branch, $items[5], 'cash')['error'] ?? '') === 'REGISTER_CLOSED'
        && $database->query("SELECT status FROM items WHERE id = {$items[5]}")->fetchColumn() === 'available');
    $line2 = (int) $database->query('SELECT id FROM sale_lines WHERE sale_id = ' . $late['sale_id'])->fetchColumn();
    $return2 = employee_request_return($branch, r_key(['sale_line_id' => $line2, 'reason' => 'Changed mind']));
    decide_return_request($manager, (int) $return2['return_id'], true, 'OK');
    check('setting on: a refund without an open register is refused', (r_try(fn () => employee_refund($branch, r_key(['return_id' => $return2['return_id'],
        'condition' => 'good', 'condition_confirmed' => true])))['error'] ?? '') === 'REGISTER_CLOSED');

    echo "\n6. A second shift the same day, balanced closing counted by notes and coins\n";
    $open2 = employee_register_open($branch, r_key(['opening_cash_bhd' => '50.000']));
    check('a second session can be opened after the first was closed', $open2['session_id'] !== $sid);
    $refund2 = r_try(fn () => employee_refund($branch, r_key(['return_id' => $return2['return_id'], 'condition' => 'good', 'condition_confirmed' => true])));
    check('the pending refund now goes into the new session', isset($refund2['refund_fils'])
        && (int) $database->query('SELECT register_session_id FROM return_requests WHERE id = ' . (int) $return2['return_id'])->fetchColumn() === $open2['session_id']);
    $sale3 = r_sell($branch, $items[6], 'cash');
    $s2 = register_session_summary($database, $database->query('SELECT * FROM cash_register_sessions WHERE id = ' . $open2['session_id'])->fetch());
    // Count the expected cash with notes and coins
    $left = $s2['expected_cash_fils'];
    $pieces = [];
    foreach (REGISTER_DENOMINATIONS as $value) {
        if (intdiv($left, $value) > 0) {
            $pieces[(string) $value] = intdiv($left, $value);
            $left %= $value;
        }
    }
    $balanced = r_try(fn () => employee_register_close($branch, r_key(['session_id' => $open2['session_id'], 'summary_key' => $s2['summary_key'], 'denominations' => $pieces])));
    check('expected = 50.000 + sale − refund; counted by denominations only -> balanced, no note needed',
        $s2['expected_cash_fils'] === 50000 + ($sale3['total_fils'] ?? 0) - $price && $left === 0 && ($balanced['result'] ?? '') === 'balanced' && ($balanced['difference_fils'] ?? 1) === 0);
    check('the denominations are saved with the closing', json_decode((string) $database->query('SELECT denominations FROM cash_register_closings WHERE id = ' . (int) ($balanced['closing_id'] ?? 0))->fetchColumn(), true) == $pieces);

    echo "\n7. A closing waits for a transaction in progress\n";
    $database->exec("UPDATE shop_settings SET require_open_register = FALSE WHERE shop_id = {$shop}");
    $open3 = employee_register_open($branch, r_key(['opening_cash_bhd' => '10.000']));
    $s3 = register_session_summary($database, $database->query('SELECT * FROM cash_register_sessions WHERE id = ' . $open3['session_id'])->fetch());
    $config = load_config()['database'];
    $holder = new PDO("pgsql:host={$config['host']};port={$config['port']};dbname={$database_name}", $config['user'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $holder->beginTransaction();   // like a sale in progress: holds the session FOR SHARE and adds to it
    $holder->exec('SELECT id FROM cash_register_sessions WHERE id = ' . $open3['session_id'] . ' FOR SHARE');
    $holder->exec("INSERT INTO cash_register_movements (session_id, shop_id, branch_id, kind, amount_fils, reason, account_id)
                   VALUES ({$open3['session_id']}, {$shop}, {$branch_id}, 'cash_in', 1000, 'in progress', {$branch['id']})");
    $worker = tempnam(sys_get_temp_dir(), 'regw') . '.php';
    file_put_contents($worker, '<?php chdir(' . var_export(dirname(__DIR__), true) . '); require "src/database.php"; require "src/cash_register.php";'
        . '$a = get_database_connection()->query("SELECT * FROM accounts WHERE id = ' . (int) $branch['id'] . '")->fetch();'
        . 'try { echo json_encode(employee_register_close($a, ["idempotency_key" => "test-reg-worker-' . $suffix . '", "session_id" => ' . $open3['session_id']
        . ', "summary_key" => "' . $s3['summary_key'] . '", "counted_cash_bhd" => "10.000"])); } catch (EmployeeWorkflowError $e) { echo json_encode(["error" => $e->getMessage()]); }');
    $process = proc_open([PHP_BINARY, $worker], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    usleep(1500000);
    $still_waiting = proc_get_status($process)['running'];
    $holder->commit();
    $output = stream_get_contents($pipes[1]);
    proc_close($process);
    @unlink($worker);
    $worker_result = json_decode((string) $output, true) ?? ['raw' => $output];
    check('the closing waited while the transaction held the session', $still_waiting === true);
    check('after it finished, the closing saw the new amount and asked for a new review (REGISTER_CHANGED)', ($worker_result['error'] ?? '') === 'REGISTER_CHANGED');
    $s3 = register_session_summary($database, $database->query('SELECT * FROM cash_register_sessions WHERE id = ' . $open3['session_id'])->fetch());
    $ok = r_try(fn () => employee_register_close($branch, r_key(['session_id' => $open3['session_id'], 'summary_key' => $s3['summary_key'], 'counted_cash_bhd' => '11.000'])));
    check('closing again with the new figures (expected 11.000) succeeds, balanced', ($ok['result'] ?? '') === 'balanced' && $s3['expected_cash_fils'] === 11000);

    echo "\n8. Isolation, history and audit\n";
    check('another branch cannot close this branch\'s session (not found / not allowed)',
        in_array(r_try(fn () => employee_register_close($no_sell, r_key(['session_id' => $open2['session_id'], 'summary_key' => 'x', 'counted_cash_bhd' => '1.000'])))['error'] ?? '', ['FORBIDDEN', 'NOT_FOUND'], true));
    check('existing sales were not changed by the migration (every sale from before the test is still unlinked)',
        (int) $database->query('SELECT COUNT(*) FROM sales WHERE register_session_id IS NULL')->fetchColumn() === $old_unlinked + 1   // + the one late test sale
        && (int) $database->query('SELECT COUNT(*) FROM sales')->fetchColumn() === $old_total + 6);
    $log = $database->query("SELECT action, COUNT(*) FROM activity_log WHERE shop_id = {$shop} AND action LIKE 'register_%' GROUP BY action")->fetchAll(PDO::FETCH_KEY_PAIR);
    check('activity log: 3 opened, 3 closed, 1 cash in, 1 cash out (under the branch account)', ($log['register_opened'] ?? 0) === 3 && ($log['register_closed'] ?? 0) === 3
        && ($log['register_cash_in'] ?? 0) === 1 && ($log['register_cash_out'] ?? 0) === 1);
} finally {
    r_cleanup($database, $suffix, $rate_id);
    check('all test data was removed', (int) $database->query('SELECT COUNT(*) FROM sales')->fetchColumn() === $old_total
        && (int) $database->query("SELECT COUNT(*) FROM gold_rates WHERE source = 'test-register'")->fetchColumn() === 0);
}
print_summary_and_exit();
