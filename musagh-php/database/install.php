<?php
/*
 * Creates the Musagh tables.
 * Run from the project folder:   C:\xampp\php\php.exe musagh-php/database/install.php
 *
 * It refuses to run twice so existing data is never overwritten.
 */

if (PHP_SAPI !== 'cli') {
    exit('Run this script from the command line.');
}

require_once __DIR__ . '/../src/database.php';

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
    echo "The tables already exist. Nothing was changed.\n";
    exit(0);
}

$schema_sql = file_get_contents(__DIR__ . '/schema.sql');
$database->exec($schema_sql);   // schema.sql has its own BEGIN/COMMIT, so it is all-or-nothing

echo "Done: the Musagh tables were created.\n";
