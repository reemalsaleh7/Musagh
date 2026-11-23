<?php
require_once __DIR__ . '/../src/api_bootstrap.php';
require_once __DIR__ . '/../src/support_attachments.php';
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    send_json(['error' => 'METHOD_NOT_ALLOWED'], 405);
}
$account = require_signed_in_api();
try {
    $photo = find_authorized_support_screenshot($account, employee_id($_GET['id'] ?? null));
    if ($photo === null) {
        send_json(['error' => 'NOT_FOUND'], 404);
    }
    header('Content-Type: ' . $photo['mime']);
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Content-Length: ' . strlen($photo['bytes']));
    echo $photo['bytes'];
} catch (EmployeeWorkflowError $error) {
    send_json(['error' => $error->getMessage()], $error->http_status);
}
