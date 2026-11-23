<?php
/*
 * MUSAGH_MEMBER3_TESTS=1 MUSAGH_CONFIG_FILE=/tmp/musagh-m3-test.<random>/config.php php <this file>
 * Requires the private disposable cluster verified by member3_test_guard.php, with schema installed.
 * Commits marked fixtures to exercise independent workers and HTTP. Finally removes fixture rows/files;
 * sequences are not rewound. No production/development database or configuration is accepted.
 */
require_once __DIR__ . '/member3_test_guard.php';
require_once __DIR__ . '/../src/employee_inventory.php';
require_once __DIR__ . '/../src/support_attachments.php';
require_once __DIR__ . '/../src/approvals.php';
require_once __DIR__ . '/../src/support.php';
require_once __DIR__ . '/../src/dashboard.php';
require_once __DIR__ . '/../src/import_reader.php';

$db = member3_test_database();
date_default_timezone_set('Asia/Bahrain');

function m3_actor(PDO $db, int $id): array
{
    $s = $db->prepare('SELECT * FROM accounts WHERE id = :id'); $s->execute(['id' => $id]); return $s->fetch();
}
function m3_key(array $input): array { return $input + ['idempotency_key' => bin2hex(random_bytes(16))]; }
function m3_action(string $action, array $actor, array $data): array
{
    return match ($action) {
        'archive' => employee_archive_item($actor, $data), 'restore' => employee_archive_item($actor, $data, true),
        'edit' => update_item($actor, $data['item_id'], $data['new'], list_item_types((int) $actor['shop_id'])),
        'dispatch' => employee_dispatch($actor, $data), 'receive' => employee_receive($actor, $data),
        'issue' => employee_report_transfer_issue($actor, $data), 'reply' => employee_reply_support($actor, $data),
        'type' => create_item_type($actor, $data['ar'], $data['en']),
    };
}
if (($argv[1] ?? '') === '--worker') {
    $input = json_decode(base64_decode($argv[2]), true, 512, JSON_THROW_ON_ERROR);
    $db->exec("SET application_name = '" . $input['tag'] . "'"); // tag is generated below, never an HTTP value
    $actor = m3_actor($db, $input['actor']);
    echo "READY\n"; flush();
    try { echo json_encode(['ok' => m3_action($input['action'], $actor, $input['data'])], JSON_THROW_ON_ERROR); }
    catch (EmployeeWorkflowError $e) { echo json_encode(['error' => $e->getMessage()]); }
    exit;
}

$assertions = 0;
function m3_check(bool $ok, string $label): void
{
    global $assertions;
    if (!$ok) throw new RuntimeException($label);
    $assertions++; echo "PASS $label\n";
}
function m3_error(string $expected, callable $work): void
{
    try { $work(); } catch (EmployeeWorkflowError $e) { m3_check($e->getMessage() === $expected, "$expected rejected"); return; }
    throw new RuntimeException("Expected $expected");
}
function m3_worker(string $action, int $actor, array $data): array
{
    $tag = 'm3_' . bin2hex(random_bytes(5));
    $payload = base64_encode(json_encode(compact('tag', 'action', 'actor', 'data'), JSON_THROW_ON_ERROR));
    $process = proc_open([PHP_BINARY, __FILE__, '--worker', $payload], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]);
    if (trim((string) fgets($pipes[1])) !== 'READY') throw new RuntimeException('Worker startup failed');
    return compact('process', 'pipes', 'tag');
}
function m3_result(array $worker): array
{
    $out = stream_get_contents($worker['pipes'][1]); $err = stream_get_contents($worker['pipes'][2]);
    fclose($worker['pipes'][1]); fclose($worker['pipes'][2]);
    if (proc_close($worker['process']) !== 0 || $err !== '') throw new RuntimeException('Worker failed: ' . $err);
    return json_decode($out, true, 512, JSON_THROW_ON_ERROR);
}
function m3_wait_locked(PDO $db, string $tag): void
{
    $s = $db->prepare("SELECT EXISTS(SELECT 1 FROM pg_stat_activity WHERE application_name = :tag AND wait_event_type = 'Lock')");
    for ($i = 0; $i < 150; $i++) {
        $db->query('SELECT pg_stat_clear_snapshot()');
        $s->execute(['tag' => $tag]); if ($s->fetchColumn()) return; usleep(20000);
    }
    throw new RuntimeException('Worker did not reach the expected lock');
}
function m3_snapshot(PDO $db): array
{
    $result = [];
    foreach (['items', 'employee_operation_requests', 'activity_log', 'transfers', 'support_tickets', 'support_replies', 'support_screenshots'] as $table) {
        $result[$table] = $db->query("SELECT * FROM $table ORDER BY 1, 2")->fetchAll();
    }
    return $result;
}
function m3_rollback(PDO $db, callable $work): void
{
    $before = m3_snapshot($db);
    try {
        $_SERVER['REMOTE_ADDR'] = [];
        try { $work(); throw new RuntimeException('Expected injected audit failure'); }
        catch (TypeError $e) { /* get_client_ip() cannot return an array: fail at audit insertion */ }
    } finally { unset($_SERVER['REMOTE_ADDR']); }
    m3_check(m3_snapshot($db) === $before, 'audit failure rolls back domain changes and idempotency reservation');
}
function m3_item(PDO $db, array $actor, array $patch = []): array
{
    $id = employee_insert($db, 'items', $patch + ['code' => 'TEST-M3-' . bin2hex(random_bytes(6)), 'shop_id' => $actor['shop_id'],
        'branch_id' => $actor['branch_id'], 'item_type' => 'ring', 'karat' => 21, 'weight_mg' => 1000, 'cost_fils' => 40000,
        'making_basis' => 'per_item', 'making_value' => 2000, 'fees_fils' => 500, 'created_by' => $actor['id']]);
    return employee_item($db, $actor, $id);
}
function m3_http(array &$browser, string $path, $body = null, bool $csrf = true, bool $multipart = false, array $extra_headers = []): array
{
    global $base;
    $c = curl_init($base . $path);
    $headers = array_merge($csrf ? ['X-CSRF-Token: ' . ($browser['csrf'] ?? '')] : [], $extra_headers);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEFILE => $browser['cookies'],
        CURLOPT_COOKIEJAR => $browser['cookies'], CURLOPT_TIMEOUT => 15]);
    if ($body !== null) {
        curl_setopt($c, CURLOPT_POST, true);
        if (!$multipart) { $headers[] = 'Content-Type: application/json'; $body = json_encode($body); }
        curl_setopt($c, CURLOPT_POSTFIELDS, $body);
    }
    curl_setopt($c, CURLOPT_HTTPHEADER, $headers);
    $response = curl_exec($c);
    if ($response === false) throw new RuntimeException('Test HTTP request failed');
    $status = curl_getinfo($c, CURLINFO_RESPONSE_CODE); $size = curl_getinfo($c, CURLINFO_HEADER_SIZE); curl_close($c);
    if (!str_contains(substr($response, 0, $size), 'X-Musagh-Test-Database: ' . load_config()['database']['name'])) {
        throw new RuntimeException('HTTP target did not verify the disposable database identity');
    }
    $html = substr($response, $size);
    if (preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $html, $m)) $browser['csrf'] = $m[1];
    return ['status' => $status, 'body' => $html, 'json' => json_decode($html, true), 'headers' => substr($response, 0, $size)];
}

$shops = []; $actor_ids = []; $files = []; $server = null; $failed = false;
$root = dirname(load_config()['member3_test_data_dir']);
$base = load_config()['app_url'];
$password = bin2hex(random_bytes(12));
try {
    m3_check(str_starts_with($db->query('SELECT current_database()')->fetchColumn(), 'musagh_m3_test_'), 'private disposable database verified; development database never contacted');
    for ($i = 0; $i < 2; $i++) {
        $shops[] = employee_insert($db, 'shops', ['name_ar' => 'اختبار', 'name_en' => 'Member 3 fixture', 'cr_number' => 'TEST-M3-' . bin2hex(random_bytes(6)), 'status' => 'active']);
        $db->prepare('INSERT INTO shop_settings (shop_id) VALUES (:s)')->execute(['s' => $shops[$i]]);
    }
    $branches = [];
    foreach (['a' => 0, 'b' => 0, 'foreign' => 1, 'blocked' => 0] as $label => $owner) {
        $branches[$label] = employee_insert($db, 'branches', ['shop_id' => $shops[$owner], 'name_ar' => 'فرع', 'name_en' => $label]);
        $actor_ids[$label] = employee_insert($db, 'accounts', ['role' => 'branch', 'shop_id' => $shops[$owner], 'branch_id' => $branches[$label],
            'display_name_ar' => 'اختبار', 'display_name_en' => $label, 'email' => "$label-m3-" . bin2hex(random_bytes(5)) . '@musagh-test.invalid',
            'status' => 'active', 'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'can_sell' => 't',
            'can_register_inventory' => $label === 'blocked' ? 'f' : 't', 'can_transfer' => $label === 'blocked' ? 'f' : 't',
            'can_print_invoices' => 't', 'can_use_support' => $label === 'blocked' ? 'f' : 't']);
    }
    foreach (['manager', 'admin'] as $role) {
        $actor_ids[$role] = employee_insert($db, 'accounts', ['role' => $role, 'shop_id' => $role === 'manager' ? $shops[0] : null,
            'display_name_ar' => 'اختبار', 'display_name_en' => $role, 'email' => "$role-m3-" . bin2hex(random_bytes(5)) . '@musagh-test.invalid',
            'status' => 'active', 'password_hash' => password_hash($password, PASSWORD_DEFAULT)]);
    }
    [$a, $b, $foreign, $blocked, $manager, $admin] = array_map(fn ($key) => m3_actor($db, $actor_ids[$key]), ['a', 'b', 'foreign', 'blocked', 'manager', 'admin']);
    $rate_id = employee_insert($db, 'gold_rates', ['karat' => 24, 'currency' => 'BHD', 'unit' => 'g', 'price_per_unit_fils' => 48000,
        'source' => 'TEST-M3', 'provider_updated_at' => date('c')]);

    // Validation and registration remain atomic and repeatable.
    $row = ['type' => 'ring', 'karat' => '21', 'weight_g' => '1.000', 'cost_bhd' => '40.000'];
    $key = bin2hex(random_bytes(16));
    $registered = register_items($a, $branches['a'], [$row], $key);
    m3_check($registered['status'] === 200 && register_items($a, $branches['a'], [$row], $key) === $registered, 'registration and identical retry create one batch');
    m3_check(register_items($a, $branches['a'], [array_replace($row, ['weight_g' => '2'])], $key)['status'] === 409, 'registration key rejects changed payload');
    $context = get_item_check_context($shops[0]);
    foreach ([['karat' => '21KK'], ['weight_g' => '0'], ['weight_g' => '-1'], ['weight_g' => '1.0001'], ['weight_g' => '5000.001'],
        ['cost_bhd' => '1.0001'], ['cost_bhd' => '-1'], ['making_value' => []], ['supplier' => "bad\0text"], ['description_en' => str_repeat('x', 201)]] as $patch) {
        m3_check(isset(check_item_row(array_replace($row, $patch), $context)['errors']), 'invalid item values rejected: ' . array_key_first($patch));
    }
    m3_check(table_to_item_rows([['weight', 'weight_g'], ['1', '2']])['error'] === 'FILE_COLUMNS', 'ambiguous duplicate import headers rejected');
    m3_check(round_div(PHP_INT_MAX, 2) === 4611686018427387904 && round_div(PHP_INT_MIN, 2) === -4611686018427387904, 'money rounding handles integer boundaries without floats');

    $item = m3_item($db, $a);
    $new = check_item_row($row + ['description_en' => 'Updated'], $context)['item'];
    m3_check(isset(update_item($a, $item['id'], $new, [])['changed']), 'authorized edit succeeds');
    m3_check(update_item($foreign, $item['id'], $new, [])['error'] === 'NOT_FOUND', 'foreign-shop edit denied');
    m3_check(update_item($b, $item['id'], $new, [])['error'] === 'NOT_FOUND', 'other-branch edit denied');
    m3_check(update_item($blocked, $item['id'], $new, [])['error'] === 'NOT_FOUND', 'missing inventory permission denied');
    m3_check(update_item($a, $item['id'], $new + ['branch_id' => $branches['b']], [])['error'] === 'VALIDATION', 'item update cannot mass-assign location');
    $new['cost_fils'] = 1;
    update_item($a, $item['id'], $new, []);
    m3_check((int) employee_item($db, $a, $item['id'])['cost_fils'] === 40000, 'employee cannot write purchase cost');
    $db->beginTransaction(); $db->prepare('UPDATE items SET cost_fils = 54321 WHERE id = :id')->execute(['id' => $item['id']]);
    $worker = m3_worker('edit', $a['id'], ['item_id' => $item['id'], 'new' => $new]);
    m3_wait_locked($db, $worker['tag']); $db->commit(); $out = m3_result($worker);
    m3_check(isset($out['ok']['changed']) && (int) employee_item($db, $a, $item['id'])['cost_fils'] === 54321, 'locked employee edit preserves manager newer cost');
    $db->beginTransaction(); $db->prepare('SELECT id FROM items WHERE id = :id FOR UPDATE')->execute(['id' => $item['id']]);
    $worker = m3_worker('edit', $a['id'], ['item_id' => $item['id'], 'new' => $new]);
    m3_wait_locked($db, $worker['tag']);
    $db->prepare('UPDATE items SET branch_id = :b WHERE id = :id')->execute(['b' => $branches['b'], 'id' => $item['id']]);
    $db->commit(); $out = m3_result($worker);
    m3_check(($out['ok']['error'] ?? '') === 'NOT_FOUND', 'edit rechecks branch after lock wait');
    $permission_item = m3_item($db, $a);
    $db->beginTransaction(); $db->prepare('UPDATE accounts SET can_register_inventory = FALSE WHERE id = :id')->execute(['id' => $a['id']]);
    $worker = m3_worker('edit', $a['id'], ['item_id' => $permission_item['id'], 'new' => $new]);
    m3_wait_locked($db, $worker['tag']); $db->commit(); $out = m3_result($worker);
    m3_check(($out['ok']['error'] ?? '') === 'NOT_FOUND', 'edit reloads revoked permission instead of trusting stale account');
    $db->prepare('UPDATE accounts SET can_register_inventory = TRUE WHERE id = :id')->execute(['id' => $a['id']]);
    $db->beginTransaction(); $db->prepare('SELECT id FROM shops WHERE id = :id FOR UPDATE')->execute(['id' => $shops[0]]);
    $worker = m3_worker('edit', $a['id'], ['item_id' => $permission_item['id'], 'new' => $new]);
    m3_wait_locked($db, $worker['tag']);
    $db->prepare('UPDATE accounts SET can_register_inventory = FALSE WHERE id = :id')->execute(['id' => $a['id']]);
    $db->commit(); $out = m3_result($worker);
    m3_check(($out['ok']['error'] ?? '') === 'NOT_FOUND', 'manager shop/account lock order cannot deadlock employee authorization');
    $db->prepare('UPDATE accounts SET can_register_inventory = TRUE WHERE id = :id')->execute(['id' => $a['id']]);

    $type_suffix = bin2hex(random_bytes(5));
    $w1 = m3_worker('type', $a['id'], ['ar' => 'نوع-' . $type_suffix, 'en' => 'Name-' . $type_suffix]);
    $w2 = m3_worker('type', $b['id'], ['ar' => 'Name-' . $type_suffix, 'en' => 'نوع-' . $type_suffix]);
    $type_race = [m3_result($w1), m3_result($w2)];
    m3_check(count(array_filter($type_race, fn ($r) => isset($r['ok']['type']))) === 1
        && count(array_filter($type_race, fn ($r) => isset($r['ok']['errors']))) === 1, 'concurrent cross-language type duplicates serialized');

    $item = m3_item($db, $a); $data = m3_key(['item_id' => $item['id']]);
    m3_rollback($db, fn () => employee_archive_item($a, $data));
    $before_stock = get_inventory_summary($shops[0], $branches['a'])['available_count'];
    $db->beginTransaction(); $db->prepare('SELECT id FROM items WHERE id = :id FOR UPDATE')->execute(['id' => $item['id']]);
    $w1 = m3_worker('archive', $a['id'], $data); $w2 = m3_worker('archive', $a['id'], $data); $db->commit();
    $r1 = m3_result($w1); $r2 = m3_result($w2);
    m3_check($r1 == $r2 && $r1['ok']['status'] === 'archived', 'concurrent archive retry has one result');
    m3_check(get_inventory_summary($shops[0], $branches['a'])['available_count'] == $before_stock - 1, 'archived item excluded from available stock');
    m3_error('ITEM_NOT_AVAILABLE', fn () => employee_scan($a, ['code' => $item['code']]));
    m3_error('ITEM_NOT_AVAILABLE', fn () => employee_dispatch($a, m3_key(['item_id' => $item['id'], 'to_branch_id' => $branches['b']])));
    m3_error('ITEM_NOT_AVAILABLE', fn () => employee_checkout($a, m3_key(['item_ids' => [$item['id']], 'quote_key' => 'stale', 'payment_method' => 'cash'])));
    m3_error('NOT_FOUND', fn () => employee_archive_item($b, m3_key(['item_id' => $item['id']]), true));
    m3_error('FORBIDDEN', fn () => employee_archive_item($blocked, m3_key(['item_id' => $item['id']]), true));
    m3_check(employee_archive_item($a, m3_key(['item_id' => $item['id']]), true)['status'] === 'available', 'authorized restore returns item to available');
    $filters = ['branch_id' => null, 'status' => null, 'type' => null, 'karat' => null, 'search' => '', 'page' => 1];
    employee_archive_item($a, m3_key(['item_id' => $item['id']]));
    m3_check(!in_array($item['id'], array_column(list_items($a, $filters)['items'], 'id'))
        && in_array($item['id'], array_column(list_items($a, ['status' => 'archived'] + $filters)['items'], 'id')), 'archive hidden by default but retained in authorized archive filter');
    m3_check(list_items($a, ['page' => PHP_INT_MAX] + $filters)['total'] > 0, 'oversized inventory page safely clamps without SQL overflow');
    employee_archive_item($a, m3_key(['item_id' => $item['id']]), true);
    m3_error('IDEMPOTENCY_KEY_CONFLICT', fn () => employee_archive_item($a, array_replace($data, ['item_id' => $registered['body']['items'][0]['id']])));

    $sale_item = m3_item($db, $a); $quote = employee_quote($a, ['item_ids' => [$sale_item['id']]]);
    $sale_input = m3_key(['item_ids' => [$sale_item['id']], 'quote_key' => $quote['quote_key'], 'payment_method' => 'cash']);
    $sale = employee_checkout($a, $sale_input);
    m3_check(employee_checkout($a, $sale_input) === $sale, 'checkout retry preserves invoice');
    m3_error('ITEM_NOT_EDITABLE', fn () => employee_archive_item($a, m3_key(['item_id' => $sale_item['id']])));
    $invoice = employee_invoice($a, $sale['sale_id']); $line = $invoice['lines'][0];
    $returned = employee_request_return($a, m3_key(['sale_line_id' => $line['id'], 'reason' => 'Fixture return']));
    m3_error('RETURN_NOT_APPROVED', fn () => employee_refund($a, m3_key(['return_id' => $returned['return_id'], 'condition' => 'good', 'condition_confirmed' => true])));
    decide_return_request($manager, $returned['return_id'], true, 'Verified fixture return');
    $refund = employee_refund($a, m3_key(['return_id' => $returned['return_id'], 'condition' => 'good', 'condition_confirmed' => true]));
    m3_check($refund['refund_fils'] == $line['total_fils'], 'real manager decision permits original-price refund');
    m3_error('ITEM_HAS_DEPENDENCIES', fn () => employee_archive_item($a, m3_key(['item_id' => $sale_item['id']])));
    m3_check(employee_invoice($a, $sale['sale_id']) === $invoice, 'refund and archive rejection preserve invoice snapshot');

    // Photo removal failure preserves the previous file; a replay never deletes a newer replacement.
    $photo_item = m3_item($db, $a);
    if (!is_dir(get_photo_folder())) mkdir(get_photo_folder(), 0700, true);
    $photo_name = $photo_item['id'] . '-' . bin2hex(random_bytes(6)) . '.png';
    $photo_path = get_photo_folder() . '/' . $photo_name; $files[] = $photo_path;
    file_put_contents($photo_path, 'fixture photo');
    $db->prepare('UPDATE items SET photo_path = :p WHERE id = :id')->execute(['p' => $photo_name, 'id' => $photo_item['id']]);
    $remove = m3_key(['item_id' => $photo_item['id']]);
    m3_error('NOT_FOUND', fn () => employee_remove_item_photo($b, $remove));
    m3_rollback($db, fn () => employee_remove_item_photo($a, $remove));
    m3_check(is_file($photo_path) && employee_item($db, $a, $photo_item['id'])['photo_path'] === $photo_name, 'failed photo removal retains previous photo');
    employee_remove_item_photo($a, $remove);
    m3_check(!is_file($photo_path) && employee_item($db, $a, $photo_item['id'])['photo_path'] === null, 'photo removed from DB and retired after commit');
    $replacement = $photo_item['id'] . '-' . bin2hex(random_bytes(6)) . '.png';
    $files[] = get_photo_folder() . '/' . $replacement; file_put_contents(end($files), 'new fixture photo');
    set_item_photo($a, $photo_item, $replacement);
    employee_remove_item_photo($a, $remove);
    m3_check(is_file(get_photo_folder() . '/' . $replacement) && employee_item($db, $a, $photo_item['id'])['photo_path'] === $replacement,
        'photo removal replay does not unlink a newer replacement');

    // Transfer problems reach the actual manager service and cannot be bypassed by receipt.
    $transfer_item = m3_item($db, $a);
    $dispatch = employee_dispatch($a, m3_key(['item_id' => $transfer_item['id'], 'to_branch_id' => $branches['b']]));
    $issue_data = m3_key(['transfer_id' => $dispatch['transfer_id'], 'reason' => 'Wrong piece received']);
    m3_error('NOT_FOUND', fn () => employee_report_transfer_issue($a, $issue_data));
    m3_error('NOT_FOUND', fn () => employee_report_transfer_issue($foreign, $issue_data));
    m3_error('VALIDATION', fn () => employee_report_transfer_issue($b, m3_key(['transfer_id' => $dispatch['transfer_id'], 'reason' => []])));
    m3_rollback($db, fn () => employee_report_transfer_issue($b, $issue_data));
    $issue = employee_report_transfer_issue($b, $issue_data);
    m3_check(employee_report_transfer_issue($b, $issue_data) == $issue, 'transfer issue retry is idempotent');
    m3_error('TRANSFER_NOT_PENDING', fn () => employee_receive($b, m3_key(['transfer_id' => $dispatch['transfer_id']])));
    resolve_transfer_issue($manager, $dispatch['transfer_id'], 'received', 'Contents verified');
    m3_check(employee_item($db, $b, $transfer_item['id'])['status'] === 'available', 'manager resolves employee issue into destination stock');
    $race_item = m3_item($db, $a); $tr = employee_dispatch($a, m3_key(['item_id' => $race_item['id'], 'to_branch_id' => $branches['b']]));
    $db->beginTransaction(); $db->prepare('SELECT id FROM transfers WHERE id = :id FOR UPDATE')->execute(['id' => $tr['transfer_id']]);
    $w1 = m3_worker('receive', $b['id'], m3_key(['transfer_id' => $tr['transfer_id']]));
    $w2 = m3_worker('issue', $b['id'], m3_key(['transfer_id' => $tr['transfer_id'], 'reason' => 'Race issue']));
    $db->commit(); $race = [m3_result($w1), m3_result($w2)];
    m3_check(count(array_filter($race, fn ($r) => isset($r['ok']))) === 1 && count(array_filter($race, fn ($r) => ($r['error'] ?? '') === 'TRANSFER_NOT_PENDING')) === 1,
        'concurrent receipt versus issue has exactly one committed transition');

    $ticket = employee_create_support($a, m3_key(['subject' => '<script>subject</script>', 'description' => 'Fixture request']));
    $reply = m3_key(['ticket_id' => $ticket['ticket_id'], 'message' => '<script>reply</script>']);
    m3_error('NOT_FOUND', fn () => employee_reply_support($b, $reply));
    m3_error('FORBIDDEN', fn () => employee_reply_support($blocked, $reply));
    m3_error('VALIDATION', fn () => employee_reply_support($a, m3_key(['ticket_id' => $ticket['ticket_id'], 'message' => str_repeat('x', 2001)])));
    m3_rollback($db, fn () => employee_reply_support($a, $reply));
    $w1 = m3_worker('reply', $a['id'], $reply); $w2 = m3_worker('reply', $a['id'], $reply);
    m3_check(m3_result($w1) == m3_result($w2), 'concurrent employee reply retry creates one reply');
    add_admin_reply($admin, $ticket['ticket_id'], 'Administrator answer');
    m3_check(count(employee_support_detail($a, $ticket['ticket_id'])['replies']) === 2, 'employee reads own reply and real administrator answer');

    // Actual HTTP boundaries: sessions/CSRF, multipart upload, private attachment reads and XSS escaping.
    $log = $root . '/http.log';
    $probe = @stream_socket_server('tcp://127.0.0.1:55474', $errno, $errstr);
    if (!$probe) throw new RuntimeException('Test HTTP port already occupied; refusing an unknown server');
    fclose($probe);
    $server = proc_open([PHP_BINARY, '-d', 'upload_max_filesize=4M', '-d', 'post_max_size=5M', '-S', '127.0.0.1:55474', '-t', realpath(__DIR__ . '/../public'), __DIR__ . '/member3_test_router.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $unused);
    for ($i = 0; $i < 100; $i++) { $socket = @fsockopen('127.0.0.1', 55474, $errno, $errstr, 0.05); if ($socket) { fclose($socket); break; } usleep(20000); }
    $browsers = [];
    foreach (['a' => $a, 'b' => $b, 'foreign' => $foreign, 'admin' => $admin] as $label => $actor) {
        $cookies = tempnam($root, 'cookies-'); $files[] = $cookies; $browsers[$label] = ['cookies' => $cookies];
        m3_http($browsers[$label], '/index.php');
        m3_check(m3_http($browsers[$label], '/api/login.php', ['email' => $actor['email'], 'password' => $password])['status'] === 200, "$label HTTP session targets disposable app");
        m3_http($browsers[$label], '/account.php');
    }
    $browser = &$browsers['a'];
    $item_html = m3_http($browser, '/item.php?id=' . $item['id']);
    m3_check($item_html['status'] === 200 && str_contains($item_html['body'], 'id="item-archive-dialog"')
        && str_contains($item_html['body'], 'data-operation="item_archive"'), 'employee item page renders archive confirmation dialog');
    m3_check(m3_http($browser, '/labels.php?ids=' . $item['id'])['status'] === 200
        && m3_http($browser, '/labels.php?ids=' . $item['id'] . 'evil')['status'] === 400, 'labels accept authorized item and reject malformed identifier');
    m3_check(m3_http($browser, '/inventory.php?q[]=bad&status[]=bad&page=999999999999999999')['status'] === 200,
        'inventory query types and excessive page values are handled safely');
    $csv = $root . '/items.csv'; $files[] = $csv;
    file_put_contents($csv, "type,karat,weight_g,cost_bhd\nring,21,1,40\n");
    $import = m3_http($browser, '/api/inventory/read-import-file.php', ['file' => new CURLFile($csv, 'text/csv', 'items.csv')], true, true);
    m3_check($import['status'] === 200 && count($import['json']['rows']) === 1, 'authorized CSV import preflight validates rows without saving');
    $valid_png = $root . '/shot.png'; $files[] = $valid_png;
    file_put_contents($valid_png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j1ioAAAAASUVORK5CYII='));
    $upload = ['ticket_id' => $ticket['ticket_id'], 'idempotency_key' => bin2hex(random_bytes(16)), 'screenshot' => new CURLFile($valid_png, 'image/png', 'shot.png')];
    m3_check(m3_http($browser, '/api/support/upload-screenshot.php', $upload, false, true)['status'] === 403, 'screenshot upload requires CSRF');
    $s1 = m3_http($browser, '/api/support/upload-screenshot.php', $upload, true, true);
    m3_check($s1['status'] === 200, 'valid private screenshot upload');
    $s2 = m3_http($browser, '/api/support/upload-screenshot.php', $upload, true, true);
    m3_check($s1['json'] == $s2['json'] && count(list_support_screenshots($ticket['ticket_id'])) === 1, 'identical screenshot retry records once');
    $paths_before = glob(support_screenshot_folder() . '/*');
    $failure_upload = $upload; $failure_upload['idempotency_key'] = bin2hex(random_bytes(16));
    $snapshot = m3_snapshot($db);
    $failure = m3_http($browser, '/api/support/upload-screenshot.php', $failure_upload, true, true, ['X-M3-Audit-Failure: 1']);
    m3_check($failure['status'] === 500 && m3_snapshot($db) === $snapshot && glob(support_screenshot_folder() . '/*') === $paths_before,
        'screenshot audit failure rolls back attachment and cleans new file');
    $different = $root . '/different.png'; $files[] = $different;
    file_put_contents($different, file_get_contents($valid_png) . 'different content');
    $conflict = $upload; $conflict['screenshot'] = new CURLFile($different, 'image/png', 'other.png');
    m3_check(m3_http($browser, '/api/support/upload-screenshot.php', $conflict, true, true)['status'] === 409
        && glob(support_screenshot_folder() . '/*') === $paths_before, 'screenshot key conflict rejects changed contents and cleans unused file');
    $photo_url = '/support-screenshot.php?id=' . $s1['json']['attachment_id'];
    m3_check(m3_http($browser, $photo_url)['status'] === 200 && m3_http($browsers['admin'], $photo_url)['status'] === 200, 'owner and administrator can view private screenshot');
    m3_check(m3_http($browsers['b'], $photo_url)['status'] === 404 && m3_http($browsers['foreign'], $photo_url)['status'] === 404, 'attachment isolated from other branches and shops');
    $page = m3_http($browser, '/support.php?id=' . $ticket['ticket_id']);
    m3_check($page['status'] === 200 && !str_contains($page['body'], '<script>reply</script>') && str_contains($page['body'], '&lt;script&gt;reply&lt;/script&gt;'), 'employee conversation escapes stored markup');
    $invalid = $root . '/bad.png'; $files[] = $invalid; file_put_contents($invalid, '<script>not an image</script>');
    $bad_upload = ['ticket_id' => $ticket['ticket_id'], 'idempotency_key' => bin2hex(random_bytes(16)), 'screenshot' => new CURLFile($invalid, 'image/png', 'bad.png')];
    m3_check(m3_http($browser, '/api/support/upload-screenshot.php', $bad_upload, true, true)['status'] === 422, 'forged screenshot MIME rejected');
    $large = $root . '/large.png'; $files[] = $large; file_put_contents($large, str_repeat('x', MAX_PHOTO_BYTES + 1));
    $large_upload = ['ticket_id' => $ticket['ticket_id'], 'idempotency_key' => bin2hex(random_bytes(16)), 'screenshot' => new CURLFile($large, 'image/png', 'large.png')];
    $large_result = m3_http($browser, '/api/support/upload-screenshot.php', $large_upload, true, true);
    m3_check($large_result['status'] === 422 && $large_result['json']['error'] === 'FILE_TOO_LARGE', 'screenshot byte-size limit enforced on server');
    m3_check(m3_http($browser, '/api/employee.php', ['operation' => 'support_reply'] + $reply, false)['status'] === 403, 'employee mutations require CSRF');
    m3_check(m3_http($browser, '/api/employee.php', m3_key(['operation' => 'item_archive', 'item_id' => '1e3']))['status'] === 422, 'malformed direct API identifier rejected');
    change_ticket_status($admin, $ticket['ticket_id'], 'closed');
    m3_error('TICKET_CLOSED', fn () => employee_reply_support($a, m3_key(['ticket_id' => $ticket['ticket_id'], 'message' => 'Too late'])));
    $upload['idempotency_key'] = bin2hex(random_bytes(16));
    m3_check(m3_http($browser, '/api/support/upload-screenshot.php', $upload, true, true)['status'] === 409, 'closed ticket rejects new screenshot');
} catch (Throwable $error) {
    $failed = true; fwrite(STDERR, 'FAIL ' . $error->getMessage() . "\n");
} finally {
    if ($db->inTransaction()) $db->rollBack();
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    // Test IDs only; no wildcard fixture deletion and no global counter/settings restoration.
    foreach ($shops as $shop) {
        $s = $db->prepare('SELECT p.file_path FROM support_screenshots p JOIN support_tickets t ON t.id = p.ticket_id WHERE t.shop_id = :s'); $s->execute(['s' => $shop]);
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $path) $files[] = support_screenshot_folder() . '/' . basename($path);
        $db->prepare('DELETE FROM support_screenshots WHERE ticket_id IN (SELECT id FROM support_tickets WHERE shop_id = :s)')->execute(['s' => $shop]);
        $db->prepare('DELETE FROM support_replies WHERE ticket_id IN (SELECT id FROM support_tickets WHERE shop_id = :s)')->execute(['s' => $shop]);
        foreach (['support_tickets', 'transfers', 'return_requests', 'employee_operation_requests', 'inventory_registration_requests', 'activity_log'] as $table)
            $db->prepare("DELETE FROM $table WHERE shop_id = :s")->execute(['s' => $shop]);
        $db->prepare('DELETE FROM sale_lines WHERE sale_id IN (SELECT id FROM sales WHERE shop_id = :s)')->execute(['s' => $shop]);
        foreach (['sales', 'discount_approvals', 'items', 'invoice_counters', 'item_types', 'shop_settings', 'subscriptions'] as $table)
            $db->prepare("DELETE FROM $table WHERE shop_id = :s")->execute(['s' => $shop]);
        $db->prepare('DELETE FROM accounts WHERE shop_id = :s')->execute(['s' => $shop]);
        $db->prepare('DELETE FROM branches WHERE shop_id = :s')->execute(['s' => $shop]);
        $db->prepare('DELETE FROM shops WHERE id = :s')->execute(['s' => $shop]);
    }
    if (isset($actor_ids['admin'])) {
        $db->prepare('DELETE FROM activity_log WHERE account_id = :id')->execute(['id' => $actor_ids['admin']]);
        $db->prepare('DELETE FROM accounts WHERE id = :id')->execute(['id' => $actor_ids['admin']]);
    }
    if (isset($rate_id)) $db->prepare('DELETE FROM gold_rates WHERE id = :id')->execute(['id' => $rate_id]);
    foreach ($files as $file) if (is_file($file)) unlink($file);
    echo "Fixture cleanup completed\n";
}
echo "$assertions assertions passed; " . ($failed ? 'FAILED' : 'OK') . "\n";
exit($failed ? 1 : 0);
