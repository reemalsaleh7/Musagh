<?php
/*
 * Focused integration tests, without an HTTP server or schema changes.
 * Run only against the isolated local cluster:
 *   MUSAGH_PHOTO_TESTS=1 php musagh-php/tests/item_photo_replacement_test.php
 * Creates one uniquely named fixture shop and temporary photo files, then removes them.
 * Concurrent workers use separate PostgreSQL connections and the real persistence helper.
 */

if (PHP_SAPI !== 'cli') {
    exit('Run from the command line.');
}

require_once __DIR__ . '/../src/inventory.php';
require_once __DIR__ . '/../src/item_photos.php';

function photo_test_assert(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
    echo "PASS {$description}\n";
}

/** Refuse connections unless configuration AND the live local process identify our cluster. */
function photo_test_database(): PDO
{
    if (getenv('MUSAGH_PHOTO_TESTS') !== '1') {
        throw new RuntimeException('Set MUSAGH_PHOTO_TESTS=1 to opt in to fixture writes');
    }
    if (getenv('MUSAGH_MEMBER3_TESTS') === '1') {
        require_once __DIR__ . '/member3_test_guard.php';
        return member3_test_database();
    }
    $config = load_config();
    $db = $config['database'] ?? [];
    if (($db['host'] ?? '') !== '127.0.0.1' || (int) ($db['port'] ?? 0) !== 5433
        || ($db['name'] ?? '') !== 'musagh' || ($db['user'] ?? '') !== 'musagh_app') {
        throw new RuntimeException('Refusing tests: configuration is not the isolated local database');
    }
    $data = getenv('HOME') . '/.local/share/musagh/postgresql18/data';
    $pid_file = is_readable($data . '/postmaster.pid') ? file($data . '/postmaster.pid', FILE_IGNORE_NEW_LINES) : [];
    $pid = (int) ($pid_file[0] ?? 0);
    $process_file = '/proc/' . $pid . '/cmdline';
    $process = $pid > 1 && is_readable($process_file) ? file_get_contents($process_file) : '';
    if (($pid_file[1] ?? '') !== $data || (int) ($pid_file[3] ?? 0) !== 5433
        || !str_contains($process, '/usr/lib/postgresql/18/bin/postgres')
        || !str_contains($process, $data)) {
        throw new RuntimeException('Refusing tests: isolated PostgreSQL process cannot be verified');
    }
    $database = get_database_connection();
    $identity = $database->query('SELECT inet_server_port() AS port, current_database() AS name')->fetch();
    if ((int) $identity['port'] !== 5433 || $identity['name'] !== 'musagh') {
        throw new RuntimeException('Refusing tests: unexpected server identity');
    }
    return $database;
}

function photo_test_insert(PDO $db, string $sql, array $params): int
{
    $statement = $db->prepare($sql . ' RETURNING id');
    $statement->execute($params);
    return (int) $statement->fetchColumn();
}

function photo_test_item(PDO $db, int $id): array
{
    $statement = $db->prepare('SELECT * FROM items WHERE id = :id');
    $statement->execute(['id' => $id]);
    return $statement->fetch();
}

function photo_test_log_count(PDO $db, int $shop_id): int
{
    $statement = $db->prepare("SELECT count(*) FROM activity_log WHERE shop_id = :shop AND action = 'item_photo_changed'");
    $statement->execute(['shop' => $shop_id]);
    return (int) $statement->fetchColumn();
}

// Workers perform exactly one replacement; no fixture creation or deletion.
if (($argv[1] ?? '') === '--worker') {
    try {
        $database = photo_test_database();
        $statement = $database->prepare('SELECT * FROM accounts WHERE id = :id');
        $statement->execute(['id' => (int) $argv[3]]);
        $account = $statement->fetch();
        $item = photo_test_item($database, (int) $argv[2]);
        file_put_contents($argv[5], (string) $database->query('SELECT pg_backend_pid()')->fetchColumn());
        if (!set_item_photo($account, $item, $argv[4])) {
            exit(1);
        }
        exit(0);
    } catch (Throwable $error) {
        // Do not print connection errors or configuration/credentials.
        fwrite(STDERR, "Photo test worker failed\n");
        exit(1);
    }
}

$database = null;
$shop_id = null;
$photos = [];
$markers = [];
$workers = [];
$failed = false;
try {
    $database = photo_test_database();
    $suffix = bin2hex(random_bytes(8));
    $database->beginTransaction();
    $shop_id = photo_test_insert($database,
        "INSERT INTO shops (name_ar, name_en, cr_number, status) VALUES ('Photo test', 'Photo test', :cr, 'active')",
        ['cr' => 'TEST-PHOTO-' . $suffix]);
    $branch_id = photo_test_insert($database,
        "INSERT INTO branches (shop_id, name_ar, name_en) VALUES (:shop, 'Photo test', 'Photo test')", ['shop' => $shop_id]);
    $other_branch_id = photo_test_insert($database,
        "INSERT INTO branches (shop_id, name_ar, name_en) VALUES (:shop, 'Other', 'Other')", ['shop' => $shop_id]);
    $account_id = photo_test_insert($database,
        "INSERT INTO accounts (role, shop_id, branch_id, display_name_ar, display_name_en, email,
                               password_hash, status, can_register_inventory)
         VALUES ('branch', :shop, :branch, 'Photo test', 'Photo test', :email, :hash, 'active', TRUE)",
        ['shop' => $shop_id, 'branch' => $branch_id, 'email' => 'photo-' . $suffix . '@musagh-test.invalid',
         'hash' => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT)]);
    $item_id = photo_test_insert($database,
        "INSERT INTO items (code, shop_id, branch_id, item_type, karat, weight_mg, cost_fils, making_basis, making_value, created_by)
         VALUES (:code, :shop, :branch, 'ring', 21, 1000, 1000, 'per_item', 0, :actor)",
        ['code' => 'TEST-PHOTO-' . $suffix, 'shop' => $shop_id, 'branch' => $branch_id, 'actor' => $account_id]);
    $database->commit();
    $statement = $database->prepare('SELECT * FROM accounts WHERE id = :id');
    $statement->execute(['id' => $account_id]);
    $account = $statement->fetch();

    if (!is_dir(get_photo_folder())) {
        mkdir(get_photo_folder(), 0700, true);
    }
    for ($i = 0; $i < 6; $i++) {
        $name = $item_id . '-' . bin2hex(random_bytes(6)) . '.png';
        $photos[] = $name;
        file_put_contents(get_photo_folder() . '/' . $name,
            base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII='));
    }
    $database->prepare('UPDATE items SET photo_path = :path WHERE id = :id')
        ->execute(['path' => $photos[0], 'id' => $item_id]);
    $snapshot = photo_test_item($database, $item_id);

    photo_test_assert(set_item_photo($account, $snapshot, $photos[1]), 'replacement succeeds');
    photo_test_assert(photo_test_item($database, $item_id)['photo_path'] === $photos[1]
        && photo_test_log_count($database, $shop_id) === 1, 'photo path and audit entry persist together');
    photo_test_assert(!is_file(get_photo_folder() . '/' . $photos[0])
        && is_file(get_photo_folder() . '/' . $photos[1]), 'old photo retired, new photo retained');
    delete_unreferenced_item_photo_file($database, $photos[1]);
    photo_test_assert(is_file(get_photo_folder() . '/' . $photos[1]), 'cleanup preserves a referenced file');

    // Invalid actors are now refused before persistence. Inject an audit failure with a valid actor,
    // without changing schema/privileges, so the test still reaches the post-UPDATE rollback path.
    $invalid_actor = $account;
    $invalid_actor['id'] = 0;
    photo_test_assert(inventory_live_actor($database, $invalid_actor) === null, 'live authorization rejects nonexistent actor');
    $audit_failed = false;
    $original_ip = $_SERVER['REMOTE_ADDR'] ?? null;
    try {
        $_SERVER['REMOTE_ADDR'] = [];
        set_item_photo($account, $snapshot, $photos[2]);
    } catch (TypeError $error) {
        $audit_failed = true;
    } finally {
        if ($original_ip === null) unset($_SERVER['REMOTE_ADDR']);
        else $_SERVER['REMOTE_ADDR'] = $original_ip;
    }
    photo_test_assert($audit_failed, 'audit persistence failure is propagated');
    photo_test_assert(photo_test_item($database, $item_id)['photo_path'] === $photos[1]
        && photo_test_log_count($database, $shop_id) === 1
        && is_file(get_photo_folder() . '/' . $photos[1])
        && !is_file(get_photo_folder() . '/' . $photos[2]), 'failure rolls back path/log and cleans only new upload');

    $database->prepare('UPDATE items SET branch_id = :branch WHERE id = :id')
        ->execute(['branch' => $other_branch_id, 'id' => $item_id]);
    photo_test_assert(!set_item_photo($account, $snapshot, $photos[3])
        && photo_test_item($database, $item_id)['photo_path'] === $photos[1]
        && !is_file(get_photo_folder() . '/' . $photos[3]), 'stale branch authorization rejected and upload cleaned');
    $database->prepare('UPDATE items SET branch_id = :branch WHERE id = :id')
        ->execute(['branch' => $branch_id, 'id' => $item_id]);

    if (!is_callable('proc_open')) {
        echo "SKIP concurrent replacement: proc_open unavailable\n";
    } else {
        // Hold the row until both workers are genuinely waiting for its lock.
        $database->beginTransaction();
        $database->query('SELECT id FROM items WHERE id = ' . $item_id . ' FOR UPDATE');
        foreach ([$photos[4], $photos[5]] as $photo) {
            $marker = tempnam(sys_get_temp_dir(), 'musagh-photo-test-');
            $markers[] = $marker;
            $process = proc_open([PHP_BINARY, __FILE__, '--worker', (string) $item_id, (string) $account_id, $photo, $marker],
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            if (!is_resource($process)) {
                throw new RuntimeException('Could not start concurrent photo worker');
            }
            $workers[] = $process;
        }
        $deadline = microtime(true) + 10;
        $waiting = false;
        do {
            $pids = array_map(fn ($path) => (int) file_get_contents($path), $markers);
            if (min($pids) > 0) {
                $database->query('SELECT pg_stat_clear_snapshot()');
                $statement = $database->prepare("SELECT count(*) FROM pg_stat_activity WHERE pid IN (?, ?) AND wait_event_type = 'Lock'");
                $statement->execute($pids);
                $waiting = (int) $statement->fetchColumn() === 2;
            }
            if (!$waiting) {
                usleep(20000);
            }
        } while (!$waiting && microtime(true) < $deadline);
        photo_test_assert($waiting, 'both concurrent replacements wait on the item lock');
        $database->rollBack();
        foreach ($workers as $index => $process) {
            photo_test_assert(proc_close($process) === 0, 'concurrent worker commits successfully');
            unset($workers[$index]);
        }
        $current = photo_test_item($database, $item_id)['photo_path'];
        $loser = $current === $photos[4] ? $photos[5] : $photos[4];
        photo_test_assert(in_array($current, [$photos[4], $photos[5]], true)
            && is_file(get_photo_folder() . '/' . $current)
            && !is_file(get_photo_folder() . '/' . $loser)
            && !is_file(get_photo_folder() . '/' . $photos[1])
            && photo_test_log_count($database, $shop_id) === 3,
            'concurrent replacements preserve the final photo and retire superseded files');
    }
} catch (Throwable $error) {
    $failed = true;
    // Our assertion/guard text is safe; PDO exceptions may include connection details.
    fwrite(STDERR, $error instanceof PDOException ? "FAIL database operation (details withheld)\n" : 'FAIL ' . $error->getMessage() . "\n");
} finally {
    if ($database !== null && $database->inTransaction()) {
        $database->rollBack();
    }
    foreach ($workers as $process) {
        proc_terminate($process);
        proc_close($process);
    }
    if ($database !== null && $shop_id !== null) {
        try {
            $database->beginTransaction();
            foreach (['activity_log', 'items', 'accounts', 'branches'] as $table) {
                $database->prepare("DELETE FROM {$table} WHERE shop_id = :shop")->execute(['shop' => $shop_id]);
            }
            $database->prepare('DELETE FROM shops WHERE id = :id')->execute(['id' => $shop_id]);
            $database->commit();
            foreach ($photos as $photo) {
                delete_item_photo_file($photo);
            }
        } catch (Throwable $cleanup_error) {
            $failed = true;
            if ($database->inTransaction()) {
                $database->rollBack();
            }
            fwrite(STDERR, "FAIL fixture cleanup; retained photo files for inspection\n");
        }
    }
    foreach ($markers as $marker) {
        unlink($marker);
    }
}
exit($failed ? 1 : 0);
