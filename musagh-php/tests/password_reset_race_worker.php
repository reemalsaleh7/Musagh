<?php
/*
 * Helper process for password_reset_test.php (concurrency checks). Not a test by itself.
 *   php password_reset_race_worker.php <start_at_unix_float> request <email> <ip>
 *   php password_reset_race_worker.php <start_at_unix_float> reset <token> <password>
 * Waits until start_at so all workers hit the database at the same moment, then prints JSON.
 */

if (PHP_SAPI !== 'cli' || $argc !== 5) {
    exit(1);
}

require_once __DIR__ . '/../src/password_reset.php';

[, $start_at, $action, $first, $second] = $argv;
get_database_connection();   // connect before the barrier
while (microtime(true) < (float) $start_at) {
    usleep(1000);
}

try {
    if ($action === 'request') {
        $_SERVER['REMOTE_ADDR'] = $second;   // the IP recorded in the activity log
        $result = request_password_reset($first, $second);
        echo json_encode(['error' => $result['error'] ?? null, 'token' => $result['email']['token'] ?? null]);
    } else {
        $result = reset_password($first, $second);
        echo json_encode(['error' => $result['error'] ?? null, 'reset' => isset($result['account'])]);
    }
} catch (Throwable $error) {
    echo json_encode(['exception' => $error->getMessage()]);
}
