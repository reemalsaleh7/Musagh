<?php
/*
 * Creates the Musagh tables on an empty database, then applies all migrations.
 * Run from the project folder:   C:\xampp\php\php.exe musagh-php/database/install.php
 *
 * It refuses to recreate tables that already exist, so existing data is never overwritten.
 * On an existing database, run migrate.php instead to apply new changes.
 */

if (PHP_SAPI !== 'cli') {
    exit('Run this script from the command line.');
}

require_once __DIR__ . '/../src/database.php';
require_once __DIR__ . '/migrate.php';

function tables_already_exist(PDO $database): bool
{
    $statement = $database->query("SELECT to_regclass('public.accounts') IS NOT NULL");
    return (bool) $statement->fetchColumn();
}

try {
    $database = get_database_connection();
} catch (Throwable $error) {
    fwrite(STDERR, "Cannot connect to the database. Check config/config.local.php.\n" . $error->getMessage() . "\n");
    exit(1);
}

if (tables_already_exist($database)) {
    echo "The tables already exist. Use migrate.php to apply new changes.\n";
    exit(0);
}

$database->exec(file_get_contents(__DIR__ . '/schema.sql'));   // Has its own BEGIN/COMMIT
echo "Done: the Musagh tables were created.\n";

$count = run_pending_migrations($database);
echo "{$count} migration(s) applied.\n";
