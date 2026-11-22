<?php
/*
 * Creates the in-app subscription reminders that are due today for every shop (expiry steps, expired, overdue).
 * Safe to run any number of times: each reminder is created once (dedupe key). It sends NO email or SMS.
 * Run daily, e.g. with Windows Task Scheduler:  C:\xampp\php\php.exe musagh-php\scripts\subscription-reminders.php
 * (Reminders are also refreshed when a manager opens the subscription page.)
 */

if (PHP_SAPI !== 'cli') {
    exit('Run this script from the command line.');
}
require_once __DIR__ . '/../src/subscription_billing.php';
date_default_timezone_set('Asia/Bahrain');

$database = get_database_connection();
$settings = get_billing_settings($database);
$before = (int) $database->query('SELECT COUNT(*) FROM subscription_notices')->fetchColumn();
foreach ($database->query("SELECT id FROM shops WHERE status <> 'cancelled'")->fetchAll(PDO::FETCH_COLUMN) as $shop_id) {
    refresh_subscription_notices($database, (int) $shop_id, get_today(), $settings);
}
$after = (int) $database->query('SELECT COUNT(*) FROM subscription_notices')->fetchColumn();
echo 'New reminders: ', $after - $before, " (in-app only, no messages sent)\n";
