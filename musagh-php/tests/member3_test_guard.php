<?php
/* No fallback to config.local.php. Only a private disposable /tmp cluster is accepted. */
require_once __DIR__ . '/../src/database.php';

function member3_test_database(): PDO
{
    if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true) || getenv('MUSAGH_MEMBER3_TESTS') !== '1' || !getenv('MUSAGH_CONFIG_FILE')) {
        throw new RuntimeException('Explicit disposable test configuration and MUSAGH_MEMBER3_TESTS=1 required');
    }
    $config = load_config();
    $db = $config['database'] ?? [];
    $data = $config['member3_test_data_dir'] ?? '';
    $root = dirname($data);
    if (!preg_match('#^/tmp/musagh-m3-test\.[A-Za-z0-9]+/data$#D', $data)
        || realpath($data) !== $data || realpath((string) ($db['host'] ?? '')) !== $root . '/socket'
        || realpath((string) getenv('MUSAGH_CONFIG_FILE')) !== $root . '/config.php'
        || !preg_match('/^musagh_m3_test_[a-f0-9]+$/D', $db['name'] ?? '')
        || ($db['user'] ?? '') !== 'm3_test_app' || (int) ($db['port'] ?? 0) === 5433) {
        throw new RuntimeException('Refusing a non-disposable database');
    }
    $lines = is_readable($data . '/postmaster.pid') ? file($data . '/postmaster.pid', FILE_IGNORE_NEW_LINES) : [];
    $pid = (int) ($lines[0] ?? 0);
    $process = $pid > 1 && is_readable('/proc/' . $pid . '/cmdline') ? file_get_contents('/proc/' . $pid . '/cmdline') : '';
    if (($lines[1] ?? '') !== $data || (int) ($lines[3] ?? 0) !== (int) $db['port']
        || !str_contains($process, '/usr/lib/postgresql/18/bin/postgres') || !str_contains($process, $data)) {
        throw new RuntimeException('Disposable cluster process could not be verified');
    }
    $pdo = get_database_connection();
    $identity = $pdo->query('SELECT current_database() AS db, current_user AS role, inet_server_addr() AS addr,
        current_setting(\'port\') AS port')->fetch();
    if ($identity['db'] !== $db['name'] || $identity['role'] !== 'm3_test_app' || $identity['addr'] !== null
        || (int) $identity['port'] !== (int) $db['port']) {
        throw new RuntimeException('Disposable connection identity mismatch');
    }
    $pdo->exec("SET lock_timeout = '10s'");
    $pdo->exec("SET statement_timeout = '15s'");
    return $pdo;
}
