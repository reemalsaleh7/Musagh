<?php
/*
 * Register closing reports (src/cash_register_reports.php): per shift, daily, weekly (Sunday), monthly and custom
 * periods, one branch or all, no double counting (a corrected count replaces the earlier one; a sale or refund belongs to
 * one shift), cash balances never added up, cash / net sales / gross profit kept apart and checked against the raw sales,
 * refunds and movements, open registers and sales outside a shift left out of the totals, the CSV / PDF tables and
 * shop isolation. Figures in integer fils.
 *
 * ISOLATED TEST DATABASE ONLY (tests/cash_register_fixtures.php refuses anything else). Each run creates its own shop,
 * accounts and items and removes them at the end:   C:\xampp\php\php.exe musagh-php/tests/cash_register_reports_test.php
 */

require_once __DIR__ . '/test_helpers.php';
require_once __DIR__ . '/cash_register_fixtures.php';
require_once __DIR__ . '/../src/employee_stock.php';
require_once __DIR__ . '/../src/approvals.php';
require_once __DIR__ . '/../src/cash_register_reports.php';
require_once __DIR__ . '/../src/report_documents.php';

date_default_timezone_set('Asia/Bahrain');
$db = get_database_connection();
register_fixture_guard($db);
if (session_status() !== PHP_SESSION_ACTIVE) {
    $_SESSION = [];
}

function rp_account(PDO $db, int $id): array { return $db->query('SELECT * FROM accounts WHERE id = ' . $id)->fetch(); }
function rp_key(array $data = []): array { return $data + ['idempotency_key' => 'test-rp-' . bin2hex(random_bytes(10))]; }
function rp_sell(PDO $db, array $branch, string $code, string $method): array
{
    $id = (int) $db->query('SELECT id FROM items WHERE code = ' . $db->quote($code))->fetchColumn();
    $quote = employee_quote($branch, ['item_ids' => [$id]]);
    return employee_checkout($branch, rp_key(['item_ids' => [$id], 'quote_key' => $quote['quote_key'], 'payment_method' => $method,
        'payment_reference' => $method === 'cash' ? '' : 'REF-' . $id]));
}
function rp_close(PDO $db, array $branch, int $session_id, int $delta, string $note = ''): array
{
    $sum = register_session_summary($db, $db->query('SELECT * FROM cash_register_sessions WHERE id = ' . $session_id)->fetch());
    return employee_register_close($branch, rp_key(['session_id' => $session_id, 'summary_key' => $sum['summary_key'],
        'counted_cash_bhd' => format_fils_as_bhd($sum['expected_cash_fils'] + $delta), 'note' => $note]));
}
function rp_filters(array $query, array $branches): array { return register_report_filters($query, $branches); }
/** Independent check from the raw rows: sums over the sales / refunds / movements of the given sessions. */
function rp_raw(PDO $db, array $ids): array
{
    $in = implode(',', array_map('intval', $ids));
    $one = fn (string $sql) => (int) $db->query($sql)->fetchColumn();
    $cash_sales = $one("SELECT COALESCE(SUM(total_fils), 0) FROM sales WHERE payment_method = 'cash' AND register_session_id IN ({$in})");
    $all_sales = $one("SELECT COALESCE(SUM(total_fils), 0) FROM sales WHERE register_session_id IN ({$in})");
    $cash_refunds = $one("SELECT COALESCE(SUM(refund_fils), 0) FROM return_requests WHERE status = 'refunded' AND refund_method = 'cash' AND register_session_id IN ({$in})");
    $all_refunds = $one("SELECT COALESCE(SUM(refund_fils), 0) FROM return_requests WHERE status = 'refunded' AND register_session_id IN ({$in})");
    $cash_in = $one("SELECT COALESCE(SUM(amount_fils), 0) FROM cash_register_movements WHERE kind = 'cash_in' AND session_id IN ({$in})");
    $cash_out = $one("SELECT COALESCE(SUM(amount_fils), 0) FROM cash_register_movements WHERE kind = 'cash_out' AND session_id IN ({$in})");
    $profit = $one("SELECT COALESCE(SUM(l.total_fils - l.vat_fils - l.cost_fils), 0) FROM sale_lines l JOIN sales s ON s.id = l.sale_id WHERE l.cost_fils > 0 AND s.register_session_id IN ({$in})")
            - $one("SELECT COALESCE(SUM(l.total_fils - l.vat_fils - l.cost_fils), 0) FROM return_requests r JOIN sale_lines l ON l.id = r.sale_line_id
                     WHERE r.status = 'refunded' AND l.cost_fils > 0 AND r.register_session_id IN ({$in})");
    return ['net_cash' => $cash_sales + $cash_in - $cash_refunds - $cash_out, 'net_sales' => $all_sales - $all_refunds, 'profit' => $profit,
            'cash_sales' => $cash_sales, 'cash_refunds' => $cash_refunds];
}

$fx = null;
$sales_before = (int) $db->query('SELECT COUNT(*) FROM sales')->fetchColumn();
try {
    $fx = register_fixture_create($db, 6);
    $A = rp_account($db, $fx['accounts']['branchA']);
    $B = rp_account($db, $fx['accounts']['branchB']);
    $M = rp_account($db, $fx['accounts']['manager']);
    $shop = (int) $fx['shops']['main'];
    $other_shop = (int) $fx['shops']['other'];
    $branches = list_shop_branches($shop);
    [$a1, $a2, $a3, $a4, $a5] = $fx['items']['A'];
    [$b1, $b2, $b3] = $fx['items']['B'];

    echo "\n1. Shifts with sales, refunds, cash in / out, a corrected count and an open register\n";
    // A sale BEFORE any register is opened (the shop does not require one): outside every shift
    $outside_sale = rp_sell($db, $A, $a5, 'cash');
    // Shift A1 (branch A): opening 100, cash + card sales, a cash refund, cash in 20, cash out 10; counted 5 short, returned, recounted exact, approved
    $sA1 = employee_register_open($A, rp_key(['opening_cash_bhd' => '100.000']))['session_id'];
    $cash = rp_sell($db, $A, $a1, 'cash');
    rp_sell($db, $A, $a2, 'card');
    $refund_sale = rp_sell($db, $A, $a3, 'cash');
    $line = (int) $db->query('SELECT id FROM sale_lines WHERE sale_id = ' . (int) $refund_sale['sale_id'])->fetchColumn();
    $return = employee_request_return($A, rp_key(['sale_line_id' => $line, 'reason' => 'Wrong size']));
    decide_return_request($M, (int) $return['return_id'], true, 'Checked');
    employee_refund($A, rp_key(['return_id' => $return['return_id'], 'condition' => 'good', 'condition_confirmed' => true]));
    employee_register_movement($A, rp_key(['kind' => 'cash_in', 'amount_bhd' => '20.000', 'reason' => 'Change']));
    employee_register_movement($A, rp_key(['kind' => 'cash_out', 'amount_bhd' => '10.000', 'reason' => 'Petty cash']));
    $c1 = rp_close($db, $A, $sA1, -5000, 'Short');
    register_review_decide($M, $c1['closing_id'], 'return', 'Recount please');
    $closing_rows = $db->query("SELECT id FROM cash_register_closings WHERE session_id = {$sA1}")->fetchAll(PDO::FETCH_COLUMN);
    $c1b = rp_close($db, $A, $sA1, 0);
    register_review_decide($M, (int) ($c1b['closing_id'] ?? 0), 'approve', '');
    // Shift A2 (branch A): opening 50, one cash sale, counted 1.250 short, waiting for review
    $sA2 = employee_register_open($A, rp_key(['opening_cash_bhd' => '50.000']))['session_id'];
    rp_sell($db, $A, $a4, 'cash');
    rp_close($db, $A, $sA2, -1250, 'Coins missing');
    // Shift B1 (branch B): opening 30, a bank transfer sale and a cash sale, counted 2.000 over
    $sB1 = employee_register_open($B, rp_key(['opening_cash_bhd' => '30.000']))['session_id'];
    rp_sell($db, $B, $b1, 'bank_transfer');
    rp_sell($db, $B, $b2, 'cash');
    rp_close($db, $B, $sB1, 2000, 'Extra note found');
    // Shift B2 (branch B): still open (left out of the totals)
    $sB2 = employee_register_open($B, rp_key(['opening_cash_bhd' => '10.000']))['session_id'];
    rp_sell($db, $B, $b3, 'cash');
    check('setup: 2 counts for A1 (returned + approved), A2 and B1 closed, B2 open, one sale outside every shift',
        count($closing_rows) === 1 && isset($c1b['closing_id']) && $db->query("SELECT status FROM cash_register_sessions WHERE id = {$sA1}")->fetchColumn() === 'approved'
        && $db->query("SELECT status FROM cash_register_sessions WHERE id = {$sB2}")->fetchColumn() === 'open'
        && $db->query('SELECT register_session_id FROM sales WHERE id = ' . (int) $outside_sale['sale_id'])->fetchColumn() === null);

    // Business days spread over two months and two weeks (the business day is a plain date, not a guarded field)
    $db->exec("UPDATE cash_register_sessions SET business_date = '2026-10-28' WHERE id = {$sB1}");   // Wednesday, week of Sun 25 Oct
    $db->exec("UPDATE cash_register_sessions SET business_date = '2026-11-01' WHERE id = {$sA1}");   // Sunday
    $db->exec("UPDATE cash_register_sessions SET business_date = '2026-11-03' WHERE id = {$sA2}");   // Tuesday, same week
    $today = register_business_date();

    echo "\n2. Totals: each shift once, from its latest count; checked against the raw rows\n";
    $range = ['period' => 'custom', 'from' => '2026-10-01', 'to' => $today];
    $f = rp_filters($range + ['group' => 'shift'], $branches);
    $r = register_report_build($shop, $f, true);
    $t = $r['totals'];
    $raw = rp_raw($db, [$sA1, $sA2, $sB1]);
    check('3 closed shifts in the report (the open one is not), 1 approved, 2 awaiting review', $t['shifts'] === 3 && $t['approved'] === 1 && $t['pending'] === 2
        && count($r['groups']) === 3);
    check('A1 counted once with its corrected count: balanced, revision 2', ($row = array_values(array_filter($r['shifts'], fn ($s) => $s['id'] === $sA1))[0])['revision'] === 2
        && $row['difference_fils'] === 0 && $row['result'] === 'balanced');
    check('differences: shortage 1.250 (A2) and surplus 2.000 (B1); the returned 5.000 shortage is not added',
        $t['shortage_fils'] === 1250 && $t['surplus_fils'] === 2000 && $t['difference_fils'] === 750);
    check('net cash = cash sales + cash in − cash refunds − cash out, equal to the raw rows (' . format_fils_as_bhd($raw['net_cash']) . ')',
        $t['net_cash_fils'] === $raw['net_cash'] && $t['cash_in_fils'] === 20000 && $t['cash_out_fils'] === 10000 && $t['cash_refunds_fils'] === $raw['cash_refunds'] && $raw['cash_refunds'] > 0);
    check('net sales = every invoice of the shifts − every refund, equal to the raw rows (' . format_fils_as_bhd($raw['net_sales']) . ')', $t['net_sales_fils'] === $raw['net_sales']);
    check('gross profit = revenue without VAT − saved cost, refund reversed, equal to the raw lines (' . format_fils_as_bhd($raw['profit']) . ')',
        $t['profit_fils'] === $raw['profit'] && $raw['profit'] !== 0, format_fils_as_bhd($t['profit_fils']));
    check('cash, net sales and profit are three different figures', count(array_unique([$t['net_cash_fils'], $t['net_sales_fils'], $t['profit_fils']])) === 3);
    check('the sale outside every shift and the open register\'s sale are not in the totals; both are reported apart',
        $r['outside']['invoices'] === 1 && count($r['open']) === 1 && (int) $r['open'][0]['id'] === $sB2);
    check('figures come from the saved closing snapshot: sum of closings = totals', $t['net_sales_fils'] === (int) $db->query(
        "SELECT SUM(c.gross_sales_fils - c.cash_refunds_fils - c.card_refunds_fils - c.bank_refunds_fils) FROM cash_register_sessions s JOIN cash_register_closings c ON c.id = s.current_closing_id WHERE s.id IN ({$sA1}, {$sA2}, {$sB1})")->fetchColumn());

    echo "\n3. Groups: daily, weekly (Sunday), monthly; balances never added up\n";
    $groups = fn (string $g, array $q = []) => register_report_build($shop, rp_filters($q + $range + ['group' => $g], $branches), true);
    $day = $groups('day');
    $week = $groups('week');
    $month = $groups('month');
    check('daily: 3 days (28 Oct, 1 Nov, 3 Nov)', array_column($day['groups'], 'key') === ['2026-10-28', '2026-11-01', '2026-11-03']);
    check('weekly: 2 weeks starting on Sunday (25 Oct, 1 Nov); 1 Nov + 3 Nov together', array_column($week['groups'], 'key') === ['2026-10-25', '2026-11-01']
        && $week['groups'][1]['shifts'] === 2 && $week['groups'][1]['label'] === '2026-11-01 – 2026-11-07');
    check('monthly: October and November', array_column($month['groups'], 'key') === ['2026-10', '2026-11']);
    $sums_ok = true;
    foreach ([$day, $week, $month] as $rep) {
        foreach (['net_cash_fils', 'net_sales_fils', 'profit_fils', 'shortage_fils', 'surplus_fils', 'shifts'] as $field) {
            $sums_ok = $sums_ok && array_sum(array_column($rep['groups'], $field)) === $rep['totals'][$field] && $rep['totals'][$field] === $t[$field];
        }
    }
    check('every grouping: the rows add up to the same totals as per shift (no double counting)', $sums_ok);
    $keys = array_column(register_report_columns('day', true), 0);
    $shift_keys = array_column(register_report_columns('shift', true), 0);
    check('grouped tables have no opening / expected / counted columns; the per-shift table has them',
        !array_intersect(['opening_cash_fils', 'expected_cash_fils', 'counted_cash_fils'], $keys) && !array_diff(['opening_cash_fils', 'expected_cash_fils', 'counted_cash_fils'], $shift_keys));
    [$cols, $rows, $foot] = register_report_table($r, 'shift');
    $opening_col = array_search('opening_cash_fils', $shift_keys, true);
    check('per-shift total row leaves the balances empty (not added up)', $foot[$opening_col] === '' && $foot[array_search('expected_cash_fils', $shift_keys, true)] === '');

    echo "\n4. Periods and branches\n";
    $one_day = register_report_build($shop, rp_filters(['period' => 'custom', 'from' => '2026-11-01', 'to' => '2026-11-01', 'group' => 'shift'], $branches), true);
    check('custom range of one day (1 Nov): only A1', $one_day['totals']['shifts'] === 1 && $one_day['shifts'][0]['id'] === $sA1);
    $october = register_report_build($shop, rp_filters(['period' => 'custom', 'from' => '2026-10-01', 'to' => '2026-10-31', 'group' => 'day'], $branches), true);
    check('custom range October: only B1 (by business day)', $october['totals']['shifts'] === 1 && $october['shifts'][0]['id'] === $sB1);
    $branch_a = register_report_build($shop, rp_filters($range + ['group' => 'shift', 'branch' => (string) $fx['branches']['A']], $branches), true);
    check('branch A only: A1 and A2; branch B\'s shift and open register left out', array_column($branch_a['shifts'], 'id') === [$sA1, $sA2] && $branch_a['open'] === []);
    $raw_a = rp_raw($db, [$sA1, $sA2]);
    check('branch A totals equal its raw rows', $branch_a['totals']['net_cash_fils'] === $raw_a['net_cash'] && $branch_a['totals']['net_sales_fils'] === $raw_a['net_sales']);
    $by_branch_ok = true;
    foreach (['net_cash_fils', 'net_sales_fils', 'profit_fils', 'shifts'] as $field) {
        $by_branch_ok = $by_branch_ok && array_sum(array_column($r['by_branch'], $field)) === $t[$field];
    }
    check('all branches: the per-branch rows add up to the totals', count($r['by_branch']) === 2 && $by_branch_ok);
    $foreign = rp_filters($range + ['group' => 'shift', 'branch' => (string) $db->query("SELECT id FROM branches WHERE shop_id = {$other_shop}")->fetchColumn()], $branches);
    check('a branch of another shop in ?branch= is ignored (all of this shop\'s branches instead)', $foreign['branch_id'] === null);
    check('this month and today periods work (current business day)', register_report_build($shop, rp_filters(['period' => 'today', 'group' => 'day'], $branches), true)['totals']['shifts'] === 0
        && count(register_report_build($shop, rp_filters(['period' => 'today', 'group' => 'day'], $branches), true)['open']) === 1);
    check('unknown group falls back to daily', rp_filters(['group' => 'year'], $branches)['group'] === 'day');

    echo "\n5. Shop isolation, profit permission, CSV / PDF tables\n";
    $other = register_report_build($other_shop, rp_filters($range + ['group' => 'shift'], list_shop_branches($other_shop)), true);
    check('another shop\'s report has none of these shifts', $other['totals']['shifts'] === 0 && $other['open'] === [] && $other['outside']['invoices'] === 0);
    $no_profit = register_report_build($shop, $f, false);
    check('without the profit permission: no profit column and no profit figure', $no_profit['totals']['profit_fils'] === 0
        && !in_array('profit_fils', array_column(register_report_columns('shift', false), 0), true));
    check('the branch account cannot see purchase costs, so its report would have no profit', !sales_profit_allowed($A) && sales_profit_allowed($M));
    [$cols, $rows, $foot] = register_report_table($day, 'day');
    $net_col = array_search('net_sales_fils', array_column(register_report_columns('day', true), 0), true);
    check('CSV / PDF table: one row per day, a total row equal to the report', count($rows) === 3 && $foot[$net_col] === format_fils_as_bhd($t['net_sales_fils']));
    [$bcols, $brows, $bfoot] = register_report_branch_table($r);
    check('per-branch table: 2 branches and a total row', count($brows) === 2 && in_array($bfoot[0], ['Total', 'الإجمالي'], true));
    $doc = build_report_document('registers', $M, $range + ['group' => 'week']);
    check('PDF document: key figures, main table, branch table and the shift details',
        count($doc['kpis']) === 5 && $doc['tables'][0]['key'] === 'main' && count($doc['tables'][0]['rows']) === 2 && ($doc['tables'][1]['key'] ?? '') === 'branch'
        && count($doc['details']['rows']) === 3 && $doc['notes'] !== []);
    $doc_branch = build_report_document('registers', $M, $range + ['group' => 'shift', 'branch' => (string) $fx['branches']['B']]);
    check('PDF document for one branch: no branch table, no details when already per shift', count($doc_branch['tables']) === 1 && $doc_branch['details'] === null
        && count($doc_branch['tables'][0]['rows']) === 1);
    check('report notes mention the open register and the sale outside a shift', count(array_filter(register_report_notes($r), fn ($n) => str_contains($n, ': 1'))) >= 1
        && count(register_report_notes($r)) === count(REGISTER_REPORT_NOTES) + 3);

    echo "
6. Setting: require an open register
";
    register_set_required($M, true);
    $on = register_required($db, $shop);
    register_set_required($M, false);
    check('the manager turns the setting on and off; each change is in the activity log',
        $on === true && register_required($db, $shop) === false && (int) $db->query("SELECT COUNT(*) FROM activity_log WHERE shop_id = {$shop}
            AND action = 'settings_changed' AND details LIKE 'require open register:%'")->fetchColumn() === 2);
    check('the setting of one shop does not change another shop', register_required($db, $other_shop) === false);
} finally {
    if ($fx !== null) {
        register_fixture_clean($db, $fx);
    }
    check('all fixture data removed (sales back to the count before the test)', (int) $db->query('SELECT COUNT(*) FROM sales')->fetchColumn() === $sales_before);
}
print_summary_and_exit();
