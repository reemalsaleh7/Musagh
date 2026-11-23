<?php
/* Manager/branch route and workflow regression. Disposable database ONLY:
 * MUSAGH_MEMBER3_TESTS=1 MUSAGH_CONFIG_FILE=/tmp/musagh-m3-test.<random>/config.php php <this file>
 * Uses the guarded test router, committed marked fixtures and independent lock contenders.
 * Finally removes only fixture records/files and restores the billing policy it temporarily tests.
 */
require_once __DIR__ . '/member3_test_guard.php';
require_once __DIR__ . '/../src/employee_stock.php';
require_once __DIR__ . '/../src/support_attachments.php';
require_once __DIR__ . '/../src/approvals.php';
$db = member3_test_database();
date_default_timezone_set('Asia/Bahrain');

function ma_account(PDO $db, int $id): array
{
    $s = $db->prepare('SELECT * FROM accounts WHERE id = :id'); $s->execute(['id' => $id]); return $s->fetch();
}
if (($argv[1] ?? '') === '--worker') {
    $data = json_decode(base64_decode($argv[2]), true, 512, JSON_THROW_ON_ERROR);
    $_SESSION = ['active_branch_id' => $data['branch']];
    $db->exec("SET application_name = '" . $data['tag'] . "'");
    echo "READY\n"; flush();
    try { echo json_encode(employee_create_support(ma_account($db, $data['actor']), $data['input'])); }
    catch (EmployeeWorkflowError $e) { echo json_encode(['error' => $e->getMessage()]); }
    exit;
}
$passed = 0;
function ma_check(bool $ok, string $label): void
{
    global $passed; if (!$ok) throw new RuntimeException($label); $passed++; echo "PASS $label\n";
}
function ma_http(array &$browser, string $path, ?array $data = null, bool $csrf = true, bool $multipart = false, array $extra = []): array
{
    $c = curl_init(load_config()['app_url'] . $path);
    $headers = array_merge($csrf ? ['X-CSRF-Token: ' . ($browser['csrf'] ?? '')] : [], $extra);
    if ($data !== null) {
        curl_setopt($c, CURLOPT_POST, true);
        if (!$multipart) { $headers[] = 'Content-Type: application/json'; $data = json_encode($data); }
        curl_setopt($c, CURLOPT_POSTFIELDS, $data);
    }
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEFILE => $browser['cookies'], CURLOPT_COOKIEJAR => $browser['cookies'], CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => $headers, CURLOPT_COOKIE => 'musagh_lang=' . ($browser['lang'] ?? 'ar')]);
    $raw = curl_exec($c); if ($raw === false) throw new RuntimeException('HTTP test request failed');
    $status = curl_getinfo($c, CURLINFO_RESPONSE_CODE); $size = curl_getinfo($c, CURLINFO_HEADER_SIZE); curl_close($c);
    $head = substr($raw, 0, $size); $body = substr($raw, $size);
    if (!str_contains($head, 'X-Musagh-Test-Database: ' . load_config()['database']['name'])) throw new RuntimeException('Unknown HTTP database target');
    if (preg_match('/name="csrf-token" content="([a-f0-9]+)"/', $body, $m)) $browser['csrf'] = $m[1];
    preg_match('/^Location:\s*(\S+)/mi', $head, $location);
    return ['status' => $status, 'body' => $body, 'json' => json_decode($body, true), 'location' => $location[1] ?? null];
}
function ma_op(array &$browser, string $op, array $data = [], bool $csrf = true, array $headers = []): array
{
    return ma_http($browser, '/api/employee.php', ['operation' => $op] + $data, $csrf, false, $headers);
}
function ma_key(array $data): array { return $data + ['idempotency_key' => bin2hex(random_bytes(16))]; }
function ma_expect(array $result, int $status, string $label, ?string $error = null): array
{
    ma_check($result['status'] === $status && ($error === null || ($result['json']['error'] ?? null) === $error), $label);
    return $result['json'] ?? [];
}
function ma_item(PDO $db, int $shop, int $branch, int $actor): array
{
    $values = ['code' => 'MS-MA-' . bin2hex(random_bytes(5)), 'shop_id' => $shop, 'branch_id' => $branch,
        'item_type' => 'ring', 'description_ar' => 'خاتم تجريبي', 'description_en' => 'Route fixture ring', 'karat' => 21,
        'weight_mg' => 1000, 'cost_fils' => 42000, 'making_basis' => 'per_item', 'making_value' => 2000, 'created_by' => $actor];
    return ['id' => employee_insert($db, 'items', $values)] + $values;
}
function ma_worker(PDO $db, int $actor, int $branch): array
{
    $payload = ['actor' => $actor, 'branch' => $branch, 'tag' => 'ma_' . bin2hex(random_bytes(5)),
        'input' => ma_key(['subject' => 'Lock fixture', 'description' => 'Must not survive revoked access'])];
    $process = proc_open([PHP_BINARY, __FILE__, '--worker', base64_encode(json_encode($payload))],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (trim((string) fgets($pipes[1])) !== 'READY') throw new RuntimeException('Worker startup failed');
    $s = $db->prepare("SELECT EXISTS(SELECT 1 FROM pg_stat_activity WHERE application_name = :tag AND wait_event_type = 'Lock')");
    for ($i = 0; $i < 150; $i++) {
        $db->query('SELECT pg_stat_clear_snapshot()'); $s->execute(['tag' => $payload['tag']]);
        if ($s->fetchColumn()) return compact('process', 'pipes');
        usleep(20000);
    }
    proc_terminate($process); proc_close($process); throw new RuntimeException('Worker did not reach authorization lock');
}
function ma_worker_result(array $worker): array
{
    $out = stream_get_contents($worker['pipes'][1]); $err = stream_get_contents($worker['pipes'][2]);
    fclose($worker['pipes'][1]); fclose($worker['pipes'][2]);
    if (proc_close($worker['process']) !== 0 || $err !== '') throw new RuntimeException('Worker failed');
    return json_decode($out, true, 512, JSON_THROW_ON_ERROR);
}
$root = dirname(load_config()['member3_test_data_dir']); $shops = []; $files = []; $server = null; $worker = null; $failed = false;
$policy = $db->query('SELECT access_enforcement, grace_days FROM subscription_billing_settings WHERE id = 1')->fetch();
try {
    $password = bin2hex(random_bytes(16)); $ids = []; $branches = [];
    foreach (['own', 'foreign', 'empty'] as $label) {
        $shops[$label] = employee_insert($db, 'shops', ['name_ar' => 'متجر الاختبار', 'name_en' => 'Manager access fixture',
            'cr_number' => 'TEST-MA-' . bin2hex(random_bytes(5)), 'status' => 'active']);
        $db->prepare('INSERT INTO shop_settings (shop_id) VALUES (:shop)')->execute(['shop' => $shops[$label]]);
    }
    foreach (['a', 'b', 'blocked', 'inactive', 'foreign'] as $label) {
        $shop = $shops[$label === 'foreign' ? 'foreign' : 'own'];
        $branches[$label] = employee_insert($db, 'branches', ['shop_id' => $shop, 'name_ar' => 'فرع ' . $label,
            'name_en' => 'Branch ' . $label, 'is_active' => $label === 'inactive' ? 'f' : 't', 'discount_limit_bp' => 100]);
        $ids[$label] = employee_insert($db, 'accounts', ['role' => 'branch', 'shop_id' => $shop, 'branch_id' => $branches[$label],
            'display_name_ar' => 'الموظف', 'display_name_en' => $label, 'email' => $label . '-' . bin2hex(random_bytes(5)) . '@manager-test.invalid',
            'status' => 'active', 'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'can_sell' => $label === 'blocked' ? 'f' : 't', 'can_transfer' => $label === 'blocked' ? 'f' : 't',
            'can_register_inventory' => $label === 'blocked' ? 'f' : 't', 'can_use_support' => $label === 'blocked' ? 'f' : 't', 'can_print_invoices' => 't']);
    }
    foreach (['manager', 'foreign_manager', 'empty_manager', 'admin'] as $label) {
        $ids[$label] = employee_insert($db, 'accounts', ['role' => $label === 'admin' ? 'admin' : 'manager',
            'shop_id' => $label === 'admin' ? null : $shops[match ($label) { 'foreign_manager' => 'foreign', 'empty_manager' => 'empty', default => 'own' }],
            'display_name_ar' => 'المدير', 'display_name_en' => $label, 'email' => $label . '-' . bin2hex(random_bytes(5)) . '@manager-test.invalid',
            'status' => 'active', 'password_hash' => password_hash($password, PASSWORD_DEFAULT)]);
    }
    $manager = ma_account($db, $ids['manager']);
    $a = ma_item($db, $shops['own'], $branches['a'], $ids['a']);
    $b = ma_item($db, $shops['own'], $branches['b'], $ids['b']);
    $foreign = ma_item($db, $shops['foreign'], $branches['foreign'], $ids['foreign']);
    $rate = employee_insert($db, 'gold_rates', ['karat' => 24, 'currency' => 'BHD', 'unit' => 'g',
        'price_per_unit_fils' => 48000, 'source' => 'TEST-MANAGER-ACCESS', 'provider_updated_at' => date('c')]);
    $plan = employee_insert($db, 'subscription_plans', ['code' => 'test_ma_' . bin2hex(random_bytes(4))]);
    $version = employee_insert($db, 'subscription_plan_versions', ['plan_id' => $plan, 'version' => 1,
        'name_ar' => 'خطة تجريبية', 'name_en' => 'Fixture plan', 'modules' => '{"transfers":true,"customer_display":true}']);
    $s = $db->prepare('SELECT code FROM subscription_plans WHERE id=:id'); $s->execute(['id' => $plan]); $plan_code = $s->fetchColumn();
    foreach ($shops as $shop) employee_insert($db, 'subscriptions', ['shop_id' => $shop, 'plan' => $plan_code,
        'plan_version_id' => $version, 'start_date' => date('Y-m-d', time() - 86400), 'end_date' => date('Y-m-d', time() + 30 * 86400)]);
    $probe = @stream_socket_server('tcp://127.0.0.1:55474', $errno, $errstr); if (!$probe) throw new RuntimeException('Test HTTP port occupied'); fclose($probe);
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:55474', '-t', realpath(__DIR__ . '/../public'), __DIR__ . '/member3_test_router.php'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $root . '/manager-http.log', 'a'], 2 => ['file', $root . '/manager-http.log', 'a']], $unused);
    for ($i = 0; $i < 100; $i++) { $socket = @fsockopen('127.0.0.1', 55474, $errno, $errstr, .05); if ($socket) { fclose($socket); break; } usleep(20000); }
    $browsers = [];
    foreach ($ids as $label => $id) {
        if ($label === 'inactive') continue;
        $files[] = $cookie = tempnam($root, 'ma-cookie-'); $browsers[$label] = ['cookies' => $cookie];
        ma_http($browsers[$label], '/index.php'); $actor = ma_account($db, $id);
        ma_expect(ma_http($browsers[$label], '/api/login.php', ['email' => $actor['email'], 'password' => $password]), 200, "$label authenticates");
        ma_http($browsers[$label], '/account.php');
    }
    $m = &$browsers['manager']; $employee = &$browsers['a'];
    ma_expect(ma_http($m, '/api/set-active-branch.php', ['branch_id' => $branches['a']]), 200, 'manager selects own branch');
    $paths = ['/sales.php' => 'id="sale-checkout"', '/transfers.php' => 'data-operation="dispatch"', '/returns.php' => 'data-operation="return_request"',
        '/support.php' => 'data-operation="support_create"', '/invoices.php' => 'class="data-table"',
        '/inventory.php' => 'id="inventory-results"', '/inventory-new.php' => 'id="shared-details-form"', '/inventory-import.php' => 'id="import-form"',
        '/item.php?id=' . $a['id'] => 'id="photo-form"', '/item-edit.php?id=' . $a['id'] => 'id="item-edit-form"', '/labels.php?ids=' . $a['id'] => 'class="item-label"'];
    foreach (['manager', 'a'] as $label) foreach (['ar', 'en'] as $lang) {
        $browser = &$browsers[$label]; $browser['lang'] = $lang;
        foreach ($paths as $path => $marker) {
            $page = ma_http($browser, $path);
            ma_check($page['status'] === 200 && str_contains($page['body'], $marker)
                && !str_contains($page['body'], 'هذا القسم قيد الترحيل') && !str_contains($page['body'], 'This section is being migrated'), "$label $lang real page $path");
            ma_check(str_contains($page['body'], 'lang="' . $lang . '"') && str_contains($page['body'], 'dir="' . ($lang === 'ar' ? 'rtl' : 'ltr') . '"'), "$label $lang page direction $path");
        }
        $page = ma_http($browser, '/sales.php');
        foreach (['/sales.php', '/inventory.php', '/transfers.php', '/invoices.php', '/returns.php', '/support.php'] as $path)
            ma_check(str_contains($page['body'], 'href="' . $path . '" class="sidebar-link'), "$label $lang sidebar route $path");
        if ($label === 'manager') ma_check(str_contains($page['body'], 'href="/approvals.php" class="sidebar-link'), 'manager approval route retained');
    }
    unset($browser);
    foreach (['/sales.php', '/transfers.php', '/returns.php', '/support.php', '/inventory-new.php', '/inventory-import.php', '/item-edit.php?id=' . $a['id']] as $path)
        ma_expect(ma_http($browsers['blocked'], $path), 403, "permission denied page $path");
    foreach (['/sales.php', '/transfers.php', '/returns.php', '/support.php', '/invoices.php'] as $path)
        ma_expect(ma_http($browsers['admin'], $path), 403, "admin cannot enter shop workflow $path");
    ma_expect(ma_op($m, 'scan', ['code' => $a['code']], false), 403, 'manager API requires CSRF');
    ma_expect(ma_op($m, 'scan', ['code' => $a['code']]), 200, 'manager scans selected branch');
    ma_expect(ma_op($m, 'search', ['search' => $a['code']]), 200, 'manager searches selected branch');
    foreach ([$b, $foreign] as $item) ma_expect(ma_op($m, 'scan', ['code' => $item['code']]), 404, 'manager scan excludes another branch/shop', 'NOT_FOUND');
    foreach (['scan' => ['code' => $a['code']], 'dispatch' => ma_key(['item_id' => $a['id'], 'to_branch_id' => $branches['b']]),
        'support_create' => ma_key(['subject' => 'Denied', 'description' => 'Denied']), 'return_request' => ma_key(['sale_line_id' => 1, 'reason' => 'Denied'])] as $op => $data) {
        ma_expect(ma_op($browsers['blocked'], $op, $data), 403, "employee denied operation $op", 'FORBIDDEN');
        ma_expect(ma_op($browsers['admin'], $op, $data), 403, "admin denied operation $op", 'FORBIDDEN');
    }
    ma_expect(ma_http($m, '/api/set-active-branch.php', ['branch_id' => $branches['foreign']]), 404, 'manager cannot select foreign branch');
    ma_expect(ma_http($employee, '/api/set-active-branch.php', ['branch_id' => $branches['b']]), 403, 'employee cannot switch branch');
    ma_expect(ma_op($employee, 'scan', ['code' => $b['code'], 'branch_id' => $branches['b']]), 404, 'submitted branch cannot widen employee scope');

    $cart = ['item_ids' => [$a['id']], 'discount_bhd' => '0', 'payment_method' => 'cash'];
    foreach ([$b, $foreign] as $item) ma_expect(ma_op($m, 'quote', ['item_ids' => [$item['id']]]), 404,
        'manager quote excludes another branch/shop', 'NOT_FOUND');
    $quote = ma_expect(ma_op($m, 'quote', $cart), 200, 'manager receives actual server quote');
    $discount_cart = $cart + ['line_discounts' => [['item_id' => $a['id'], 'discount_bhd' => '5.000', 'scan_id' => 'managerRegression']]];
    $discount_quote = ma_expect(ma_op($m, 'quote', $discount_cart), 200, 'manager over-limit discount is priced');
    ma_check($discount_quote['needs_approval'] === true, 'manager branch workflow retains discount approval requirement');
    ma_expect(ma_op($m, 'checkout', ma_key($discount_cart + ['quote_key' => $discount_quote['quote_key']])), 409,
        'manager checkout cannot silently bypass above-limit approval', 'DISCOUNT_NEEDS_APPROVAL');
    $display = ma_expect(ma_http($m, '/api/customer-display/open.php', []), 200, 'manager customer display opens');
    $display_headers = ['X-Cashier-Context: ' . $display['context'], 'X-Cashier-Nonce: ' . $display['nonce'], 'X-Display-Seq: 1'];
    ma_expect(ma_op($m, 'quote', $cart, true, $display_headers), 200, 'manager quote integrates with customer display');
    $sale_data = ma_key($cart + ['quote_key' => $quote['quote_key']]);
    $sale = ma_expect(ma_op($m, 'checkout', $sale_data, true, array_merge(array_slice($display_headers, 0, 2), ['X-Display-Seq: 2'])), 200, 'manager checkout commits sale and invoice');
    ma_check(($sale['customer_display'] ?? '') === 'thank_you', 'manager checkout uses committed sale branch for display');
    ma_expect(ma_op($m, 'checkout', $sale_data), 200, 'manager checkout replay succeeds');
    $s = $db->prepare('SELECT account_id, branch_id FROM sales WHERE id=:id'); $s->execute(['id' => $sale['sale_id']]); $stored = $s->fetch();
    ma_check((int) $stored['account_id'] === $ids['manager'] && (int) $stored['branch_id'] === $branches['a'], 'sale retains manager identity and selected branch');
    foreach (['manager', 'a'] as $label) foreach (['ar', 'en'] as $lang) {
        $browsers[$label]['lang'] = $lang;
        foreach (['', '&print=1'] as $print) {
            $page = ma_http($browsers[$label], '/invoice.php?id=' . $sale['sale_id'] . $print);
            ma_check($page['status'] === 200 && str_contains($page['body'], 'invoice-document') && !str_contains($page['body'], 'هذا القسم قيد الترحيل'), "$label $lang invoice detail/print implemented");
        }
    }
    foreach (['b', 'foreign_manager'] as $label) ma_expect(ma_http($browsers[$label], '/invoice.php?id=' . $sale['sale_id']), 404, "$label cannot read unauthorized invoice");
    $s = $db->prepare('SELECT id FROM sale_lines WHERE sale_id=:id'); $s->execute(['id' => $sale['sale_id']]); $line = $s->fetchColumn();
    $ret = ma_expect(ma_op($m, 'return_request', ma_key(['sale_line_id' => (int) $line, 'reason' => 'Fixture return'])), 200, 'manager acting in branch requests return');
    $refund = ma_key(['return_id' => $ret['return_id'], 'condition' => 'good', 'condition_confirmed' => true]);
    ma_expect(ma_op($m, 'refund', $refund), 409, 'manager branch workflow cannot bypass return approval', 'RETURN_NOT_APPROVED');
    decide_return_request($manager, $ret['return_id'], true, 'Fixture condition verified');
    $refunded = ma_expect(ma_op($m, 'refund', $refund), 200, 'approved manager-operated refund completes');
    ma_check($refunded['refund_fils'] === $sale['total_fils'], 'refund preserves original paid amount');

    $move = ma_item($db, $shops['own'], $branches['a'], $ids['a']);
    ma_expect(ma_op($m, 'dispatch', ma_key(['item_id' => $move['id'], 'to_branch_id' => $branches['foreign']])), 404,
        'manager cannot dispatch outside shop', 'NOT_FOUND');
    $dispatch_data = ma_key(['item_id' => $move['id'], 'to_branch_id' => $branches['b']]);
    $dispatch = ma_expect(ma_op($m, 'dispatch', $dispatch_data), 200, 'manager dispatches selected-branch item');
    ma_expect(ma_op($m, 'dispatch', $dispatch_data), 200, 'manager dispatch retry is idempotent');
    ma_expect(ma_op($m, 'receive', ma_key(['transfer_id' => $dispatch['transfer_id']])), 404, 'source branch manager cannot confirm destination receipt');
    ma_expect(ma_http($m, '/api/set-active-branch.php', ['branch_id' => $branches['b']]), 200, 'manager changes to destination');
    ma_expect(ma_op($m, 'scan', ['code' => $b['code']]), 200, 'manager scan follows selected destination');
    $receive = ma_key(['transfer_id' => $dispatch['transfer_id']]);
    ma_expect(ma_op($m, 'receive', $receive), 200, 'destination manager receives transfer');
    ma_expect(ma_op($m, 'receive', $receive), 200, 'manager receipt retry is idempotent');
    ma_expect(ma_op($m, 'receive', ma_key(['transfer_id' => $dispatch['transfer_id']])), 409, 'duplicate receipt with new key denied', 'TRANSFER_NOT_PENDING');
    ma_expect(ma_op($employee, 'scan', ['code' => $move['code']]), 404, 'source employee cannot scan received item');

    $support_data = ma_key(['subject' => 'Manager conversation', 'description' => 'Fixture support']);
    ma_expect(ma_op($m, 'support_create', $support_data, true, ['X-M3-Audit-Failure: 1']), 500, 'manager audit failure rejects support transaction');
    $s = $db->prepare('SELECT count(*) FROM support_tickets WHERE account_id=:actor'); $s->execute(['actor' => $ids['manager']]);
    ma_check((int) $s->fetchColumn() === 0, 'rejected manager mutation leaves no partial ticket');
    $ticket = ma_expect(ma_op($m, 'support_create', $support_data), 200, 'manager creates own branch-context ticket');
    ma_expect(ma_op($m, 'support_create', $support_data), 200, 'manager support retry is idempotent');
    ma_expect(ma_op($m, 'support_reply', ma_key(['ticket_id' => $ticket['ticket_id'], 'message' => 'Manager reply'])), 200, 'manager replies to own ticket');
    employee_insert($db, 'support_replies', ['ticket_id' => $ticket['ticket_id'], 'account_id' => $ids['admin'], 'message' => 'Fixture administrator response']);
    $detail = ma_expect(ma_op($m, 'support_detail', ['ticket_id' => $ticket['ticket_id']]), 200, 'manager reads ticket conversation');
    ma_check(count($detail['replies']) === 2 && $detail['replies'][1]['role'] === 'admin', 'administrator response reaches manager conversation');
    foreach (['b', 'foreign_manager'] as $label) ma_expect(ma_op($browsers[$label], 'support_detail', ['ticket_id' => $ticket['ticket_id']]), 404, "$label cannot read another account ticket");
    $png = $root . '/manager-screenshot.png'; $files[] = $png;
    $chunk = static fn(string $type, string $bytes): string => pack('N', strlen($bytes)) . $type . $bytes . pack('N', crc32($type . $bytes));
    file_put_contents($png, "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 1, 1, 8, 2, 0, 0, 0)) . $chunk('IDAT', gzcompress("\x00\xc0\x90\x30")) . $chunk('IEND', ''));
    $upload = ma_key(['ticket_id' => (string) $ticket['ticket_id'], 'screenshot' => new CURLFile($png, 'image/png', 'fixture.png')]);
    $attachment = ma_expect(ma_http($m, '/api/support/upload-screenshot.php', $upload, true, true), 200, 'manager attaches private screenshot');
    ma_expect(ma_http($m, '/support-screenshot.php?id=' . $attachment['attachment_id']), 200, 'manager can read authorized private screenshot');
    ma_expect(ma_http($browsers['b'], '/support-screenshot.php?id=' . $attachment['attachment_id']), 404, 'employee cannot read manager screenshot');
    ma_expect(ma_http($m, '/api/set-active-branch.php', ['branch_id' => $branches['a']]), 200, 'manager returns to first branch');
    ma_expect(ma_op($m, 'support_create', $support_data), 409, 'saved retry key cannot move ticket into another branch', 'IDEMPOTENCY_KEY_CONFLICT');
    ma_expect(ma_op($m, 'support_detail', ['ticket_id' => $ticket['ticket_id']]), 404, 'manager branch context scopes ticket detail');

    foreach (['branch', 'account'] as $revoke) {
        $db->beginTransaction();
        $sql = $revoke === 'branch' ? 'UPDATE branches SET is_active=FALSE WHERE id=:id' : "UPDATE accounts SET status='disabled' WHERE id=:id";
        $db->prepare($sql)->execute(['id' => $revoke === 'branch' ? $branches['a'] : $ids['manager']]);
        $worker = ma_worker($db, $ids['manager'], $branches['a']); $db->commit();
        $out = ma_worker_result($worker); $worker = null;
        ma_check(($out['error'] ?? '') === ($revoke === 'branch' ? 'NO_ACTIVE_BRANCH' : 'FORBIDDEN'), "locked mutation rechecks revoked manager $revoke access");
        $sql = $revoke === 'branch' ? 'UPDATE branches SET is_active=TRUE WHERE id=:id' : "UPDATE accounts SET status='active' WHERE id=:id";
        $db->prepare($sql)->execute(['id' => $revoke === 'branch' ? $branches['a'] : $ids['manager']]);
    }
    ma_expect(ma_http($m, '/api/set-active-branch.php', ['branch_id' => $branches['inactive']]), 200, 'existing selector accepts own inactive branch');
    foreach (['/sales.php', '/transfers.php', '/returns.php', '/support.php', '/invoices.php'] as $path) {
        $page = ma_http($m, $path); ma_check($page['status'] === 403 && str_contains($page['body'], 'Select an active branch') && !str_contains($page['body'], 'This section is being migrated'), "inactive branch gives actionable error on $path");
    }
    ma_expect(ma_op($m, 'scan', ['code' => $a['code']]), 403, 'inactive selected branch blocks APIs', 'NO_ACTIVE_BRANCH');
    $page = ma_http($browsers['empty_manager'], '/sales.php');
    ma_check($page['status'] === 403 && !str_contains($page['body'], 'هذا القسم قيد الترحيل'), 'manager with no branches gets explicit prerequisite error');
    ma_expect(ma_http($m, '/api/set-active-branch.php', ['branch_id' => $branches['a']]), 200, 'restore manager branch');
    $db->prepare('UPDATE subscription_plan_versions SET modules=:modules WHERE id=:id')
        ->execute(['modules' => '{"transfers":false,"customer_display":true}', 'id' => $version]);
    foreach (['manager', 'a'] as $label) {
        ma_expect(ma_http($browsers[$label], '/transfers.php'), 403, "$label plan-disabled transfer page denied");
        ma_expect(ma_op($browsers[$label], 'dispatch', ma_key(['item_id' => $a['id'], 'to_branch_id' => $branches['b']])), 403, "$label plan-disabled transfer API denied", 'FORBIDDEN');
        ma_check(!str_contains(ma_http($browsers[$label], '/sales.php')['body'], 'href="/transfers.php" class="sidebar-link'), "$label plan-disabled transfer link hidden");
    }
    $db->exec("UPDATE subscription_billing_settings SET access_enforcement='restrict', grace_days=0 WHERE id=1");
    $db->prepare('UPDATE subscriptions SET start_date=current_date-20, end_date=current_date-10 WHERE shop_id=:shop')->execute(['shop' => $shops['own']]);
    foreach (['manager', 'a'] as $label) foreach (['/sales.php', '/transfers.php', '/returns.php', '/support.php', '/invoices.php', '/inventory.php'] as $path) {
        $page = ma_http($browsers[$label], $path);
        ma_check($page['status'] === 302 && $page['location'] === ($label === 'manager' ? '/subscription.php?restricted=1' : '/subscription-inactive.php'), "$label expired subscription restricts $path");
    }
    foreach (['manager', 'a'] as $label) ma_expect(ma_op($browsers[$label], 'scan', ['code' => $a['code']]), 403, "$label expired subscription restricts API", 'SUBSCRIPTION_INACTIVE');
    $s = $db->prepare("SELECT count(*) FROM activity_log WHERE account_id=:id AND branch_id IS NOT NULL AND action IN ('sale_completed','transfer_dispatched','ticket_created')");
    $s->execute(['id' => $ids['manager']]); ma_check((int) $s->fetchColumn() >= 3, 'manager workflow audit events retain real actor and branch');
} catch (Throwable $error) { $failed = true; fwrite(STDERR, 'FAIL ' . $error->getMessage() . "\n"); }
finally {
    if ($db->inTransaction()) $db->rollBack();
    if ($worker) { proc_terminate($worker['process']); proc_close($worker['process']); }
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    $db->prepare('UPDATE subscription_billing_settings SET access_enforcement=:access_enforcement, grace_days=:grace_days WHERE id=1')->execute($policy);
    foreach ($shops as $shop) {
        $s = $db->prepare('SELECT p.file_path FROM support_screenshots p JOIN support_tickets t ON t.id=p.ticket_id WHERE t.shop_id=:shop'); $s->execute(['shop' => $shop]);
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $name) if (preg_match('/^s-[a-f0-9]{32}\.png$/D', $name)) $files[] = support_screenshot_folder() . '/' . $name;
        foreach (['support_screenshots', 'support_replies'] as $table)
            $db->prepare("DELETE FROM $table WHERE ticket_id IN (SELECT id FROM support_tickets WHERE shop_id=:shop)")->execute(['shop' => $shop]);
        $db->prepare('DELETE FROM support_tickets WHERE shop_id=:shop')->execute(['shop' => $shop]);
        foreach (['customer_display_sessions', 'return_requests', 'transfers', 'discount_approvals', 'employee_operation_requests', 'inventory_registration_requests', 'activity_log'] as $table)
            $db->prepare("DELETE FROM $table WHERE shop_id=:shop")->execute(['shop' => $shop]);
        $db->prepare('DELETE FROM sale_lines WHERE sale_id IN (SELECT id FROM sales WHERE shop_id=:shop)')->execute(['shop' => $shop]);
        foreach (['sales', 'items', 'invoice_counters', 'subscription_notices', 'subscriptions', 'shop_settings', 'accounts', 'branches'] as $table)
            $db->prepare("DELETE FROM $table WHERE shop_id=:shop")->execute(['shop' => $shop]);
        $db->prepare('DELETE FROM shops WHERE id=:id')->execute(['id' => $shop]);
    }
    if (isset($ids['admin'])) { $db->prepare('DELETE FROM activity_log WHERE account_id=:id')->execute(['id' => $ids['admin']]); $db->prepare('DELETE FROM accounts WHERE id=:id')->execute(['id' => $ids['admin']]); }
    if (isset($version)) $db->prepare('DELETE FROM subscription_plan_versions WHERE id=:id')->execute(['id' => $version]);
    if (isset($plan)) $db->prepare('DELETE FROM subscription_plans WHERE id=:id')->execute(['id' => $plan]);
    if (isset($rate)) $db->prepare('DELETE FROM gold_rates WHERE id=:id')->execute(['id' => $rate]);
    foreach ($files as $file) if (is_file($file)) unlink($file);
    echo "Fixture cleanup and temporary server shutdown completed\n";
}
echo "$passed assertions passed; " . ($failed ? 'FAILED' : 'OK') . "\n";
exit($failed ? 1 : 0);
