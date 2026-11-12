<?php
/*
 * GET /api/health.php
 * Reports whether PHP is running and whether the database can be reached.
 * Never returns passwords or connection details.
 */

require_once __DIR__ . '/../../src/database.php';
require_once __DIR__ . '/../../src/json_response.php';

function check_database_status(): string
{
    if (load_config() === null) {
        return 'not_configured';
    }

    try {
        get_database_connection()->query('SELECT 1');
        return 'connected';
    } catch (Throwable $error) {
        error_log('Health check database error: ' . $error->getMessage());
        return 'connection_failed';
    }
}

send_json([
    'php'      => PHP_VERSION,
    'database' => check_database_status(),
]);
