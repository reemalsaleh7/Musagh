<?php
/*
 * Run: MUSAGH_REGISTRATION_TESTS=1 php musagh-php/tests/inventory_registration_test.php
 * --verify performs only target verification. No HTTP server or provider calls are needed.
 * Fixtures are one uniquely named shop, its accounts/branches/settings/items/request records
 * and audit entries. Finally deletes only that shop's rows. Sequence advances remain.
 */
if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}
require_once __DIR__ . '/../src/inventory.php';
require_once __DIR__ . '/../src/import_reader.php';

function registration_test_database(): PDO
{
    if (getenv('MUSAGH_REGISTRATION_TESTS') !== '1') {
        throw new RuntimeException('Refusing fixture writes without MUSAGH_REGISTRATION_TESTS=1');
    }
    if (getenv('MUSAGH_MEMBER3_TESTS') === '1') {
        require_once __DIR__ . '/member3_test_guard.php';
        return member3_test_database();
    }
    $db = load_config()['database'] ?? [];
    if (($db['host'] ?? '') !== '127.0.0.1' || (int) ($db['port'] ?? 0) !== 5433
        || ($db['name'] ?? '') !== 'musagh' || ($db['user'] ?? '') !== 'musagh_app') {
        throw new RuntimeException('Refusing connection: unexpected configuration');
    }
    $data = getenv('HOME') . '/.local/share/musagh/postgresql18/data';
    $pid_file = is_readable($data . '/postmaster.pid') ? file($data . '/postmaster.pid', FILE_IGNORE_NEW_LINES) : [];
    $pid = (int) ($pid_file[0] ?? 0);
    $process_file = '/proc/' . $pid . '/cmdline';
    $process = $pid > 1 && is_readable($process_file) ? file_get_contents($process_file) : '';
    if (($pid_file[1] ?? '') !== $data || (int) ($pid_file[3] ?? 0) !== 5433
        || !str_contains($process, '/usr/lib/postgresql/18/bin/postgres') || !str_contains($process, $data)) {
        throw new RuntimeException('Refusing connection: isolated cluster process not verified');
    }
    $pdo = get_database_connection();
    $identity = $pdo->query('SELECT host(inet_server_addr()) AS address, inet_server_port() AS port,
                                   current_database() AS name, current_user AS role, session_user AS session_role')->fetch();
    if ($identity['address'] !== '127.0.0.1' || (int) $identity['port'] !== 5433 || $identity['name'] !== 'musagh'
        || $identity['role'] !== 'musagh_app' || $identity['session_role'] !== 'musagh_app') {
        throw new RuntimeException('Refusing writes: unexpected server identity');
    }
    $pdo->exec("SET lock_timeout = '15s'");
    $pdo->exec("SET statement_timeout = '20s'");
    return $pdo;
}

$passed = 0;
function registration_check(bool $condition, string $description): void
{
    global $passed;
    if (!$condition) {
        throw new RuntimeException($description);
    }
    $passed++;
    echo "PASS {$description}\n";
}

function registration_rows(): array
{
    return [
        ['type' => 'ring', 'karat' => '21', 'weight_g' => '3', 'cost_bhd' => '100'],
        ['type' => 'bracelet', 'karat' => '22', 'weight_g' => '4', 'cost_bhd' => '150'],
    ];
}

function registration_insert(PDO $db, string $sql, array $params): int
{
    $statement = $db->prepare($sql . ' RETURNING id');
    $statement->execute($params);
    return (int) $statement->fetchColumn();
}

function registration_account(PDO $db, int $id): array
{
    $statement = $db->prepare('SELECT * FROM accounts WHERE id = :id');
    $statement->execute(['id' => $id]);
    return $statement->fetch();
}

function registration_counts(PDO $db, int $shop): array
{
    $counts = [];
    foreach (['items', 'inventory_registration_requests', 'activity_log'] as $table) {
        $statement = $db->prepare("SELECT count(*) FROM {$table} WHERE shop_id = :shop");
        $statement->execute(['shop' => $shop]);
        $counts[] = (int) $statement->fetchColumn();
    }
    return $counts;
}

$db = null;
$shop = null;
$workers = [];
$temporary_files = [];
$failed = false;
$worker = ($argv[1] ?? '') === '--worker';
try {
    $db = registration_test_database();
    if (($argv[1] ?? '') === '--verify') {
        echo "Verified isolated PostgreSQL: 127.0.0.1:5433 / musagh / musagh_app\n";
        exit(0);
    }
    if ($worker) {
        $account = registration_account($db, (int) $argv[2]);
        file_put_contents($argv[5], (string) $db->query('SELECT pg_backend_pid()')->fetchColumn());
        $result = register_items($account, (int) $argv[3], registration_rows(), $argv[4], true);
        file_put_contents($argv[6], json_encode($result, JSON_THROW_ON_ERROR));
        exit($result['status'] === 200 ? 0 : 1);
    }

    $suffix = bin2hex(random_bytes(8));
    $db->beginTransaction();
    $shop = registration_insert($db,
        "INSERT INTO shops (name_ar, name_en, cr_number, status) VALUES ('Registration test', 'Registration test', :cr, 'active')",
        ['cr' => 'TEST-REGISTRATION-' . $suffix]);
    $db->prepare('INSERT INTO shop_settings (shop_id) VALUES (:shop)')->execute(['shop' => $shop]);
    $accounts = [];
    foreach (['a', 'b'] as $label) {
        $branch = registration_insert($db,
            "INSERT INTO branches (shop_id, name_ar, name_en) VALUES (:shop, 'Registration test', 'Registration test')", ['shop' => $shop]);
        $id = registration_insert($db,
            "INSERT INTO accounts (role, shop_id, branch_id, display_name_ar, display_name_en, email, password_hash, status, can_register_inventory)
             VALUES ('branch', :shop, :branch, 'Registration test', 'Registration test', :email, :hash, 'active', TRUE)",
            ['shop' => $shop, 'branch' => $branch, 'email' => 'registration-' . $label . '-' . $suffix . '@musagh-test.invalid',
             'hash' => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT)]);
        $accounts[] = registration_account($db, $id);
    }
    $db->commit();
    [$actor, $other] = $accounts;
    $branch = (int) $actor['branch_id'];
    $rows = registration_rows();
    $key = bin2hex(random_bytes(16));
    registration_check(register_items($actor, $branch, $rows, '')['status'] === 422, 'missing key rejected');
    registration_check(register_items($actor, $branch, $rows, 'invalid')['status'] === 422, 'invalid key rejected');
    $first = register_items($actor, $branch, $rows, $key, true);
    registration_check($first['status'] === 200 && count($first['body']['items']) === 2, 'Quick Entry batch succeeds');
    registration_check(registration_counts($db, $shop) === [2, 1, 2], 'one durable request, two items and two audit entries');
    registration_check(count(array_unique(array_column($first['body']['items'], 'code'))) === 2
        && preg_match('/^MS-[0-9]+$/', $first['body']['items'][0]['code']) === 1, 'item code format and uniqueness preserved');
    $states = $db->prepare('SELECT DISTINCT status FROM items WHERE shop_id = :shop');
    $states->execute(['shop' => $shop]);
    registration_check($states->fetchAll(PDO::FETCH_COLUMN) === ['available'], 'registered items remain available');
    registration_check(register_items($actor, $branch, $rows, $key, true) == $first, 'retry returns original IDs and codes');
    $reordered = array_map(fn ($row) => array_reverse($row, true), $rows);
    registration_check(register_items($actor, $branch, $reordered, $key, true) == $first, 'JSON object key order does not change identity');
    $db->prepare('UPDATE shop_settings SET making_value = 2000 WHERE shop_id = :shop')->execute(['shop' => $shop]);
    registration_check(register_items($actor, $branch, $rows, $key) == $first, 'replay survives changed defaults and confirmation flag');
    $changed = $rows;
    $changed[0]['weight_g'] = '5';
    $conflict = register_items($actor, $branch, $changed, $key, true);
    registration_check($conflict['status'] === 409 && $conflict['body']['error'] === 'IDEMPOTENCY_KEY_CONFLICT', 'different payload with same key conflicts');
    registration_check(register_items($actor, $branch, array_reverse($rows), $key, true)['status'] === 409, 'row order is part of payload');
    registration_check(registration_counts($db, $shop) === [2, 1, 2], 'retries and conflicts create no extra items or logs');
    registration_check(register_items($actor, (int) $other['branch_id'], $rows, $key, true)['status'] === 403, 'other branch remains forbidden');
    $disabled = $actor;
    $disabled['can_register_inventory'] = false;
    registration_check(register_items($disabled, $branch, $rows, $key, true)['status'] === 403, 'replay does not bypass inventory permission');
    registration_check(register_items($other, (int) $other['branch_id'], $rows, $key, true)['status'] === 200, 'keys are scoped to the shared account');

    $validation_key = bin2hex(random_bytes(16));
    $invalid = $rows;
    $invalid[0]['weight_g'] = '0';
    $before = registration_counts($db, $shop);
    registration_check(register_items($actor, $branch, $invalid, $validation_key, true)['body']['error'] === 'ROWS_HAVE_ERRORS'
        && registration_counts($db, $shop) === $before, 'invalid rows leave no reservation, items or logs');
    registration_check(register_items($actor, $branch, $rows, $validation_key, true)['status'] === 200,
        'failed validation can be corrected using the same key');

    // Fail audit logging after the first item INSERT, without altering database schema.
    $failure_key = bin2hex(random_bytes(16));
    $before = registration_counts($db, $shop);
    $had_ip = array_key_exists('REMOTE_ADDR', $_SERVER);
    $previous_ip = $_SERVER['REMOTE_ADDR'] ?? null;
    $audit_failed = false;
    try {
        $_SERVER['REMOTE_ADDR'] = []; // get_client_ip(): string must reject this value.
        register_items($actor, $branch, $rows, $failure_key, true);
    } catch (TypeError $error) {
        $audit_failed = true;
    } finally {
        if ($had_ip) {
            $_SERVER['REMOTE_ADDR'] = $previous_ip;
        } else {
            unset($_SERVER['REMOTE_ADDR']);
        }
    }
    registration_check($audit_failed && registration_counts($db, $shop) === $before,
        'audit failure rolls back items and the idempotency reservation');
    registration_check(register_items($actor, $branch, $rows, $failure_key, true)['status'] === 200,
        'same key succeeds after a rolled-back persistence failure');

    // Exercise imported rows through the same save service as Quick Entry.
    $csv = tempnam(sys_get_temp_dir(), 'musagh-registration-');
    $temporary_files[] = $csv;
    file_put_contents($csv, "type,karat,weight_g,cost_bhd\nring,21,3,100\n");
    $imported = read_import_file($csv, 'items.csv')['rows'];
    $import_key = bin2hex(random_bytes(16));
    $before = registration_counts($db, $shop);
    $saved = register_items($actor, $branch, $imported, $import_key, true);
    registration_check($saved['status'] === 200 && register_items($actor, $branch, $imported, $import_key, true) == $saved
        && registration_counts($db, $shop) === [$before[0] + 1, $before[1] + 1, $before[2] + 1], 'CSV retry creates one item only');

    $xlsx = tempnam(sys_get_temp_dir(), 'musagh-registration-');
    $temporary_files[] = $xlsx;
    $zip = new ZipArchive();
    $zip->open($xlsx, ZipArchive::OVERWRITE);
    $zip->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Items" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="worksheets/sheet1.xml"/></Relationships>');
    $zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>type</t></is></c><c r="B1" t="inlineStr"><is><t>karat</t></is></c><c r="C1" t="inlineStr"><is><t>weight_g</t></is></c><c r="D1" t="inlineStr"><is><t>cost_bhd</t></is></c></row><row r="2"><c r="A2" t="inlineStr"><is><t>ring</t></is></c><c r="B2"><v>21</v></c><c r="C2"><v>3</v></c><c r="D2"><v>100</v></c></row></sheetData></worksheet>');
    $zip->close();
    $imported = read_import_file($xlsx, 'items.xlsx')['rows'];
    $import_key = bin2hex(random_bytes(16));
    $before = registration_counts($db, $shop);
    $saved = register_items($actor, $branch, $imported, $import_key, true);
    registration_check($saved['status'] === 200 && register_items($actor, $branch, $imported, $import_key, true) == $saved
        && registration_counts($db, $shop) === [$before[0] + 1, $before[1] + 1, $before[2] + 1], 'Excel retry creates one item only');

    if (!is_callable('proc_open')) {
        throw new RuntimeException('Concurrent test requires proc_open');
    }
    $concurrent_key = bin2hex(random_bytes(16));
    $before = registration_counts($db, $shop);
    $db->beginTransaction();
    $db->prepare('INSERT INTO inventory_registration_requests (account_id, idempotency_key, shop_id, branch_id, payload_hash)
                  VALUES (:actor, :key, :shop, :branch, :hash)')->execute([
        'actor' => $actor['id'], 'key' => $concurrent_key, 'shop' => $shop, 'branch' => $branch, 'hash' => str_repeat('0', 64),
    ]);
    $markers = [];
    $results = [];
    for ($i = 0; $i < 2; $i++) {
        $markers[] = $temporary_files[] = tempnam(sys_get_temp_dir(), 'musagh-registration-');
        $results[] = $temporary_files[] = tempnam(sys_get_temp_dir(), 'musagh-registration-');
        $process = proc_open([PHP_BINARY, __FILE__, '--worker', (string) $actor['id'], (string) $branch,
            $concurrent_key, $markers[$i], $results[$i]],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not launch registration worker');
        }
        $workers[] = $process;
    }
    $waiting = false;
    $deadline = microtime(true) + 10;
    do {
        $pids = array_map(fn ($file) => (int) file_get_contents($file), $markers);
        if (min($pids) > 0) {
            $db->query('SELECT pg_stat_clear_snapshot()');
            $statement = $db->prepare("SELECT count(*) FROM pg_stat_activity WHERE pid IN (?, ?) AND wait_event_type = 'Lock'");
            $statement->execute($pids);
            $waiting = (int) $statement->fetchColumn() === 2;
        }
        if (!$waiting) {
            usleep(20000);
        }
    } while (!$waiting && microtime(true) < $deadline);
    registration_check($waiting, 'both concurrent submissions block on the same unique request key');
    $db->rollBack();
    foreach ($workers as $index => $process) {
        $exit_code = proc_close($process);
        unset($workers[$index]);
        registration_check($exit_code === 0, 'concurrent registration worker succeeds');
    }
    $a = json_decode(file_get_contents($results[0]), true, 512, JSON_THROW_ON_ERROR);
    $b = json_decode(file_get_contents($results[1]), true, 512, JSON_THROW_ON_ERROR);
    registration_check($a == $b && $a['status'] === 200, 'concurrent submissions receive identical IDs and codes');
    registration_check(registration_counts($db, $shop) === [$before[0] + 2, $before[1] + 1, $before[2] + 2],
        'concurrent submissions create one batch and one set of audit entries');
} catch (Throwable $error) {
    $failed = true;
    fwrite(STDERR, $error instanceof PDOException ? "FAIL database operation (details withheld)\n" : 'FAIL ' . $error->getMessage() . "\n");
} finally {
    if ($db !== null && $db->inTransaction()) {
        $db->rollBack();
    }
    foreach ($workers as $process) {
        proc_terminate($process);
        proc_close($process);
    }
    if ($db !== null && $shop !== null) {
        try {
            $db->beginTransaction();
            foreach (['activity_log', 'items', 'inventory_registration_requests', 'shop_settings', 'accounts', 'branches'] as $table) {
                $db->prepare("DELETE FROM {$table} WHERE shop_id = :shop")->execute(['shop' => $shop]);
            }
            $db->prepare('DELETE FROM shops WHERE id = :shop')->execute(['shop' => $shop]);
            $db->commit();
            echo "PASS fixture rows cleaned\n";
        } catch (Throwable $error) {
            $failed = true;
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            fwrite(STDERR, "FAIL fixture cleanup\n");
        }
    }
    foreach ($temporary_files as $file) {
        unlink($file);
    }
}
echo $passed . " assertions passed; " . ($failed ? 'FAILED' : 'OK') . "\n";
exit($failed ? 1 : 0);
