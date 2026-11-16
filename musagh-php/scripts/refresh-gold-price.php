<?php
/*
 * Fetches a new gold price when the saved one is due (every 'refresh_minutes', 10 by default).
 * Run by Windows Task Scheduler every 10 minutes (install-gold-price-task.cmd), or by hand:
 *
 *     C:\xampp\php\php.exe musagh-php/scripts/refresh-gold-price.php
 *
 * It follows the same rules as the website (rate limits, Retry-After, one fetch at a time),
 * so running it together with open pages never causes extra provider calls.
 * Prints one line; never prints the API key. Exit code 0 = price is up to date, 1 = provider problem.
 */

if (PHP_SAPI !== 'cli') {
    exit('Run this script from the command line.');
}

require_once __DIR__ . '/../src/gold_rates.php';

date_default_timezone_set('Asia/Bahrain');   // Times in the log are Bahrain time

const SCHEDULE_SLACK_SECONDS = 60;   // A task that starts a few seconds early still fetches

$before = get_latest_gold_rate();
$error = refresh_gold_rate_if_due(false, SCHEDULE_SLACK_SECONDS);
$after = get_latest_gold_rate();
$stamp = date('Y-m-d H:i:s');

if ($error !== null) {
    $kept = $after === null ? 'no saved price yet' : 'kept the last saved price from ' . date('Y-m-d H:i', strtotime($after['fetched_at']));
    echo "[{$stamp}] Gold price NOT updated ({$error}); {$kept}.\n";
    exit(1);
}

if ($after !== null && ($before === null || $after['id'] !== $before['id'])) {
    echo "[{$stamp}] Gold price updated from {$after['source']}: 24K = " . format_fils_as_bhd((int) $after['price_per_unit_fils']) . " BHD/g.\n";
} elseif ($after !== null) {
    echo "[{$stamp}] Gold price is not due yet (last fetched " . date('Y-m-d H:i:s', strtotime($after['fetched_at'])) . ").\n";
} else {
    echo "[{$stamp}] No gold price yet; the provider is waiting for its next allowed time.\n";
}
exit(0);
