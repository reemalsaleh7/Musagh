<?php
// Disposable HTTP tests only: refuse every request unless its database process and identity are verified.
require_once __DIR__ . '/member3_test_guard.php';
member3_test_database();
// Fault injection exists only in this guarded test router, never in a public endpoint.
if (($_SERVER['HTTP_X_M3_AUDIT_FAILURE'] ?? '') === '1') $_SERVER['REMOTE_ADDR'] = [];
header('X-Musagh-Test-Database: ' . load_config()['database']['name']);
return false;
