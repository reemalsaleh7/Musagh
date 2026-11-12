<?php
/*
 * Opens one PDO connection to PostgreSQL and reuses it for the whole request.
 * All queries in the app must use prepared statements through this connection.
 */

require_once __DIR__ . '/config.php';

function get_database_connection(): PDO
{
    static $connection = null;

    if ($connection !== null) {
        return $connection;
    }

    $config = load_config();
    if ($config === null) {
        throw new RuntimeException('Missing config/config.local.php');
    }

    $db = $config['database'];
    $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $db['host'], $db['port'], $db['name']);

    $connection = new PDO($dsn, $db['user'], $db['password'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION, // Throw on every SQL error
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,                  // Real server-side prepared statements
    ]);

    return $connection;
}
