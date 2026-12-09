<?php
/*
 * Runs Musagh's automated test suites in an ISOLATED copy and prints a short summary for one screenshot.
 * The full details (every failing check, each suite's output) are written to a separate report file.
 *
 *   C:\xampp\php\php.exe musagh-php\tests\run_report_tests.php
 *
 * Isolation (the real database, the real uploads and the app on :8000 are never used):
 *   - Database: a NEW disposable database "musagh_test_report" on the same local PostgreSQL, created empty, then
 *     install.php (schema + every migration). It is created with the local superuser, whose password stays in
 *     %LOCALAPPDATA%\Musagh\superuser-password.txt (database/setup_local_instance.php); nothing secret is printed or stored here.
 *   - Code: a copy of src/, public/, database/, scripts/ and tests/ in %LOCALAPPDATA%\Musagh\test-run\musagh-php, with its own
 *     storage/uploads and a generated config (mail: outbox only, so no e-mail leaves the computer).
 *   - Server: its own PHP server on 127.0.0.1:8012 (GD on; development tools on for the customer display harness).
 *
 * Nothing is hidden: a suite that fails is shown as FAIL with its counts, and every failing check is in the report file.
 * Suites that cannot run here are shown as SKIP with the reason; they are never counted as passed.
 */

if (PHP_SAPI !== 'cli') {
    exit("Run this from the command line.\n");
}

const TEST_DB = 'musagh_test_report';
const TEST_PORT = 8012;

$project = realpath(__DIR__ . '/..');
$php = PHP_BINARY;
$local = rtrim((string) getenv('LOCALAPPDATA'), '\\/') . '\\Musagh';
$work = $local . '\\test-run';
$copy = $work . '\\musagh-php';

/* ---------- Output helpers (ANSI colours, NO_COLOR=1 to switch them off) ---------- */
$colour = getenv('NO_COLOR') === false;
$c = fn (string $code, string $text): string => $colour ? "\033[{$code}m{$text}\033[0m" : $text;
$dim = fn (string $text): string => $c('2', $text);
function fail_setup(string $message): never
{
    fwrite(STDERR, "Setup failed: {$message}\n");
    exit(2);
}

/* ---------- 1. Configuration of the isolated copy ---------- */
$base = is_file($project . '/config/config.local.php') ? include $project . '/config/config.local.php' : null;
if (!is_array($base) || !isset($base['database']['name'])) {
    fail_setup('config/config.local.php was not found.');
}
if ($base['database']['name'] === TEST_DB || preg_match('/^musagh_test_[a-z0-9_]+$/D', TEST_DB) !== 1) {
    fail_setup('the test database name must be a separate musagh_test_ database.');
}
$superuser_file = $local . '\\superuser-password.txt';
$superuser_password = is_readable($superuser_file) ? trim((string) file_get_contents($superuser_file)) : '';
if ($superuser_password === '') {
    fail_setup('the local PostgreSQL superuser password file was not found (' . $superuser_file . ').');
}

$config = $base;
$config['database']['name'] = TEST_DB;
$config['app_url'] = 'http://127.0.0.1:' . TEST_PORT;
$config['mail']['mode'] = 'outbox';

/* ---------- 2. Stop a test server left by an earlier run, then a fresh copy of the current code ---------- */

/** True when something accepts TCP connections on host:port. A refused connection is the expected "no" here, not an error. */
function port_answers(string $host, int $port, float $timeout = 1.0): bool
{
    set_error_handler(fn (): bool => true);   // "connection refused" is the answer we test for
    $socket = stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, $timeout);
    restore_error_handler();
    if ($socket === false) {
        return false;
    }
    fclose($socket);
    return true;
}

/** PIDs of PHP processes that belong to this runner's isolated copy: the test server port, or the copy's folder. */
function leftover_test_processes(string $copy): array
{
    $script = '$p = (Get-NetTCPConnection -LocalPort ' . TEST_PORT . ' -State Listen -ErrorAction SilentlyContinue).OwningProcess;'
        . ' Get-CimInstance Win32_Process -Filter "name=\'php.exe\'" | Where-Object { $p -contains $_.ProcessId -or $_.CommandLine -like \'*' . str_replace("'", "''", $copy) . '*\' }'
        . ' | ForEach-Object { $_.ProcessId }';
    exec('powershell -NoProfile -Command ' . escapeshellarg($script), $lines);
    return array_values(array_filter(array_map('intval', $lines), fn (int $pid) => $pid > 0 && $pid !== getmypid()));
}

/** Ends a process and everything it started, and waits until Windows has really ended it. */
function stop_process_tree(int $pid): void
{
    exec('taskkill /PID ' . $pid . ' /T /F 2>NUL');
    for ($i = 0; $i < 50; $i++) {
        exec('tasklist /FI "PID eq ' . $pid . '" /NH', $out);
        if (!str_contains(implode("\n", $out), (string) $pid)) {
            return;
        }
        $out = [];
        usleep(100000);
    }
}

/**
 * Deletes a folder tree. Every failure is recorded (not silenced) and retried for a few seconds, because Windows keeps a
 * deleted file "pending" while another program (an antivirus scan, the search indexer) still has it open.
 * Returns [] when the folder is gone, else the problems still left (with the files that remain).
 */
function remove_tree_checked(string $path): array
{
    $problems = [];
    for ($attempt = 1; $attempt <= 10 && is_dir($path); $attempt++) {
        $problems = [];
        set_error_handler(function (int $no, string $message) use (&$problems): bool {
            $problems[] = $message;
            return true;   // recorded and reported below
        });
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
        restore_error_handler();
        clearstatcache();
        if (is_dir($path)) {
            usleep(300000 * $attempt);
        }
    }
    if (!is_dir($path)) {
        return [];
    }
    $left = iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)), false);
    return array_merge(array_slice(array_unique($problems), 0, 3), [count($left) . ' file(s) still in ' . $path . ', e.g. '
        . implode(', ', array_map(fn ($f) => substr($f->getPathname(), strlen($path) + 1), array_slice($left, 0, 3)))]);
}

function make_folder(string $path): void
{
    if (!is_dir($path) && !mkdir($path, 0777, true)) {
        fail_setup('could not create the folder ' . $path);
    }
}
function copy_tree(string $from, string $to): void
{
    make_folder($to);
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($items as $item) {
        $target = $to . DIRECTORY_SEPARATOR . substr($item->getPathname(), strlen($from) + 1);
        if ($item->isDir()) {
            make_folder($target);
        } elseif (!copy($item->getPathname(), $target)) {
            fail_setup('could not copy ' . $item->getPathname());
        }
    }
}

$stopped = leftover_test_processes($copy);
foreach ($stopped as $pid) {
    stop_process_tree($pid);
}
$problems = remove_tree_checked($copy);
if ($problems !== []) {
    fail_setup("the previous test copy could not be removed:\n  - " . implode("\n  - ", $problems)
        . "\n  Close any program that has a file open in that folder (or a terminal whose current folder is inside it), then run again.");
}
$cleanup_note = 'previous copy removed' . ($stopped === [] ? '' : ' (stopped ' . count($stopped) . ' leftover test process(es): ' . implode(', ', $stopped) . ')');
foreach (['src', 'public', 'database', 'scripts', 'tests'] as $folder) {
    copy_tree($project . DIRECTORY_SEPARATOR . $folder, $copy . DIRECTORY_SEPARATOR . $folder);
}
make_folder($copy . '\\storage\\uploads\\items');
make_folder($copy . '\\config');
$config_file = $copy . '\\config\\config.test.php';
file_put_contents($config_file, "<?php\n// Generated by tests/run_report_tests.php: isolated test copy only\nreturn " . var_export($config, true) . ";\n");

/* ---------- 3. Fresh empty database: schema + all migrations ---------- */
$db = $config['database'];
// The server must answer first: a stopped server is the usual cause (e.g. its window was closed or Ctrl+C was pressed)
if (!port_answers($db['host'], (int) $db['port'], 3)) {
    fail_setup("PostgreSQL is not answering on {$db['host']}:{$db['port']}. Start it with musagh-php\\scripts\\start-database.cmd, then run this again.");
}
try {
    $admin = new PDO("pgsql:host={$db['host']};port={$db['port']};dbname=postgres;connect_timeout=5", 'musagh_admin', $superuser_password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (Throwable $error) {
    // The real reason, without any password (e.g. authentication failed, database system is starting up)
    fail_setup('cannot sign in to PostgreSQL as musagh_admin: ' . preg_replace('/password\S*/i', 'password ***', trim($error->getMessage())));
}
if ($admin->query("SELECT rolcreatedb OR rolsuper FROM pg_roles WHERE rolname = current_user")->fetchColumn() !== true) {
    fail_setup('the musagh_admin role is not allowed to create databases.');
}
try {
    $admin->exec('DROP DATABASE IF EXISTS ' . TEST_DB . ' WITH (FORCE)');   // only the disposable test database
    $admin->exec('CREATE DATABASE ' . TEST_DB . ' OWNER ' . preg_replace('/[^a-z0-9_]/', '', $db['user']));
} catch (Throwable $error) {
    fail_setup('could not create the test database ' . TEST_DB . ': ' . trim($error->getMessage()));
}
$admin = null;
$environment = ['MUSAGH_CONFIG_FILE' => $config_file] + getenv();
$install = proc_open([$php, 'database/install.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $copy, $environment);
stream_get_contents($pipes[1]);
stream_get_contents($pipes[2]);
if (proc_close($install) !== 0) {
    fail_setup('install.php could not create the schema in the test database.');
}

/* ---------- 4. Isolated server ---------- */
if (port_answers('127.0.0.1', TEST_PORT)) {
    fail_setup('port ' . TEST_PORT . ' is already used by another program.');
}
$server = proc_open([$php, '-d', 'extension=gd', '-S', '127.0.0.1:' . TEST_PORT, '-t', 'public', 'scripts/dev_router.php'],
    [0 => ['pipe', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']], $server_pipes, $copy, ['MUSAGH_DEV_TOOLS' => '1'] + $environment);
for ($i = 0; $i < 60 && !port_answers('127.0.0.1', TEST_PORT, 0.2); $i++) {
    usleep(100000);
}

/* ---------- 5. Suites, with the kind of test each one is ---------- */
const HTTP_DB = 'Integration (HTTP + DB)';
$suites = [
    ['auth_test.php', HTTP_DB], ['login_password_test.php', HTTP_DB], ['password_reset_test.php', HTTP_DB],
    ['stage3_test.php', HTTP_DB], ['stage4_test.php', HTTP_DB], ['item_types_test.php', 'Integration (DB)'],
    ['shop_manager_test.php', HTTP_DB], ['approvals_test.php', HTTP_DB], ['pricing_test.php', 'Unit'],
    ['gold_prices_test.php', 'Unit + Integration (DB, provider)'], ['sales_profit_test.php', HTTP_DB],
    ['sales_reports_test.php', HTTP_DB], ['reports_test.php', HTTP_DB], ['inventory_movement_test.php', HTTP_DB],
    ['customer_display_test.php', HTTP_DB], ['customer_display_origin_test.php', 'Unit'], ['cash_register_test.php', 'Integration (DB)'],
    ['cash_register_review_test.php', 'Integration (DB)'], ['cash_register_reports_test.php', 'Integration (DB)'], ['item_status_correction_test.php', 'Integration (DB)'],
    ['subscriptions_test.php', HTTP_DB], ['shop_registration_test.php', 'Integration (DB)'], ['admin_shops_test.php', HTTP_DB], ['admin_support_test.php', HTTP_DB],
    ['assistant_test.php', HTTP_DB], ['assistant_data_test.php', HTTP_DB],
    // Last: written for a throwaway database, it keeps its shops and accounts (no clean-up), which would make the
    // "all test data was removed" checks of other suites fail if it ran before them. The next run starts a new database.
    ['branch_password_reset_test.php', HTTP_DB],
];
$skipped = [
    [['manager_employee_access_test.php', 'item_photo_actions_test.php', 'member3_completion_test.php'],
        'need the private Linux PostgreSQL cluster checked by member3_test_guard.php'],
    [['employee_workflows_test.php', 'inventory_registration_test.php', 'item_history_test.php', 'item_photo_replacement_test.php'],
        'left out of this run by the project owner'],
    [['employee_workflows_ui_test.mjs', 'inventory_registration_ui_test.mjs', 'member3_validation_ui_test.mjs', 'support_attachments_ui_test.mjs', 'ui_spacing_browser_test.mjs'],
        'browser tests: need Node.js, not installed here'],
];

$started = microtime(true);
$results = [];
foreach ($suites as [$file, $kind]) {
    $t0 = microtime(true);
    $process = proc_open([$php, '-d', 'extension=gd', 'tests/' . $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $copy,
        ['MUSAGH_TEST_URL' => 'http://127.0.0.1:' . TEST_PORT] + $environment);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    $code = proc_close($process);
    $passed = preg_match_all('/^\s*PASS\s/m', $output);
    $failed = preg_match_all('/^\s*FAIL\s/m', $output);
    if (preg_match('/(\d+) passed, (\d+) failed\s*$/', trim($output), $m) === 1) {
        [$passed, $failed] = [(int) $m[1], (int) $m[2]];
    }
    preg_match_all('/^\s*FAIL\s+(.+)$/m', $output, $f);
    $failures = $f[1];
    if ($code !== 0 && $failures === []) {
        $failures = ['the suite stopped with exit code ' . $code . ' (see its output below)'];
        $failed = max($failed, 1);
    }
    $results[] = compact('file', 'kind', 'passed', 'failed', 'failures', 'output', 'code') + ['seconds' => microtime(true) - $t0];
}
// Stop the test server and wait until it has really ended (it holds the copy folder as its working folder)
$server_pid = (int) proc_get_status($server)['pid'];
stop_process_tree($server_pid);
fclose($server_pipes[0]);
proc_close($server);
foreach (leftover_test_processes($copy) as $pid) {   // anything a suite may have left running
    stop_process_tree($pid);
}
$elapsed = microtime(true) - $started;
// The copy is not needed after the run (each suite's full output is in the report file)
$end_problems = remove_tree_checked($copy);
$cleanup_note .= $end_problems === [] ? '; test copy removed after the run' : '; test copy NOT fully removed: ' . implode(' | ', $end_problems);

/* ---------- 6. Report file (full details) ---------- */
$report = $work . '\\report-' . date('Y-m-d_His') . '.txt';
$lines = ['Musagh automated tests - ' . date('Y-m-d H:i:s') . ' (isolated database ' . TEST_DB . ', server 127.0.0.1:' . TEST_PORT . ')',
    'Cleanup: ' . $cleanup_note, ''];
foreach ($results as $r) {
    $lines[] = sprintf('%s  %-34s %-36s %4d passed  %3d failed  %5.1f s', $r['failed'] ? 'FAIL' : 'PASS', $r['file'], $r['kind'], $r['passed'], $r['failed'], $r['seconds']);
}
foreach ($skipped as [$files, $why]) {
    $lines[] = 'SKIP  ' . implode(', ', $files) . ' - ' . $why;
}
$lines[] = '';
$lines[] = 'FAILED CHECKS';
$any = false;
foreach ($results as $r) {
    foreach ($r['failures'] as $failure) {
        $lines[] = '  x ' . $r['file'] . ': ' . trim($failure);
        $any = true;
    }
}
if (!$any) {
    $lines[] = '  (none)';
}
foreach ($results as $r) {
    $lines[] = '';
    $lines[] = str_repeat('=', 100);
    $lines[] = $r['file'] . ' - exit code ' . $r['code'];
    $lines[] = str_repeat('=', 100);
    $lines[] = rtrim($r['output']);
}
file_put_contents($report, "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n");

/* ---------- 7. Short summary (one screen) ---------- */
$suites_failed = count(array_filter($results, fn ($r) => $r['failed'] > 0));
$suites_passed = count($results) - $suites_failed;
$tests_passed = array_sum(array_column($results, 'passed'));
$tests_failed = array_sum(array_column($results, 'failed'));
$skip_count = array_sum(array_map(fn ($s) => count($s[0]), $skipped));
$kinds = array_count_values(array_map(fn ($r) => $r['kind'], $results));

echo "\n" . $dim('> musagh-php automated tests  (isolated DB ' . TEST_DB . ' · 127.0.0.1:' . TEST_PORT . ')') . "\n\n";
foreach ($results as $r) {
    $badge = $r['failed'] ? $c('37;41;1', ' FAIL ') : $c('30;42;1', ' PASS ');
    $count = $r['failed'] ? $dim('(' . $r['passed'] . ' passed, ') . $c('31;1', $r['failed'] . ' failed') . $dim(')') : $dim('(' . $r['passed'] . ')');
    echo $badge . ' ' . $dim('tests/') . $c('1', str_pad($r['file'], 33)) . ' ' . str_pad($r['kind'], 34) . ' ' . $count . "\n";
}
foreach ($skipped as [$files, $why]) {
    echo $c('30;43;1', ' SKIP ') . ' ' . $dim(count($files) . ' suite(s): ' . $why) . "\n";
}
$part = fn (int $n, string $word, string $code): string => $n > 0 ? $c($code, "{$n} {$word}") : '';
$join = fn (string ...$parts): string => implode(', ', array_filter($parts));
echo "\n" . $c('1', 'Test Suites: ') . $join($part($suites_failed, 'failed', '31;1'), $part($suites_passed, 'passed', '32;1'), $part($skip_count, 'skipped', '33;1'),
    (count($results) + $skip_count) . ' total') . "\n";
echo $c('1', 'Tests:       ') . $join($part($tests_failed, 'failed', '31;1'), $part($tests_passed, 'passed', '32;1'), ($tests_passed + $tests_failed) . ' total') . "\n";
echo $c('1', 'Test types:  ') . implode(' · ', array_map(fn ($k, $n) => "{$n} {$k}", array_keys($kinds), $kinds)) . "\n";
echo $c('1', 'Time:        ') . number_format($elapsed, 1) . " s\n";
echo $c('1', 'Cleanup:     ') . ($end_problems === [] ? $c('32', 'ok') : $c('33;1', 'incomplete')) . ' ' . $dim('(' . $cleanup_note . ')') . "\n";
echo $dim('Details: ' . $report) . "\n";
exit($tests_failed === 0 ? 0 : 1);
