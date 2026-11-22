<?php
/*
 * Small helper for API endpoints: sends data as JSON and stops the script.
 */

require_once __DIR__ . '/app_version.php';

function send_json(array $data, int $status_code = 200): void
{
    http_response_code($status_code);
    header('X-App-Version: ' . app_version());   // Lets an open page notice that the server was updated
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
