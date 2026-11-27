<?php
/*
 * Manager review of register closings (src/cash_register_review.php, migrations 015 + 016): notifications (no
 * duplicates), approve with / without a difference, return for correction and the new revision, protection of counted
 * cash and reviewed records (also in the database), two managers deciding at the same moment, the overnight / unresolved
 * monitoring, filters, permissions, shop isolation and the activity log.
 *
 * ISOLATED TEST DATABASE ONLY (tests/cash_register_fixtures.php refuses anything else). Each run creates its own shop,
 * accounts and items and removes them at the end:   C:\xampp\php\php.exe musagh-php/tests/cash_register_review_test.php
 */

require_once __DIR__ . '/test_helpers.php';
require_once __DIR__ . '/cash_register_fixtures.php';
require_once __DIR__ . '/../src/employee_stock.php';
require_once __DIR__ . '/../src/cash_register_review.php';

date_default_timezone_set('Asia/Bahrain');
$db = get_database_connection();
register_fixture_guard($db);
$passed = 0;
$failed = 0;
if (session_status() !== PHP_SESSION_ACTIVE) {
    $_SESSION = [];
}

function rv_account(PDO $db, int $id): array { return $db->query('SELECT * FROM accounts WHERE id = ' . $id)->fetch(); }
function rv_key(array $data = []): array { return $data + ['idempotency_key' => 'test-rv-' . bin2hex(random_bytes(10))]; }
function rv_try(callable $f): array
{
    try {
        return $f();
    } catch (EmployeeWorkflowError | RegisterReviewError $e) {
        return ['error' => $e->getMessage()];
    }
}
function rv_item(PDO $db, string $code): int { return (int) $db->query("SELECT id FROM items WHERE code = " . $db->quote($code))->fetchColumn(); }
function rv_sell(PDO $db, array $branch, string $code, string $method): array
{
    $id = rv_item($db, $code);
    $quote = employee_quote($branch, ['item_ids' => [$id]]);
    return rv_try(fn () => employee_checkout($branch, rv_key(['item_ids' => [$id], 'quote_key' => $quote['quote_key'], 'payment_method' => $method,
        'payment_reference' => $method === 'cash' ? '' : 'REF-' . $id])));
}
function rv_session(PDO $db, int $id): array { return $db->query('SELECT * FROM cash_register_sessions WHERE id = ' . $id)->fetch(); }
function rv_close(PDO $db, array $branch, int $session_id, int $delta, string $note = ''): array
{
    $sum = register_session_summary($db, rv_session($db, $session_id));
    return employee_register_close($branch, rv_key(['session_id' => $session_id, 'summary_key' => $sum['summary_key'],
        'counted_cash_bhd' => format_fils_as_bhd($sum['expected_cash_fils'] + $delta), 'note' => $note]));
}
function rv_notes(PDO $db, int $account, string $kind = ''): int
{
    $sql = 'SELECT COUNT(*) FROM notifications WHERE account_id = ' . $account . ($kind !== '' ? ' AND kind = ' . $db->quote($kind) : " AND kind LIKE 'register_%'");
    return (int) $db->query($sql)->fetchColumn();
}
function rv_raw_fails(PDO $db, string $sql): bool
{
    try {
        $db->exec($sql);
        return false;
    } catch (PDOException $e) {
        return str_contains($e->getMessage(), 'cannot be');
    }
}

$fx = null;
$sales_before = (int) $db->query('SELECT COUNT(*) FROM sales')->fetchColumn();
try {
    $fx = register_fixture_create($db, 6);
    $A = rv_account($db, $fx['accounts']['branchA']);
    $B = rv_account($db, $fx['accounts']['branchB']);
    $M = rv_account($db, $fx['accounts']['manager']);
    $M2 = rv_account($db, $fx['accounts']['manager2']);
    $OM = rv_account($db, $fx['accounts']['otherManager']);
    $shop = (int) $fx['shops']['main'];
    $itemsA = $fx['items']['A'];

    echo "1. A closing with a shortage notifies the managers once\n";
    $s1 = employee_register_open($A, rv_key(['opening_cash_bhd' => '100.000']))['session_id'];
    $sale1 = rv_sell($db, $A, $itemsA[0], 'cash');
    rv_sell($db, $A, $itemsA[1], 'card');
    employee_register_movement($A, rv_key(['kind' => 'cash_out', 'amount_bhd' => '10.000', 'reason' => 'Petty cash']));
    $sum1 = register_session_summary($db, rv_session($db, $s1));
    $close1_data = rv_key(['session_id' => $s1, 'summary_key' => $sum1['summary_key'], 'counted_cash_bhd' => format_fils_as_bhd($sum1['expected_cash_fils'] - 5000), 'note' => 'Short after counting twice']);
    $c1 = employee_register_close($A, $close1_data);
    check('closing r1 saved as a 5.000 shortage, pending review', $c1['result'] === 'shortage' && $c1['difference_fils'] === -5000 && $c1['revision'] === 1);
    $note1 = $db->query("SELECT kind, title_en, link FROM notifications WHERE account_id = {$M['id']} AND kind LIKE 'register_%'")->fetch();
    check('each manager gets one notification naming the shortage, linking to the statement', rv_notes($db, $M['id']) === 1 && rv_notes($db, $M2['id']) === 1
        && $note1['kind'] === 'register_discrepancy' && str_contains($note1['title_en'], '5.000 BHD shortage') && $note1['link'] === '/register-review.php?session=' . $s1);
    employee_register_close($A, $close1_data);   // the same request again
    check('the same closing request again does not duplicate the notification', rv_notes($db, $M['id']) === 1 && rv_notes($db, $M2['id']) === 1);
    check('the branch account and the other shop get nothing', rv_notes($db, $A['id']) === 0 && rv_notes($db, $OM['id']) === 0);
    $bell = list_notifications($M);
    check("the bell names the session's branch", ($bell[0]['branch_name_en'] ?? '') === 'Riffa branch');

    echo "\n2. Monitoring figures and filters\n";
    $today = register_business_date();
    $ov = register_monitor_overview($shop, null, $today, $today);
    check('overview: 1 awaiting review, 1 unresolved (shortage 5.000), period shortage 1', $ov['now']['pending'] === 1 && $ov['now']['unresolved'] === 1
        && $ov['now']['unresolved_shortage_fils'] === 5000 && $ov['period']['shortage'] === 1 && $ov['period']['shortage_fils'] === 5000);
    check('list "awaiting review" has the session; "approved" has none', register_review_list($shop, null, $today, $today, 'pending', 1)['total'] === 1
        && register_review_list($shop, null, $today, $today, 'approved', 1)['total'] === 0);
    check('branch filter: branch B has no session', register_review_list($shop, (int) $fx['branches']['B'], $today, $today, 'all', 1)['total'] === 0);
    check('the sidebar count for managers shows 1 register to review', notification_counts($M)['registers'] === 1);
    $tx = register_session_transactions($db, $s1);
    check('statement lists the 2 invoices of the session', count($tx['sales']) === 2);

    echo "\n3. Permissions and isolation\n";
    check('only managers have the review permission', account_can($M, 'register_review') && !account_can($A, 'register_review'));
    check('a branch account cannot decide', (rv_try(fn () => register_review_decide($A, $c1['closing_id'], 'approve', 'x'))['error'] ?? '') === 'FORBIDDEN');
    check("another shop's manager cannot see or decide it", register_session_detail($db, (int) $OM['shop_id'], null, $s1) === null
        && (rv_try(fn () => register_review_decide($OM, $c1['closing_id'], 'approve', 'x'))['error'] ?? '') === 'NOT_FOUND'
        && register_review_list((int) $OM['shop_id'], null, $today, $today, 'all', 1)['total'] === 0);

    echo "\n4. Reasons are required\n";
    check('approving a difference without a justification is refused', (rv_try(fn () => register_review_decide($M, $c1['closing_id'], 'approve', '  '))['error'] ?? '') === 'REGISTER_JUSTIFICATION_REQUIRED');
    check('returning without a reason is refused', (rv_try(fn () => register_review_decide($M, $c1['closing_id'], 'return', ''))['error'] ?? '') === 'REGISTER_RETURN_REASON_REQUIRED');
    check('nothing changed', rv_session($db, $s1)['status'] === 'closed');

    echo "\n5. Return for correction\n";
    $ret = register_review_decide($M, $c1['closing_id'], 'return', 'Please recount the 20 BHD notes');
    $r1 = $db->query('SELECT * FROM cash_register_closings WHERE id = ' . $c1['closing_id'])->fetch();
    check('session returned; revision 1 keeps its count and records the review', $ret['status'] === 'returned' && rv_session($db, $s1)['status'] === 'returned'
        && $r1['review_status'] === 'returned' && (int) $r1['reviewed_by'] === (int) $M['id'] && (int) $r1['counted_cash_fils'] === $sum1['expected_cash_fils'] - 5000);
    check('the branch account is notified once, linking to the correction', rv_notes($db, $A['id'], 'register_returned') === 1
        && $db->query("SELECT link FROM notifications WHERE account_id = {$A['id']} AND kind = 'register_returned'")->fetchColumn() === '/register.php?session=' . $s1 . '#close');
    $late = rv_sell($db, $A, $itemsA[2], 'cash');
    check('the returned shift is not reopened for sales (the sale is not added to it)', isset($late['sale_id'])
        && $db->query('SELECT register_session_id IS NULL FROM sales WHERE id = ' . $late['sale_id'])->fetchColumn() === true);
    check('a second decision on revision 1 is refused', (rv_try(fn () => register_review_decide($M2, $c1['closing_id'], 'approve', 'ok'))['error'] ?? '') === 'REGISTER_ALREADY_REVIEWED');

    echo "\n6. The database protects counts and reviewed records\n";
    check('counted cash of a closing cannot be changed', rv_raw_fails($db, "UPDATE cash_register_closings SET counted_cash_fils = counted_cash_fils + 1 WHERE id = {$c1['closing_id']}"));
    check('a reviewed closing cannot be changed (not even its review note)', rv_raw_fails($db, "UPDATE cash_register_closings SET review_note = 'edited' WHERE id = {$c1['closing_id']}"));
    check('the opening cash of a session cannot be changed', rv_raw_fails($db, "UPDATE cash_register_sessions SET opening_cash_fils = 1 WHERE id = {$s1}"));
    check('a returned session cannot be reopened for sales', rv_raw_fails($db, "UPDATE cash_register_sessions SET status = 'open' WHERE id = {$s1}"));

    echo "\n7. Corrected count (revision 2)\n";
    $c2 = rv_close($db, $A, $s1, 0);
    check('revision 2 saved (balanced), pending; revision 1 untouched', $c2['revision'] === 2 && $c2['result'] === 'balanced'
        && $db->query("SELECT review_status FROM cash_register_closings WHERE id = {$c1['closing_id']}")->fetchColumn() === 'returned');
    check('managers notified of the corrected count (one each, marked corrected)', rv_notes($db, $M['id']) === 2
        && $db->query("SELECT COUNT(*) FROM notifications WHERE account_id = {$M['id']} AND title_en LIKE '%(corrected count)%'")->fetchColumn() === 1);
    check('deciding the old revision is refused (a newer count exists)', (rv_try(fn () => register_review_decide($M, $c1['closing_id'], 'approve', 'x'))['error'] ?? '') === 'REGISTER_STALE_CLOSING');

    echo "\n8. Two managers deciding at the same moment\n";
    $config = load_config()['database'];
    $holder = new PDO("pgsql:host={$config['host']};port={$config['port']};dbname=" . $db->query('SELECT current_database()')->fetchColumn(),
        $config['user'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $holder->beginTransaction();   // manager 1 is deciding (holds the session) and approves
    $holder->exec("SELECT id FROM cash_register_sessions WHERE id = {$s1} FOR UPDATE");
    $holder->exec("UPDATE cash_register_closings SET review_status = 'approved', reviewed_by = {$M['id']}, reviewed_at = now(), review_note = 'checked' WHERE id = {$c2['closing_id']}");
    $holder->exec("UPDATE cash_register_sessions SET status = 'approved' WHERE id = {$s1}");
    $worker = tempnam(sys_get_temp_dir(), 'rvw') . '.php';
    file_put_contents($worker, '<?php chdir(' . var_export(dirname(__DIR__), true) . '); require "src/database.php"; require "src/cash_register_review.php";'
        . '$m = get_database_connection()->query("SELECT * FROM accounts WHERE id = ' . (int) $M2['id'] . '")->fetch();'
        . 'try { echo json_encode(register_review_decide($m, ' . (int) $c2['closing_id'] . ', "return", "second manager")); } catch (RegisterReviewError $e) { echo json_encode(["error" => $e->getMessage()]); }');
    $process = proc_open([PHP_BINARY, $worker], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    usleep(1500000);
    $waiting = proc_get_status($process)['running'];
    $holder->commit();
    $out = json_decode((string) stream_get_contents($pipes[1]), true) ?? [];
    proc_close($process);
    @unlink($worker);
    check('the second manager waits while the first decides', $waiting === true);
    check('then the second decision is refused: one decision only', ($out['error'] ?? '') === 'REGISTER_ALREADY_REVIEWED'
        && $db->query("SELECT review_status FROM cash_register_closings WHERE id = {$c2['closing_id']}")->fetchColumn() === 'approved');

    echo "\n9. Approving a difference with a justification; approved records are protected\n";
    $s2 = employee_register_open($A, rv_key(['opening_cash_bhd' => '50.000']))['session_id'];
    rv_sell($db, $A, $itemsA[3], 'cash');
    $c3 = rv_close($db, $A, $s2, 2000, 'Customer left change');
    check('closing with a 2.000 surplus', $c3['result'] === 'surplus');
    $ok = register_review_decide($M, $c3['closing_id'], 'approve', 'Change returned to the customer next day');
    check('approved with the justification recorded', $ok['status'] === 'approved'
        && $db->query("SELECT review_note FROM cash_register_closings WHERE id = {$c3['closing_id']}")->fetchColumn() === 'Change returned to the customer next day');
    check('the branch cannot submit another count for an approved session', (rv_try(fn () => rv_close($db, $A, $s2, 0))['error'] ?? '') === 'REGISTER_ALREADY_CLOSED');
    check('an approved session cannot be changed in the database', rv_raw_fails($db, "UPDATE cash_register_sessions SET status = 'closed' WHERE id = {$s2}"));
    check('approving a balanced closing needs no note', (function () use ($db, $A, $M, $itemsA) {
        $s = employee_register_open($A, rv_key(['opening_cash_bhd' => '20.000']))['session_id'];
        $c = rv_close($db, $A, $s, 0);
        return register_review_decide($M, $c['closing_id'], 'approve', '')['status'] === 'approved';
    })());

    echo "\n10. Monitoring: open overnight, unresolved difference\n";
    $s4 = employee_register_open($B, rv_key(['opening_cash_bhd' => '30.000']))['session_id'];
    $db->exec("UPDATE cash_register_sessions SET business_date = business_date - 1 WHERE id = {$s4}");   // opened "yesterday"
    register_monitor_sweep($shop, true);
    register_monitor_sweep($shop, true);   // twice: still one each
    check('open overnight: one notification for each manager and the branch, not repeated', rv_notes($db, $M['id'], 'register_overnight') === 1
        && rv_notes($db, $M2['id'], 'register_overnight') === 1 && rv_notes($db, $B['id'], 'register_overnight') === 1);
    $s5 = employee_register_open($A, rv_key(['opening_cash_bhd' => '40.000']))['session_id'];
    $c5 = rv_close($db, $A, $s5, -1500, 'Counted short');
    $before = rv_notes($db, $M['id'], 'register_discrepancy');
    register_monitor_sweep($shop, true, 0);   // reminder threshold 0 h (the database does not allow back-dating a closing)
    register_monitor_sweep($shop, true, 0);
    check('unresolved difference: one reminder per manager, not repeated', rv_notes($db, $M['id'], 'register_discrepancy') === $before + 1);
    $ov = register_monitor_overview($shop, null, $today, $today);
    check('overview: 1 open overnight, 1 awaiting review, 1 unresolved (1.500)', $ov['now']['overnight'] === 1 && $ov['now']['pending'] === 1
        && $ov['now']['unresolved'] === 1 && $ov['now']['unresolved_shortage_fils'] === 1500);
    check('sidebar count = awaiting review + open overnight = 2', notification_counts($M)['registers'] === 2);
    check('list filters: overnight 1, unresolved 1, approved today 3 (incl. the race test), shortage today 1',
        register_review_list($shop, null, $today, $today, 'overnight', 1)['total'] === 1 && register_review_list($shop, null, $today, $today, 'unresolved', 1)['total'] === 1
        && register_review_list($shop, null, $today, $today, 'approved', 1)['total'] === 3 && register_review_list($shop, null, $today, $today, 'shortage', 1)['total'] === 1);

    echo "\n11. Audit trail\n";
    $log = $db->query("SELECT action, COUNT(*) FROM activity_log WHERE shop_id = {$shop} AND action LIKE 'register_%' GROUP BY action")->fetchAll(PDO::FETCH_KEY_PAIR);
    check('activity log: returned 1, approved 2 (by the function), closed 5 (incl. the corrected count), opened 5, cash out 1',
        ($log['register_returned'] ?? 0) === 1 && ($log['register_approved'] ?? 0) === 2 && ($log['register_closed'] ?? 0) === 5
        && ($log['register_opened'] ?? 0) === 5 && ($log['register_cash_out'] ?? 0) === 1);
    $entry = $db->query("SELECT account_id, branch_id, details FROM activity_log WHERE shop_id = {$shop} AND action = 'register_returned'")->fetch();
    check("the return is logged under the manager, the session's branch and the reason", (int) $entry['account_id'] === (int) $M['id']
        && (int) $entry['branch_id'] === (int) $fx['branches']['A'] && str_contains($entry['details'], 'Please recount'));
} finally {
    if ($fx !== null) {
        register_fixture_clean($db, $fx);
    }
    check('all fixture data removed (sales back to the count before the test)', (int) $db->query('SELECT COUNT(*) FROM sales')->fetchColumn() === $sales_before);
}
print_summary_and_exit();
