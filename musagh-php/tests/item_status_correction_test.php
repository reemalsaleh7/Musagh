<?php
/*
 * "Correct the item status" (an item marked sold by mistake) vs "Customer return" (src/approvals.php, migration 017).
 * Two separate paths, never mixed:
 *   correct_item_status   manager only, no 72-hour limit, reason optional, presence in the branch confirmed:
 *                         no sale -> available (no return, no register movement);
 *                         a sale  -> the sale record is cancelled (kind 'void', no refund method, no payout); an open
 *                                    shift loses the sale from its sales, a closed shift is not touched.
 *   manager_start_return  a real sale only, within 72 hours, refunded later by the branch (a real payout).
 *
 * ISOLATED TEST DATABASE ONLY: refuses to run unless the database name contains "test" and migration 017 is applied.
 *   C:\xampp\php\php.exe musagh-php/tests/item_status_correction_test.php
 * Runs the app's functions directly (no web server). Uses tests/cash_register_fixtures.php (its own shop, accounts
 * @musagh-test.invalid, items RGX-...) and removes everything at the end.
 */

require_once __DIR__ . '/test_helpers.php';
require_once __DIR__ . '/cash_register_fixtures.php';
require_once __DIR__ . '/../src/employee_stock.php';
require_once __DIR__ . '/../src/approvals.php';
require_once __DIR__ . '/../src/views/invoice_view.php';

date_default_timezone_set('Asia/Bahrain');
$db = get_database_connection();
register_fixture_guard($db);
if (!sale_void_ready()) {
    fwrite(STDERR, "Refusing to run: migration 017 is not applied to this test database.\n");
    exit(2);
}

function c_account(PDO $db, int $id): array
{
    return $db->query('SELECT * FROM accounts WHERE id = ' . $id)->fetch();
}

function c_key(array $data = []): array
{
    return $data + ['idempotency_key' => 'test-corr-' . bin2hex(random_bytes(10))];
}

function c_item(PDO $db, string $code): int
{
    $statement = $db->prepare('SELECT id FROM items WHERE code = :c');
    $statement->execute(['c' => $code]);
    return (int) $statement->fetchColumn();
}

function c_status(PDO $db, int $item_id): string
{
    return (string) $db->query('SELECT status FROM items WHERE id = ' . $item_id)->fetchColumn();
}

/** Sells one item for cash; returns the sale row. */
function c_sell(PDO $db, array $branch, int $item_id): array
{
    $quote = employee_quote($branch, ['item_ids' => [$item_id]]);
    employee_checkout($branch, c_key(['item_ids' => [$item_id], 'quote_key' => $quote['quote_key'], 'payment_method' => 'cash', 'payment_reference' => '']));
    return $db->query('SELECT s.*, l.id AS line_id FROM sales s JOIN sale_lines l ON l.sale_id = s.id WHERE l.item_id = ' . $item_id . ' ORDER BY s.id DESC LIMIT 1')->fetch();
}

/** Runs an operation; returns its result, or ['error' => CODE] when it is refused. */
function c_try(callable $operation): array
{
    try {
        return $operation();
    } catch (ApprovalError $error) {
        return ['error' => $error->getMessage()];
    } catch (EmployeeWorkflowError $error) {
        return ['error' => $error->getMessage()];
    }
}

function c_summary(PDO $db, array $branch): array
{
    return register_session_summary($db, register_open_session($db, (int) $branch['shop_id'], (int) $branch['branch_id']));
}

function c_log(PDO $db, string $action, string $type, int $id): array
{
    $statement = $db->prepare('SELECT details FROM activity_log WHERE action = :a AND record_type = :t AND record_id = :id ORDER BY id DESC');
    $statement->execute(['a' => $action, 't' => $type, 'id' => (string) $id]);
    return $statement->fetchAll(PDO::FETCH_COLUMN);
}

$fx = register_fixture_create($db, 5);
try {
    $manager = c_account($db, $fx['accounts']['manager']);
    $branch = c_account($db, $fx['accounts']['branchA']);
    $other_manager = c_account($db, $fx['accounts']['otherManager']);
    $codes = $fx['items']['A'];
    employee_register_open($branch, c_key(['opening_cash_bhd' => '100.000', 'opened_by_name' => 'Test cashier']));

    echo "A. Marked sold by mistake, no sale behind it\n";
    $a = c_item($db, $codes[0]);
    $db->exec("UPDATE items SET status = 'sold' WHERE id = {$a}");
    $returns_before = (int) $db->query("SELECT COUNT(*) FROM return_requests WHERE shop_id = {$fx['shops']['main']}")->fetchColumn();
    $sum_before = c_summary($db, $branch);
    check('presence in the branch must be confirmed', (c_try(fn () => correct_item_status($manager, $a, '', false, null))['error'] ?? '') === 'PRESENCE_NOT_CONFIRMED' && c_status($db, $a) === 'sold');
    check('a manager of another shop cannot correct it', isset(c_try(fn () => correct_item_status($other_manager, $a, '', true, null))['error']) && c_status($db, $a) === 'sold');
    check('a customer return is refused (nothing was sold)', (c_try(fn () => manager_start_return($manager, $a, 'x'))['error'] ?? '') === 'NO_SALE_LINKED');
    $done = c_try(fn () => correct_item_status($manager, $a, 'سُجّلت مباعة بالغلط عند الجرد', true, null));
    $log = c_log($db, 'item_status_corrected', 'item', $a);
    check('available again, no sale cancelled', ($done['sale_cancelled'] ?? null) === false && c_status($db, $a) === 'available');
    check('logged with old → new status and the reason', $log && str_contains($log[0], 'sold → available') && str_contains($log[0], 'الجرد'));
    check('no return row and no register movement',
        (int) $db->query("SELECT COUNT(*) FROM return_requests WHERE shop_id = {$fx['shops']['main']}")->fetchColumn() === $returns_before
        && c_summary($db, $branch) == $sum_before);
    check('a second correction is refused (not sold)', (c_try(fn () => correct_item_status($manager, $a, '', true, null))['error'] ?? '') === 'ITEM_NOT_SOLD');

    echo "B. The reason is optional\n";
    $b = c_item($db, $codes[1]);
    $db->exec("UPDATE items SET status = 'sold' WHERE id = {$b}");
    $done = c_try(fn () => correct_item_status($manager, $b, '', true, null));
    $log = c_log($db, 'item_status_corrected', 'item', $b);
    check('corrected without a reason', ($done['status'] ?? '') === 'available' && c_status($db, $b) === 'available');
    check('the log has no empty reason separator', $log && str_ends_with($log[0], 'sold → available'));

    echo "C. A real sale (cash, shift still open), sold 10 days ago\n";
    $c = c_item($db, $codes[2]);
    $sale = c_sell($db, $branch, $c);
    $db->exec("UPDATE sales SET created_at = now() - interval '10 days' WHERE id = {$sale['id']}");
    $n0 = c_summary($db, $branch);
    check('the sale is counted in the open shift', $n0['cash_sales_fils'] === (int) $sale['total_fils'] && $n0['expected_cash_fils'] === 100000 + (int) $sale['total_fils']);
    check('never just a status change when a sale is linked (SALE_LINKED)', (c_try(fn () => correct_item_status($manager, $c, '', true, null))['error'] ?? '') === 'SALE_LINKED' && c_status($db, $c) === 'sold');
    check('a wrong sale line is refused', (c_try(fn () => correct_item_status($manager, $c, '', true, (int) $sale['line_id'] + 999))['error'] ?? '') === 'SALE_LINKED');
    check('a customer return is past its 72 hours', (c_try(fn () => manager_start_return($manager, $c, 'x'))['error'] ?? '') === 'RETURN_WINDOW_EXPIRED');
    $done = c_try(fn () => correct_item_status($manager, $c, 'البيع سُجّل بالخطأ', true, (int) $sale['line_id']));
    $void = $db->query("SELECT * FROM return_requests WHERE sale_id = {$sale['id']}")->fetchAll();
    $n1 = c_summary($db, $branch);
    check('no 72-hour limit: the sale record is cancelled', ($done['sale_cancelled'] ?? false) === true && ($done['register'] ?? '') === 'open_shift' && c_status($db, $c) === 'available');
    check('a cancellation row: kind void, no refund method, linked to the open shift',
        count($void) === 1 && $void[0]['kind'] === 'void' && $void[0]['status'] === 'refunded' && $void[0]['refund_method'] === null
        && (int) $void[0]['register_session_id'] === (int) $sale['register_session_id']);
    check('register: no payout, the sale is off the shift, expected cash back to 100.000',
        $n1['cash_refunds_fils'] === 0 && $n1['refunds_count'] === 0 && $n1['voided_sales_fils'] === (int) $sale['total_fils'] && $n1['voided_count'] === 1
        && $n1['expected_cash_fils'] === 100000);
    check('logged: item status corrected and sale cancelled', c_log($db, 'item_status_corrected', 'item', $c) && c_log($db, 'sale_voided', 'return', (int) $void[0]['id']));
    check('the invoice stays and its line is marked cancelled', isset(invoice_voided_line_ids((int) $sale['id'])[(int) $sale['line_id']]));
    check('nothing was deleted (sale and line kept)', (int) $db->query("SELECT COUNT(*) FROM sale_lines WHERE sale_id = {$sale['id']}")->fetchColumn() === 1);

    echo "D. A sale in a closed shift\n";
    $d = c_item($db, $codes[3]);
    $sale = c_sell($db, $branch, $d);
    $db->exec("UPDATE cash_register_sessions SET status = 'closed', closed_at = now() WHERE id = {$sale['register_session_id']}");
    $done = c_try(fn () => correct_item_status($manager, $d, '', true, (int) $sale['line_id']));
    $void = $db->query("SELECT * FROM return_requests WHERE sale_id = {$sale['id']}")->fetch();
    check('cancelled, the closed shift is not touched', ($done['register'] ?? '') === 'not_changed' && $void && $void['register_session_id'] === null && c_status($db, $d) === 'available');

    echo "E. Customer return stays its own path\n";
    employee_register_open($branch, c_key(['opening_cash_bhd' => '50.000', 'opened_by_name' => 'Test cashier']));
    $e = c_item($db, $codes[4]);
    $sale = c_sell($db, $branch, $e);
    check('a return needs a reason', (c_try(fn () => manager_start_return($manager, $e, ''))['error'] ?? '') === 'REASON_REQUIRED');
    $started = c_try(fn () => manager_start_return($manager, $e, 'العميل أرجعها'));
    check('a pending/approved return blocks the correction (RETURN_PENDING)', (c_try(fn () => correct_item_status($manager, $e, '', true, (int) $sale['line_id']))['error'] ?? '') === 'RETURN_PENDING');
    $refund = c_try(fn () => employee_refund($branch, c_key(['return_id' => $started['id'] ?? 0, 'condition' => 'good', 'condition_confirmed' => true])));
    $row = $db->query('SELECT kind, refund_method FROM return_requests WHERE id = ' . (int) ($started['id'] ?? 0))->fetch();
    $n = c_summary($db, $branch);
    check('refunded by the branch as a real return (kind return, cash payout)', !isset($refund['error']) && $row && $row['kind'] === 'return' && $row['refund_method'] === 'cash'
        && $n['cash_refunds_fils'] === (int) $sale['total_fils'] && $n['voided_sales_fils'] === 0);
} finally {
    register_fixture_clean($db, $fx);
}
check('all test data was removed', (int) $db->query("SELECT COUNT(*) FROM shops WHERE id = " . (int) $fx['shops']['main'])->fetchColumn() === 0);
print_summary_and_exit();
