<?php
/*
 * EMPLOYEE_TESTS=1 php musagh-php/tests/employee_workflows_test.php
 * --verify: only check the isolated target. Fixtures: two marked shops, their records,
 * one temporary gold-rate row, temporary files/processes. No external provider calls.
 * Finally removes only fixture rows/files. Sequence advances remain. --worker is internal.
 */
if (PHP_SAPI !== 'cli') { exit('CLI only'); }
require_once __DIR__ . '/../src/employee_stock.php';

function emp_db(): PDO
{
    if (getenv('EMPLOYEE_TESTS') !== '1') { throw new RuntimeException('EMPLOYEE_TESTS=1 required'); }
    if (getenv('MUSAGH_MEMBER3_TESTS') === '1') {
        require_once __DIR__ . '/member3_test_guard.php';
        return member3_test_database();
    }
    $d = load_config()['database'] ?? [];
    $data = getenv('HOME') . '/.local/share/musagh/postgresql18/data';
    $p = is_readable($data . '/postmaster.pid') ? file($data . '/postmaster.pid', FILE_IGNORE_NEW_LINES) : [];
    $pid = (int) ($p[0] ?? 0);
    $path = '/proc/' . $pid . '/cmdline';
    $process = $pid > 1 && is_readable($path) ? file_get_contents($path) : '';
    if (($d['host'] ?? '') !== '127.0.0.1' || (int) ($d['port'] ?? 0) !== 5433 || ($d['name'] ?? '') !== 'musagh'
        || ($d['user'] ?? '') !== 'musagh_app' || ($p[1] ?? '') !== $data || (int) ($p[3] ?? 0) !== 5433
        || !str_contains($process, '/usr/lib/postgresql/18/bin/postgres') || !str_contains($process, $data)) {
        throw new RuntimeException('Refusing unknown database/process');
    }
    $db = get_database_connection();
    $id = $db->query('SELECT host(inet_server_addr()) AS host, inet_server_port() AS port, current_database() AS name,
        current_user AS role, session_user AS session_role')->fetch();
    if ($id['host'] !== '127.0.0.1' || (int) $id['port'] !== 5433 || $id['name'] !== 'musagh'
        || $id['role'] !== 'musagh_app' || $id['session_role'] !== 'musagh_app') { throw new RuntimeException('Unexpected database identity'); }
    $db->exec("SET lock_timeout = '15s'"); $db->exec("SET statement_timeout = '20s'");
    return $db;
}
$passed = 0;
function emp_check(bool $ok, string $label): void
{
    global $passed;
    if (!$ok) { throw new RuntimeException($label); }
    $passed++; echo "PASS {$label}\n";
}
function emp_error(string $expected, callable $work): void
{
    try { $work(); } catch (EmployeeWorkflowError $e) { emp_check($e->getMessage() === $expected, $expected . ' rejected'); return; }
    throw new RuntimeException('Expected ' . $expected);
}
function emp_account(PDO $db, int $id): array
{
    $s = $db->prepare('SELECT * FROM accounts WHERE id = :id'); $s->execute(['id' => $id]); return $s->fetch();
}
function emp_key(array $data): array { return $data + ['idempotency_key' => bin2hex(random_bytes(16))]; }
function emp_item(PDO $db, array $actor, array $patch = []): array
{
    $values = $patch + ['code' => 'TEST-EMP-' . bin2hex(random_bytes(8)), 'shop_id' => $actor['shop_id'], 'branch_id' => $actor['branch_id'],
        'item_type' => 'ring', 'karat' => 21, 'weight_mg' => 1000, 'cost_fils' => 12345, 'making_basis' => 'per_gram',
        'making_value' => 2000, 'fees_fils' => 500, 'created_by' => $actor['id']];
    $id = employee_insert($db, 'items', $values); return employee_item($db, $actor, $id);
}
function emp_sale(array $a, array $item, array $extra = []): array
{
    $data = $extra + ['item_ids' => [(int) $item['id']], 'discount_bhd' => '0', 'payment_method' => 'cash', 'payment_reference' => '', 'customer_name' => '<script>customer</script>'];
    $q = employee_quote($a, $data); $data['quote_key'] = $q['quote_key']; return emp_key($data);
}
/** A sale whose ONE item has a discount (per-item discounts), with what a discount request needs: item and line key. */
function emp_discount_sale(array $a, array $item, string $bhd, string $scan = 'fixture1'): array
{
    $data = emp_sale($a, $item, ['line_discounts' => [['item_id' => (int) $item['id'], 'discount_bhd' => $bhd, 'scan_id' => $scan]]]);
    return $data + ['item_id' => (int) $item['id'], 'line_key' => employee_quote($a, $data)['lines'][0]['line_key']];
}
function emp_count(PDO $db, string $table, int $shop): int
{
    $s = $db->prepare("SELECT count(*) FROM {$table} WHERE shop_id = :shop"); $s->execute(['shop' => $shop]); return (int) $s->fetchColumn();
}
function emp_approve(PDO $db, string $table, int $id, int $manager): void
{
    $db->prepare("UPDATE {$table} SET status = 'approved', decided_by = :actor, decided_at = clock_timestamp(), decision_reason = 'Fixture approval' WHERE id = :id")
        ->execute(['actor' => $manager, 'id' => $id]);
}
function emp_work(string $operation, array $actor, array $data): array
{
    return match ($operation) {
        'checkout' => employee_checkout($actor, $data), 'dispatch' => employee_dispatch($actor, $data),
        'receive' => employee_receive($actor, $data), 'return_request' => employee_request_return($actor, $data),
        'refund' => employee_refund($actor, $data), 'support_create' => employee_create_support($actor, $data),
        'discount_request' => employee_request_discount($actor, $data),
    };
}

/** Fault injection after business writes: no fixture state or key may survive a failed audit. */
function emp_rollback(PDO $db, string $operation, array $actor, array $data): array
{
    $snapshot = function () use ($db, $actor): array {
        $state = [];
        foreach (['items', 'sales', 'transfers', 'return_requests', 'support_tickets', 'discount_approvals', 'employee_operation_requests', 'activity_log', 'invoice_counters'] as $table) {
            $s = $db->prepare("SELECT * FROM {$table} WHERE shop_id = :shop ORDER BY 1");
            $s->execute(['shop' => $actor['shop_id']]); $state[$table] = $s->fetchAll();
        }
        return $state;
    };
    $before = $snapshot(); $had_ip = array_key_exists('REMOTE_ADDR', $_SERVER); $ip = $_SERVER['REMOTE_ADDR'] ?? null; $caught = false;
    try { $_SERVER['REMOTE_ADDR'] = []; emp_work($operation, $actor, $data); }
    catch (TypeError $error) { $caught = true; }
    finally { if ($had_ip) { $_SERVER['REMOTE_ADDR'] = $ip; } else { unset($_SERVER['REMOTE_ADDR']); } }
    emp_check($caught && $snapshot() == $before, $operation . ' audit failure rolls back domain changes and retry key');
    $result = emp_work($operation, $actor, $data);
    emp_check($result !== [], $operation . ' succeeds with the same key after rollback');
    return $result;
}

$db = null; $shops = []; $rates = []; $files = []; $processes = []; $server = null; $failed = false;
/** Two workers must genuinely wait on a held row before it is released. */
function emp_race(PDO $db, string $operation, array $actor, array $data, string $lock_sql, array $lock_params, bool $same_key): array
{
    global $files, $processes;
    $db->beginTransaction(); $s = $db->prepare($lock_sql); $s->execute($lock_params);
    $markers = []; $outputs = [];
    for ($i = 0; $i < 2; $i++) {
        $payload = $files[] = tempnam(sys_get_temp_dir(), 'musagh-employee-');
        $markers[] = $files[] = tempnam(sys_get_temp_dir(), 'musagh-employee-');
        $outputs[] = $files[] = tempnam(sys_get_temp_dir(), 'musagh-employee-');
        $input = $data; if (!$same_key) { $input['idempotency_key'] = bin2hex(random_bytes(16)); }
        file_put_contents($payload, json_encode($input, JSON_THROW_ON_ERROR));
        $proc = proc_open([PHP_BINARY, __FILE__, '--worker', $operation, (string) $actor['id'], $payload, $markers[$i]],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $outputs[$i], 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($proc)) { throw new RuntimeException('Worker unavailable'); } $processes[] = $proc;
    }
    $waiting = false; $deadline = microtime(true) + 10;
    do {
        $pids = array_map(fn ($f) => (int) file_get_contents($f), $markers);
        if (min($pids) > 0) {
            $db->query('SELECT pg_stat_clear_snapshot()');
            $s = $db->prepare("SELECT count(*) FROM pg_stat_activity WHERE pid IN (?, ?) AND wait_event_type = 'Lock'"); $s->execute($pids);
            $waiting = (int) $s->fetchColumn() === 2;
        }
        if (!$waiting) { usleep(20000); }
    } while (!$waiting && microtime(true) < $deadline);
    emp_check($waiting, $operation . ' contenders wait on locks'); $db->rollBack();
    foreach ($processes as $i => $proc) { $exit = proc_close($proc); unset($processes[$i]); emp_check($exit === 0, $operation . ' worker exits cleanly'); }
    return array_map(fn ($f) => json_decode(file_get_contents($f), true, 512, JSON_THROW_ON_ERROR), $outputs);
}

try {
    $db = emp_db();
    if (($argv[1] ?? '') === '--verify') { echo "Verified isolated 127.0.0.1:5433 / musagh / musagh_app\n"; exit(0); }
    if (($argv[1] ?? '') === '--worker') {
        $actor = emp_account($db, (int) $argv[3]);
        file_put_contents($argv[5], (string) $db->query('SELECT pg_backend_pid()')->fetchColumn());
        try { $result = ['ok' => emp_work($argv[2], $actor, json_decode(file_get_contents($argv[4]), true, 512, JSON_THROW_ON_ERROR))]; }
        catch (EmployeeWorkflowError $e) { $result = ['error' => $e->getMessage()]; }
        echo json_encode($result, JSON_THROW_ON_ERROR); exit(0);
    }
    // Pure pricing regression: exact allocation, no negative/over-allocated line, stable ties.
    emp_check(allocate_discount([1, 1, 1, 1], 2) === [1, 1, 0, 0], 'discount rounding regression fixed');
    for ($n = 1; $n <= 8; $n++) {
        $subs = range(1, $n); $total = array_sum($subs);
        for ($d = 0; $d <= $total; $d++) {
            $shares = allocate_discount($subs, $d);
            if (array_sum($shares) !== $d || min($shares) < 0) { throw new RuntimeException('Allocation reconciliation'); }
            foreach ($shares as $i => $share) { if ($share > $subs[$i]) { throw new RuntimeException('Allocation exceeds line'); } }
        }
    }
    emp_check(true, 'all small-cart discount allocations reconcile within line bounds');
    emp_check(is_within_discount_limit(PHP_INT_MAX, PHP_INT_MAX, 10000)
        && !is_within_discount_limit(PHP_INT_MAX, PHP_INT_MAX, 9999)
        && is_within_discount_limit(intdiv(PHP_INT_MAX, 20), PHP_INT_MAX, 500)
        && !is_within_discount_limit(intdiv(PHP_INT_MAX, 20) + 1, PHP_INT_MAX, 500), 'discount thresholds stay exact beyond floating-point precision');
    $large = price_quote([['gold_fils' => 0, 'making_fils' => 1000000000000000, 'fees_fils' => 0, 'subtotal_fils' => 1000000000000000]],
        0, ['enabled' => true, 'base' => 'full', 'rate_bp' => 10000]);
    emp_check($large['totals']['vat_fils'] === 1000000000000000, 'VAT avoids overflowing intermediate products');
    $db->beginTransaction(); $suffix = bin2hex(random_bytes(8));
    foreach (['own', 'foreign'] as $label) {
        $shops[] = employee_insert($db, 'shops', ['name_ar' => 'محل اختبار', 'name_en' => 'Employee fixture', 'cr_number' => 'TEST-EMPLOYEE-' . $label . '-' . $suffix, 'status' => 'active']);
        $db->prepare('INSERT INTO shop_settings (shop_id, making_value, fees_default_fils) VALUES (:shop, 2000, 500)')->execute(['shop' => end($shops)]);
    }
    [$shop, $foreign_shop] = $shops; $actors = []; $password = bin2hex(random_bytes(16));
    foreach (['a' => $shop, 'b' => $shop, 'foreign' => $foreign_shop, 'blocked' => $shop] as $label => $owner) {
        $branch = employee_insert($db, 'branches', ['shop_id' => $owner, 'name_ar' => 'فرع ' . $label, 'name_en' => 'Branch ' . $label, 'discount_limit_bp' => 500]);
        $id = employee_insert($db, 'accounts', ['role' => 'branch', 'shop_id' => $owner, 'branch_id' => $branch, 'display_name_ar' => 'حساب ' . $label,
            'display_name_en' => 'Account ' . $label, 'email' => 'employee-' . $label . '-' . $suffix . '@musagh-test.invalid',
            'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'status' => 'active',
            'can_register_inventory' => 't', 'can_transfer' => $label === 'blocked' ? 'f' : 't', 'can_sell' => $label === 'blocked' ? 'f' : 't',
            'can_print_invoices' => $label === 'blocked' ? 'f' : 't', 'can_use_support' => $label === 'blocked' ? 'f' : 't']);
        $actors[$label] = emp_account($db, $id);
    }
    $managers = [];
    foreach ([$shop, $foreign_shop] as $owner) {
        $managers[$owner] = employee_insert($db, 'accounts', ['role' => 'manager', 'shop_id' => $owner,
            'display_name_ar' => 'مدير الاختبار', 'display_name_en' => 'Fixture manager',
            'email' => 'employee-manager-' . $owner . '-' . $suffix . '@musagh-test.invalid',
            'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'status' => 'active']);
    }
    $rates[] = employee_insert($db, 'gold_rates', ['karat' => 24, 'currency' => 'BHD', 'unit' => 'g', 'price_per_unit_fils' => 48000,
        'source' => 'TEST-EMPLOYEE-' . $suffix, 'provider_updated_at' => date('c')]);
    $db->commit(); [$a, $b, $foreign, $blocked] = [$actors['a'], $actors['b'], $actors['foreign'], $actors['blocked']];
    $item = emp_item($db, $a); $foreign_item = emp_item($db, $foreign);
    emp_check((int) employee_scan($a, ['code' => $item['code']])['item']['id'] === (int) $item['id'], 'authorized barcode resolves item');
    emp_error('NOT_FOUND', fn () => employee_scan($b, ['code' => $item['code']]));
    emp_error('NOT_FOUND', fn () => employee_scan($a, ['code' => $foreign_item['code']]));
    emp_error('FORBIDDEN', fn () => employee_scan($blocked, ['code' => $item['code']]));
    emp_check(count(employee_search($a, ['search' => $item['code']])['items']) === 1
        && employee_search($b, ['search' => $item['code']])['items'] === [], 'search stays in authorized branch');
    $q = employee_quote($a, ['item_ids' => [$item['id']], 'discount_bhd' => '0']);
    emp_check($q['totals']['gold_fils'] === 42000 && $q['totals']['making_fils'] === 2000
        && $q['totals']['vat_fils'] === 250 && $q['totals']['total_fils'] === 44750, 'server quote applies karat, weight, making, fees and value-add VAT');
    emp_check(!str_contains(json_encode($q), 'cost_fils'), 'quote does not expose purchase costs');
    emp_error('DUPLICATE_ITEM', fn () => employee_quote($a, ['item_ids' => [$item['id'], $item['id']]]));
    emp_error('VALIDATION', fn () => employee_quote($a, ['item_ids' => []]));
    emp_error('VALIDATION', fn () => employee_quote($a, ['item_ids' => [$item['id']], 'discount_bhd' => 5]));
    emp_error('INVOICE_DISCOUNT_UNSUPPORTED', fn () => employee_quote($a, ['item_ids' => [$item['id']], 'discount_bhd' => '5']));
    emp_error('DISCOUNT_EXCEEDS_SUBTOTAL', fn () => employee_quote($a, ['item_ids' => [$item['id']],
        'line_discounts' => [['item_id' => (int) $item['id'], 'discount_bhd' => '1000']]]));
    $db->prepare("UPDATE shop_settings SET tax_base = 'full' WHERE shop_id = :id")->execute(['id' => $shop]);
    emp_check(employee_quote($a, ['item_ids' => [$item['id']]])['totals']['vat_fils'] === 4450, 'configured full-value VAT applied');
    $db->prepare("UPDATE shop_settings SET tax_base = 'value_add' WHERE shop_id = :id")->execute(['id' => $shop]);
    $db->prepare("UPDATE gold_rates SET provider_updated_at = now() - interval '25 hours' WHERE id = :id")->execute(['id' => $rates[0]]);
    emp_error('RATE_STALE', fn () => employee_quote($a, ['item_ids' => [$item['id']]]));
    $db->prepare('UPDATE gold_rates SET provider_updated_at = now() WHERE id = :id')->execute(['id' => $rates[0]]);

    // Exact quote approval contract; decision writes below are fixtures, not application interfaces.
    $approval_item = emp_item($db, $a); $approved_data = emp_discount_sale($a, $approval_item, '5');
    emp_error('DISCOUNT_NEEDS_APPROVAL', fn () => employee_checkout($a, $approved_data));
    $request = emp_rollback($db, 'discount_request', $a, emp_key($approved_data));
    emp_approve($db, 'discount_approvals', $request['approval_id'], $managers[$foreign_shop]);
    $approved_data['approval_id'] = $request['approval_id'];
    emp_error('DISCOUNT_NEEDS_APPROVAL', fn () => employee_checkout($a, $approved_data));
    emp_approve($db, 'discount_approvals', $request['approval_id'], $managers[$shop]);
    $db->prepare('UPDATE items SET weight_mg = 1200 WHERE id = :id')->execute(['id' => $approval_item['id']]);
    $changed_approval = $approved_data;
    $changed_approval['quote_key'] = employee_quote($a, $changed_approval)['quote_key'];
    emp_error('DISCOUNT_NEEDS_APPROVAL', fn () => employee_checkout($a, $changed_approval));
    $db->prepare('UPDATE items SET weight_mg = 1000 WHERE id = :id')->execute(['id' => $approval_item['id']]);
    $approved_sale = employee_checkout($a, $approved_data);
    emp_check($approved_sale['sale_id'] > 0 && employee_quote($a, ['item_ids' => [$item['id']]])['needs_approval'] === false, 'approved discount permits sale; ordinary quote needs no approval');
    $s = $db->prepare('SELECT status FROM discount_approvals WHERE id = :id'); $s->execute(['id' => $request['approval_id']]);
    emp_check($s->fetchColumn() === 'used', 'discount approval consumed atomically');
    $approval_race_item = emp_item($db, $a);
    $approval_race_data = emp_discount_sale($a, $approval_race_item, '5');
    $race = emp_race($db, 'discount_request', $a, $approval_race_data,
        'SELECT id FROM items WHERE id = :id FOR UPDATE', ['id' => $approval_race_item['id']], false);
    emp_check(isset($race[0]['ok']) && $race[0] == $race[1], 'concurrent identical discount requests reuse the pending approval');
    $sale_data = emp_sale($a, $item); $sale = employee_checkout($a, $sale_data);
    emp_check(employee_checkout($a, $sale_data) == $sale, 'checkout retry returns original sale');
    emp_error('IDEMPOTENCY_KEY_CONFLICT', fn () => employee_checkout($a, array_replace($sale_data, ['customer_name' => 'Changed'])));
    emp_error('ITEM_NOT_AVAILABLE', fn () => employee_checkout($a, emp_key(array_diff_key($sale_data, ['idempotency_key' => true]))));
    $invoice = employee_invoice($a, $sale['sale_id']);
    emp_check($invoice['sale']['invoice_no'] == $sale['invoice_no'] && !array_key_exists('cost_fils', $invoice['lines'][0]), 'persisted invoice is accessible without cost disclosure');
    emp_error('NOT_FOUND', fn () => employee_invoice($b, $sale['sale_id']));
    emp_error('NOT_FOUND', fn () => employee_invoice($foreign, $sale['sale_id']));
    emp_error('FORBIDDEN', fn () => employee_invoice($blocked, $sale['sale_id'], true));
    $db->prepare("UPDATE branches SET name_en = 'Changed branch' WHERE id = :id")->execute(['id' => $a['branch_id']]);
    emp_check(employee_invoice($a, $sale['sale_id'])['sale']['branch_name_en'] === 'Branch a', 'invoice retains branch snapshot after settings change');
    $stale_item = emp_item($db, $a); $stale = emp_sale($a, $stale_item);
    $db->prepare('UPDATE items SET weight_mg = 1200 WHERE id = :id')->execute(['id' => $stale_item['id']]);
    emp_error('QUOTE_CHANGED', fn () => employee_checkout($a, $stale));
    $pay_item = emp_item($db, $a); $bad_pay = emp_sale($a, $pay_item, ['payment_method' => 'card']);
    emp_error('PAYMENT_INVALID', fn () => employee_checkout($a, $bad_pay));
    // Audit failure after sale writes must undo invoice counter, lines and item status.
    $rollback_item = emp_item($db, $a); $rollback = emp_sale($a, $rollback_item);
    $before = emp_count($db, 'sales', $shop); $_SERVER['REMOTE_ADDR'] = [];
    try { employee_checkout($a, $rollback); throw new RuntimeException('Expected audit failure'); }
    catch (TypeError $e) {} finally { unset($_SERVER['REMOTE_ADDR']); }
    emp_check(emp_count($db, 'sales', $shop) === $before && employee_item($db, $a, (int) $rollback_item['id'])['status'] === 'available', 'checkout audit failure rolls back all business writes');
    emp_check(employee_checkout($a, $rollback)['sale_id'] > 0, 'rolled-back checkout key can be retried');
    $race_item = emp_item($db, $a); $race_data = emp_sale($a, $race_item);
    $race = emp_race($db, 'checkout', $a, $race_data, 'SELECT id FROM items WHERE id = :id FOR UPDATE', ['id' => $race_item['id']], false);
    emp_check(count(array_filter($race, fn ($r) => isset($r['ok']))) === 1
        && count(array_filter($race, fn ($r) => ($r['error'] ?? '') === 'ITEM_NOT_AVAILABLE')) === 1, 'concurrent distinct checkout intents cannot double-sell');
    $retry_item = emp_item($db, $a); $retry_data = emp_sale($a, $retry_item);
    $race = emp_race($db, 'checkout', $a, $retry_data, 'SELECT id FROM items WHERE id = :id FOR UPDATE', ['id' => $retry_item['id']], true);
    emp_check($race[0] == $race[1] && isset($race[0]['ok']), 'concurrent identical checkout returns one sale');

    $moving = emp_item($db, $a); $dispatch = emp_key(['item_id' => $moving['id'], 'to_branch_id' => $b['branch_id'], 'note' => 'Fixture']);
    emp_error('SAME_BRANCH', fn () => employee_dispatch($a, emp_key(['item_id' => $moving['id'], 'to_branch_id' => $a['branch_id']])));
    emp_error('NOT_FOUND', fn () => employee_dispatch($a, emp_key(['item_id' => $moving['id'], 'to_branch_id' => $foreign['branch_id']])));
    emp_error('FORBIDDEN', fn () => employee_dispatch($blocked, $dispatch));
    $transfer = emp_rollback($db, 'dispatch', $a, $dispatch);
    emp_check(employee_dispatch($a, $dispatch) == $transfer && employee_item($db, $a, (int) $moving['id'])['status'] === 'in_transit', 'dispatch is atomic and retry-safe');
    emp_error('ITEM_NOT_AVAILABLE', fn () => employee_quote($a, ['item_ids' => [$moving['id']]]));
    emp_error('NOT_FOUND', fn () => employee_receive($a, emp_key(['transfer_id' => $transfer['transfer_id']])));
    emp_error('NOT_FOUND', fn () => employee_receive($foreign, emp_key(['transfer_id' => $transfer['transfer_id']])));
    $receive = emp_key(['transfer_id' => $transfer['transfer_id']]);
    $race = emp_race($db, 'receive', $b, $receive, 'SELECT id FROM transfers WHERE id = :id FOR UPDATE', ['id' => $transfer['transfer_id']], false);
    emp_check(count(array_filter($race, fn ($r) => isset($r['ok']))) === 1
        && employee_item($db, $b, (int) $moving['id'])['status'] === 'available', 'only destination receipt moves stock once to Available');
    emp_check(employee_records($foreign, 'transfers')['rows'] === [], 'transfer list excludes other shops');
    $extra_moving = emp_item($db, $a);
    $extra_transfer = employee_dispatch($a, emp_key(['item_id' => $extra_moving['id'], 'to_branch_id' => $b['branch_id']]));
    emp_rollback($db, 'receive', $b, emp_key(['transfer_id' => $extra_transfer['transfer_id']]));
    $dispatch_race_item = emp_item($db, $a);
    $race = emp_race($db, 'dispatch', $a, emp_key(['item_id' => $dispatch_race_item['id'], 'to_branch_id' => $b['branch_id']]),
        'SELECT id FROM items WHERE id = :id FOR UPDATE', ['id' => $dispatch_race_item['id']], false);
    emp_check(count(array_filter($race, fn ($r) => isset($r['ok']))) === 1, 'concurrent dispatches produce one transfer only');

    $line = $invoice['lines'][0];
    $return_input = emp_key(['sale_line_id' => $line['id'], 'reason' => 'Fixture reason']);
    emp_error('NOT_FOUND', fn () => employee_request_return($b, $return_input));
    $return = emp_rollback($db, 'return_request', $a, $return_input);
    emp_check(employee_request_return($a, $return_input) == $return && $return['paid_fils'] === (int) $line['total_fils'], 'return request snapshots original paid amount and replays safely');
    emp_error('RETURN_EXISTS', fn () => employee_request_return($a, emp_key(['sale_line_id' => $line['id'], 'reason' => 'Duplicate'])));
    $refund = emp_key(['return_id' => $return['return_id'], 'condition' => 'good', 'condition_confirmed' => true]);
    emp_error('RETURN_NOT_APPROVED', fn () => employee_refund($a, $refund));
    emp_approve($db, 'return_requests', $return['return_id'], $managers[$foreign_shop]);
    emp_error('RETURN_NOT_APPROVED', fn () => employee_refund($a, $refund));
    emp_approve($db, 'return_requests', $return['return_id'], $managers[$shop]);
    $db->prepare('UPDATE return_requests SET paid_fils = paid_fils + 1 WHERE id = :id')->execute(['id' => $return['return_id']]);
    emp_error('RETURN_INVALID', fn () => employee_refund($a, $refund));
    $db->prepare('UPDATE return_requests SET paid_fils = :paid WHERE id = :id')->execute(['paid' => $line['total_fils'], 'id' => $return['return_id']]);
    emp_error('CONDITION_REQUIRED', fn () => employee_refund($a, array_replace($refund, ['condition_confirmed' => false])));
    // A timely request may be processed later, using original amounts despite rate changes.
    $db->prepare("UPDATE sales SET created_at = now() - interval '96 hours' WHERE id = :id")->execute(['id' => $sale['sale_id']]);
    $db->prepare("UPDATE return_requests SET requested_at = now() - interval '95 hours' WHERE id = :id")->execute(['id' => $return['return_id']]);
    $db->prepare('UPDATE gold_rates SET price_per_unit_fils = 60000 WHERE id = :id')->execute(['id' => $rates[0]]);
    $refunded = emp_rollback($db, 'refund', $a, $refund);
    emp_check($refunded['refund_fils'] === (int) $line['total_fils'] && employee_item($db, $a, (int) $item['id'])['status'] === 'available', 'late processing refunds original price and restocks confirmed good item');
    emp_check(employee_refund($a, $refund) == $refunded, 'refund retry does not refund twice');
    emp_error('RETURN_NOT_APPROVED', fn () => employee_refund($a, emp_key(['return_id' => $return['return_id'], 'condition' => 'good', 'condition_confirmed' => true])));
    $expired_item = emp_item($db, $a); $expired_sale = employee_checkout($a, emp_sale($a, $expired_item));
    $expired_line = employee_invoice($a, $expired_sale['sale_id'])['lines'][0];
    $db->prepare("UPDATE sales SET created_at = now() - interval '73 hours' WHERE id = :id")->execute(['id' => $expired_sale['sale_id']]);
    emp_error('RETURN_WINDOW_EXPIRED', fn () => employee_request_return($a, emp_key(['sale_line_id' => $expired_line['id'], 'reason' => 'Late'])));
    $damaged_item = emp_item($db, $a); $damaged_sale = employee_checkout($a, emp_sale($a, $damaged_item));
    $damaged_line = employee_invoice($a, $damaged_sale['sale_id'])['lines'][0];
    $damaged_return = employee_request_return($a, emp_key(['sale_line_id' => $damaged_line['id'], 'reason' => 'Damaged']));
    emp_approve($db, 'return_requests', $damaged_return['return_id'], $managers[$shop]);
    $damage_refund = emp_key(['return_id' => $damaged_return['return_id'], 'condition' => 'damaged', 'condition_confirmed' => true]);
    $race = emp_race($db, 'refund', $a, $damage_refund, 'SELECT id FROM return_requests WHERE id = :id FOR UPDATE', ['id' => $damaged_return['return_id']], false);
    emp_check(count(array_filter($race, fn ($r) => isset($r['ok']))) === 1 && employee_item($db, $a, (int) $damaged_item['id'])['status'] === 'pending_inspection', 'concurrent refunds complete once; damaged item remains unavailable');
    emp_error('ITEM_NOT_AVAILABLE', fn () => employee_quote($a, ['item_ids' => [$damaged_item['id']]]));
    emp_check(employee_records($foreign, 'returns')['rows'] === [], 'returns list excludes other shops');
    $request_race_item = emp_item($db, $a);
    $request_race_sale = employee_checkout($a, emp_sale($a, $request_race_item));
    $request_race_line = employee_invoice($a, $request_race_sale['sale_id'])['lines'][0];
    $race = emp_race($db, 'return_request', $a, emp_key(['sale_line_id' => $request_race_line['id'], 'reason' => 'Concurrent']),
        'SELECT id FROM sale_lines WHERE id = :id FOR UPDATE', ['id' => $request_race_line['id']], false);
    emp_check(count(array_filter($race, fn ($r) => isset($r['ok']))) === 1, 'concurrent return requests produce one active request');

    $support_input = emp_key(['subject' => '<script>subject</script>', 'description' => 'Fixture support']);
    emp_error('FORBIDDEN', fn () => employee_create_support($blocked, $support_input));
    emp_error('VALIDATION', fn () => employee_create_support($a, emp_key(['subject' => '', 'description' => 'x'])));
    $ticket = emp_rollback($db, 'support_create', $a, $support_input);
    emp_check(employee_create_support($a, $support_input) == $ticket, 'support retry returns the same ticket');
    emp_error('NOT_FOUND', fn () => employee_support_detail($b, $ticket['ticket_id']));
    emp_error('NOT_FOUND', fn () => employee_support_detail($foreign, $ticket['ticket_id']));
    employee_insert($db, 'support_replies', ['ticket_id' => $ticket['ticket_id'], 'account_id' => $managers[$shop], 'message' => 'Fixture reply']);
    emp_check(employee_support_detail($a, $ticket['ticket_id'])['replies'][0]['message'] === 'Fixture reply'
        && employee_records($b, 'support')['rows'] === [], 'employee sees authorized replies, other branch does not');
    $race = emp_race($db, 'support_create', $a, emp_key(['subject' => 'Concurrent', 'description' => 'Fixture']),
        'SELECT id FROM accounts WHERE id = :id FOR UPDATE', ['id' => $a['id']], true);
    emp_check($race[0] == $race[1] && isset($race[0]['ok']), 'concurrent support submissions create one ticket');

    // HTTP/UI checks run only on a temporary private loopback PHP server using these fixtures.
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$socket) { throw new RuntimeException('Temporary HTTP test port unavailable'); }
    $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1); fclose($socket);
    $server_log = $files[] = tempnam(sys_get_temp_dir(), 'musagh-employee-');
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', realpath(__DIR__ . '/../public')],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $server_log, 'w'], 2 => ['file', $server_log, 'a']], $pipes);
    if (!is_resource($server)) { throw new RuntimeException('HTTP test server unavailable'); }
    $cookies = $files[] = tempnam(sys_get_temp_dir(), 'musagh-employee-');
    $http = function (string $path, ?array $data = null, string $csrf = '') use ($port, &$cookies): array {
        $curl = curl_init('http://127.0.0.1:' . $port . $path);
        $headers = [];
        if ($csrf !== '') { $headers[] = 'X-CSRF-Token: ' . $csrf; }
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_COOKIEJAR => $cookies,
            CURLOPT_COOKIEFILE => $cookies, CURLOPT_COOKIE => 'musagh_lang=en', CURLOPT_HTTPHEADER => $headers]);
        if ($data !== null) {
            $headers[] = 'Content-Type: application/json'; curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($data));
        }
        $body = curl_exec($curl); $status = curl_getinfo($curl, CURLINFO_HTTP_CODE); curl_close($curl);
        return ['status' => $status, 'body' => (string) $body, 'json' => json_decode((string) $body, true)];
    };
    $login = null;
    for ($i = 0; $i < 30; $i++) { $login = $http('/index.php'); if ($login['status'] === 200) { break; } usleep(50000); }
    preg_match('/name="csrf-token" content="([^"]+)"/', $login['body'], $match); $csrf = $match[1] ?? '';
    emp_check($csrf !== '', 'HTTP login provides CSRF token');
    $logged = $http('/api/login.php', ['email' => $a['email'], 'password' => $password], $csrf);
    emp_check($logged['status'] === 200, 'fixture branch signs into HTTP application'); $csrf = $logged['json']['csrf_token'];
    foreach (['sales.php', 'invoices.php', 'transfers.php', 'returns.php', 'support.php'] as $page) {
        $response = $http('/' . $page); emp_check($response['status'] === 200 && !str_contains($response['body'], 'being migrated'), $page . ' employee UI renders');
    }
    emp_check($http('/api/employee.php')['status'] === 405, 'employee API refuses GET');
    emp_check($http('/api/employee.php', ['operation' => 'quote'])['status'] === 403, 'employee API enforces CSRF');
    emp_check($http('/api/employee.php', ['operation' => 'approve'], $csrf)['status'] === 422, 'no manager approval operation exposed');
    $http_item = emp_item($db, $a);
    emp_check($http('/api/employee.php', ['operation' => 'scan', 'code' => $http_item['code']], $csrf)['status'] === 200, 'HTTP scan endpoint connected');
    $http_quote = $http('/api/employee.php', ['operation' => 'quote', 'item_ids' => [$http_item['id']]], $csrf);
    emp_check($http_quote['status'] === 200, 'HTTP quote endpoint connected');
    $http_input = emp_key(['operation' => 'checkout', 'item_ids' => [$http_item['id']], 'discount_bhd' => '0',
        'quote_key' => $http_quote['json']['quote_key'], 'payment_method' => 'cash', 'customer_name' => '<script>customer</script>']);
    $http_sale = $http('/api/employee.php', $http_input, $csrf);
    emp_check($http_sale['status'] === 200 && $http('/api/employee.php', $http_input, $csrf)['json'] == $http_sale['json'], 'HTTP checkout retries replay completed sale');
    $html = $http('/invoice.php?id=' . $http_sale['json']['sale_id']);
    emp_check($html['status'] === 200 && str_contains($html['body'], '&lt;script&gt;customer&lt;/script&gt;')
        && !str_contains($html['body'], '<script>customer</script>'), 'invoice snapshot renders and escapes customer text');
    emp_check($http('/invoice.php?id=' . employee_checkout($foreign, emp_sale($foreign, $foreign_item))['sale_id'])['status'] === 404, 'HTTP invoice denies foreign shop');
    $support_html = $http('/support.php?id=' . $ticket['ticket_id']);
    emp_check($support_html['status'] === 200 && str_contains($support_html['body'], '&lt;script&gt;subject&lt;/script&gt;'), 'support UI escapes stored subject and displays own request');
    $http_ticket_data = emp_key(['operation' => 'support_create', 'subject' => 'HTTP fixture', 'description' => 'Details']);
    $http_ticket = $http('/api/employee.php', $http_ticket_data, $csrf);
    emp_check($http_ticket['status'] === 200 && $http('/api/employee.php', $http_ticket_data, $csrf)['json'] == $http_ticket['json'], 'HTTP support creation is connected and retry-safe');
    emp_check($http('/api/employee.php', ['operation' => 'support_detail', 'ticket_id' => $http_ticket['json']['ticket_id']], $csrf)['status'] === 200, 'HTTP support detail is scoped and connected');
    $http_line = employee_invoice($a, $http_sale['json']['sale_id'])['lines'][0];
    $http_return = $http('/api/employee.php', emp_key(['operation' => 'return_request', 'sale_line_id' => $http_line['id'], 'reason' => 'HTTP fixture']), $csrf);
    emp_check($http_return['status'] === 200 && $http_return['json']['status'] === 'pending', 'HTTP employee return request is connected');
    emp_approve($db, 'return_requests', $http_return['json']['return_id'], $managers[$shop]);
    $http_refund = $http('/api/employee.php', emp_key(['operation' => 'refund', 'return_id' => $http_return['json']['return_id'],
        'condition' => 'needs_inspection', 'condition_confirmed' => true]), $csrf);
    emp_check($http_refund['status'] === 200 && $http_refund['json']['refund_fils'] === (int) $http_line['total_fils']
        && employee_item($db, $a, (int) $http_line['item_id'])['status'] === 'pending_inspection', 'HTTP uncertain-condition refund retains original price and unavailable stock');
    $http_move_item = emp_item($db, $a);
    $http_move = $http('/api/employee.php', emp_key(['operation' => 'dispatch', 'item_id' => $http_move_item['id'], 'to_branch_id' => $b['branch_id']]), $csrf);
    emp_check($http_move['status'] === 200, 'HTTP dispatch endpoint connected');
    emp_check($http('/api/employee.php', emp_key(['operation' => 'receive', 'transfer_id' => $http_move['json']['transfer_id']]), $csrf)['status'] === 404, 'HTTP source branch cannot receive its own dispatch');
    $db->prepare('UPDATE accounts SET can_use_support = FALSE WHERE id = :id')->execute(['id' => $a['id']]);
    emp_check($http('/api/employee.php', ['operation' => 'support_detail', 'ticket_id' => $ticket['ticket_id']], $csrf)['status'] === 403, 'permission revocation applies to an existing HTTP session');
    $db->prepare('UPDATE accounts SET can_use_support = TRUE WHERE id = :id')->execute(['id' => $a['id']]);
    $cookies = $files[] = tempnam(sys_get_temp_dir(), 'musagh-employee-');
    emp_check($http('/api/employee.php', ['operation' => 'quote'], '')['status'] === 401, 'unauthenticated employee API access denied');
    $login_b = $http('/index.php'); preg_match('/name="csrf-token" content="([^"]+)"/', $login_b['body'], $match);
    $login_b = $http('/api/login.php', ['email' => $b['email'], 'password' => $password], $match[1] ?? '');
    emp_check($login_b['status'] === 200, 'destination fixture signs in');
    $csrf_b = $login_b['json']['csrf_token'];
    $receipt_data = emp_key(['operation' => 'receive', 'transfer_id' => $http_move['json']['transfer_id']]);
    $receipt = $http('/api/employee.php', $receipt_data, $csrf_b);
    emp_check($receipt['status'] === 200 && $http('/api/employee.php', $receipt_data, $csrf_b)['json'] == $receipt['json'], 'HTTP destination receipt is connected and replay-safe');
} catch (Throwable $error) {
    $failed = true;
    fwrite(STDERR, $error instanceof PDOException ? "FAIL database operation (details withheld)\n" : 'FAIL ' . $error->getMessage() . "\n");
} finally {
    if ($db !== null && $db->inTransaction()) { $db->rollBack(); }
    foreach ($processes as $proc) { proc_terminate($proc); proc_close($proc); }
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    if ($db !== null && $shops !== []) {
        try {
            $db->beginTransaction();
            foreach ($shops as $owner) {
                $db->prepare('DELETE FROM support_replies WHERE ticket_id IN (SELECT id FROM support_tickets WHERE shop_id = :shop)')->execute(['shop' => $owner]);
                $db->prepare('DELETE FROM support_screenshots WHERE ticket_id IN (SELECT id FROM support_tickets WHERE shop_id = :shop)')->execute(['shop' => $owner]);
                foreach (['support_tickets', 'return_requests', 'transfers', 'activity_log', 'employee_operation_requests'] as $table) {
                    $db->prepare("DELETE FROM {$table} WHERE shop_id = :shop")->execute(['shop' => $owner]);
                }
                $db->prepare('DELETE FROM sale_lines WHERE sale_id IN (SELECT id FROM sales WHERE shop_id = :shop)')->execute(['shop' => $owner]);
                foreach (['sales', 'discount_approvals', 'items', 'invoice_counters', 'shop_settings'] as $table) {
                    $db->prepare("DELETE FROM {$table} WHERE shop_id = :shop")->execute(['shop' => $owner]);
                }
                $db->prepare('DELETE FROM login_attempts WHERE email IN (SELECT email FROM accounts WHERE shop_id = :shop)')->execute(['shop' => $owner]);
                $db->prepare('DELETE FROM accounts WHERE shop_id = :shop')->execute(['shop' => $owner]);
                $db->prepare('DELETE FROM branches WHERE shop_id = :shop')->execute(['shop' => $owner]);
                $db->prepare('DELETE FROM shops WHERE id = :shop')->execute(['shop' => $owner]);
            }
            foreach ($rates as $id) { $db->prepare('DELETE FROM gold_rates WHERE id = :id')->execute(['id' => $id]); }
            $db->commit(); echo "PASS fixtures cleaned\n";
        } catch (Throwable $cleanup) {
            $failed = true; if ($db->inTransaction()) { $db->rollBack(); } fwrite(STDERR, "FAIL fixture cleanup\n");
        }
    }
    foreach ($files as $file) { if (is_file($file)) { unlink($file); } }
}
echo "{$passed} assertions passed; " . ($failed ? 'FAILED' : 'OK') . "\n";
exit($failed ? 1 : 0);
