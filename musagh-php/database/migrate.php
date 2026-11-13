<?php
/*
 * Applies database changes (migrations) that have not been applied yet.
 * Run from the project folder:   C:\xampp\php\php.exe musagh-php/database/migrate.php
 *
 * - schema.sql is the starting point (created by install.php).
 * - Later changes are files in database/migrations/, named 002_..., 003_... and applied in order.
 * - Each file runs inside a transaction and is recorded in the schema_migrations table,
 *   so it never runs twice and existing data is kept.
 */

if (PHP_SAPI !== 'cli') {
    exit('Run this script from the command line.');
}

require_once __DIR__ . '/../src/database.php';

function create_migrations_table(PDO $database): void
{
    $database->exec(
        'CREATE TABLE IF NOT EXISTS schema_migrations (
            filename   TEXT PRIMARY KEY,
            applied_at TIMESTAMPTZ NOT NULL DEFAULT now()
        )'
    );
}

function get_applied_migrations(PDO $database): array
{
    return $database->query('SELECT filename FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
}

function apply_migration(PDO $database, string $path): void
{
    $database->beginTransaction();
    try {
        $database->exec(file_get_contents($path));
        $database->prepare('INSERT INTO schema_migrations (filename) VALUES (:filename)')
            ->execute(['filename' => basename($path)]);
        $database->commit();
    } catch (Throwable $error) {
        $database->rollBack();
        throw $error;
    }
}

function run_pending_migrations(PDO $database): int
{
    create_migrations_table($database);
    $applied = get_applied_migrations($database);
    $files = glob(__DIR__ . '/migrations/*.sql');
    sort($files);

    $count = 0;
    foreach ($files as $path) {
        if (in_array(basename($path), $applied, true)) {
            continue;
        }
        echo 'Applying ' . basename($path) . " ...\n";
        apply_migration($database, $path);
        $count++;
    }
    return $count;
}

// Run directly (not when included by install.php)
if (realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    $count = run_pending_migrations(get_database_connection());
    echo $count === 0 ? "The database is up to date.\n" : "Done: {$count} migration(s) applied.\n";
}
