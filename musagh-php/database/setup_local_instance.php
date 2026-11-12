<?php
/*
 * Creates a SEPARATE local PostgreSQL instance for Musagh, using the PostgreSQL 17 programs
 * that are already installed. The existing PostgreSQL server (port 5432) is not touched.
 *
 *   Data folder : %LOCALAPPDATA%\Musagh\pgdata      (outside OneDrive)
 *   Port        : 5433, localhost only, password (SCRAM) authentication
 *   Superuser   : musagh_admin  -> password in %LOCALAPPDATA%\Musagh\superuser-password.txt
 *   App user    : musagh_app    -> password in musagh-php/config/config.local.php (ignored by Git)
 *
 * Run from the project folder:
 *   C:\xampp\php\php.exe musagh-php/database/setup_local_instance.php
 *
 * Safe to run again: every step checks whether it is already done and skips it.
 * Passwords are generated here and written only to those files. They are never printed.
 */

if (PHP_SAPI !== 'cli') {
    exit('Run this script from the command line.');
}

const POSTGRES_BIN = 'C:\\Program Files\\PostgreSQL\\17\\bin';
const MUSAGH_PORT = 5433;
const CONFIG_MARKER = '# --- Musagh separate instance ---';

$root_folder = getenv('LOCALAPPDATA') . '\\Musagh';
$data_folder = $root_folder . '\\pgdata';
$server_log_file = $root_folder . '\\postgres.log';   // Written by the PostgreSQL server
$setup_log_file = $root_folder . '\\setup.log';       // Written by this script
$superuser_password_file = $root_folder . '\\superuser-password.txt';
$config_file = __DIR__ . '/../config/config.local.php';

function stop_with_error(string $message): void
{
    fwrite(STDERR, "ERROR: {$message}\n");
    exit(1);
}

/** 32 random bytes as base64url: letters, digits, '-' and '_' only. */
function generate_strong_password(): string
{
    return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

/**
 * Runs a program and returns its exit code. Output goes straight to the setup log (not a pipe),
 * so PHP does not wait for the background database server that pg_ctl starts.
 */
function run_program(string $command, string $setup_log_file): int
{
    $process = proc_open($command, [
        0 => ['file', 'NUL', 'r'],
        1 => ['file', $setup_log_file, 'a'],
        2 => ['file', $setup_log_file, 'a'],
    ], $pipes, null, null, ['bypass_shell' => true]);

    if (!is_resource($process)) {
        return -1;
    }
    return proc_close($process);
}

function is_port_open(int $port): bool
{
    $connection = @fsockopen('127.0.0.1', $port, $error_number, $error_text, 1);
    if ($connection === false) {
        return false;
    }
    fclose($connection);
    return true;
}

function create_cluster(string $data_folder, string $superuser_password_file, string $setup_log_file): void
{
    file_put_contents($superuser_password_file, generate_strong_password());
    // Only the current Windows user may read the superuser password file
    run_program('icacls ' . escapeshellarg($superuser_password_file) . ' /inheritance:r /grant:r '
        . escapeshellarg(getenv('USERNAME') . ':(R,W)'), $setup_log_file);

    $exit_code = run_program(
        escapeshellarg(POSTGRES_BIN . '\\initdb.exe')
        . ' -D ' . escapeshellarg($data_folder)
        . ' -U musagh_admin --auth=scram-sha-256 -E UTF8 --locale=C'
        . ' --pwfile=' . escapeshellarg($superuser_password_file),
        $setup_log_file
    );
    if ($exit_code !== 0) {
        stop_with_error("initdb failed. See {$setup_log_file}");
    }
}

/** Port 5433 and localhost only (lines at the end of postgresql.conf override the defaults). */
function configure_port_and_address(string $data_folder): void
{
    $config_path = $data_folder . '\\postgresql.conf';
    if (str_contains(file_get_contents($config_path), CONFIG_MARKER)) {
        return;
    }
    file_put_contents(
        $config_path,
        "\n" . CONFIG_MARKER . "\nport = " . MUSAGH_PORT . "\nlisten_addresses = 'localhost'\n",
        FILE_APPEND
    );
}

function start_server(string $data_folder, string $server_log_file, string $setup_log_file): void
{
    $exit_code = run_program(
        escapeshellarg(POSTGRES_BIN . '\\pg_ctl.exe') . ' -D ' . escapeshellarg($data_folder)
        . ' -l ' . escapeshellarg($server_log_file) . ' -w start',
        $setup_log_file
    );
    if ($exit_code !== 0) {
        stop_with_error("The server did not start. See {$setup_log_file} and {$server_log_file}");
    }
}

function create_app_user_and_database(string $superuser_password, string $config_file): void
{
    $admin = new PDO(
        'pgsql:host=127.0.0.1;port=' . MUSAGH_PORT . ';dbname=postgres',
        'musagh_admin',
        $superuser_password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    $role_exists = (bool) $admin->query("SELECT 1 FROM pg_roles WHERE rolname = 'musagh_app'")->fetchColumn();
    if (!$role_exists) {
        $app_password = generate_strong_password();
        // CREATE ROLE cannot use a ? parameter, so the password is safely quoted instead.
        $admin->exec('CREATE ROLE musagh_app LOGIN PASSWORD ' . $admin->quote($app_password));
        save_app_password_in_config($config_file, $app_password);
        $app_password = null;
    }

    $database_exists = (bool) $admin->query("SELECT 1 FROM pg_database WHERE datname = 'musagh'")->fetchColumn();
    if (!$database_exists) {
        $admin->exec("CREATE DATABASE musagh OWNER musagh_app ENCODING 'UTF8' TEMPLATE template0");
        $admin->exec('REVOKE ALL ON DATABASE musagh FROM PUBLIC');
    }
}

function save_app_password_in_config(string $config_file, string $app_password): void
{
    $config_text = file_get_contents($config_file);
    $config_text = preg_replace("/'port'(\s*)=>\s*\d+/", "'port'\$1=> " . MUSAGH_PORT, $config_text, 1);
    $config_text = preg_replace("/'password'(\s*)=>\s*'[^']*'/", "'password'\$1=> '{$app_password}'", $config_text, 1);
    file_put_contents($config_file, $config_text);
}

// --- Run the steps ---

if (!file_exists($config_file)) {
    stop_with_error('config/config.local.php is missing. Copy config.example.php to config.local.php first.');
}
if (!is_dir($root_folder)) {
    mkdir($root_folder, 0700, true);
}

$cluster_exists = file_exists($data_folder . '\\PG_VERSION');
if ($cluster_exists && !file_exists($superuser_password_file)) {
    stop_with_error("{$data_folder} exists but its superuser password file is missing. Nothing was changed.");
}
if (!$cluster_exists) {
    if (is_dir($data_folder)) {
        stop_with_error("{$data_folder} exists but is not a database cluster. Nothing was changed.");
    }
    if (is_port_open(MUSAGH_PORT)) {
        stop_with_error('Port ' . MUSAGH_PORT . ' is already used by another program. Nothing was changed.');
    }
    create_cluster($data_folder, $superuser_password_file, $setup_log_file);
}

configure_port_and_address($data_folder);

if (!is_port_open(MUSAGH_PORT)) {
    start_server($data_folder, $server_log_file, $setup_log_file);
}

create_app_user_and_database(trim(file_get_contents($superuser_password_file)), $config_file);

echo "Done. Musagh PostgreSQL is running on port " . MUSAGH_PORT . ".\n";
echo "Data folder: {$data_folder}\n";
echo "Passwords were saved to files and are not shown.\n";
