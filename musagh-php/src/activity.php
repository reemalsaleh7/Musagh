<?php
/*
 * Activity log (FR25): records who did what and when.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/request.php';

function log_activity(?array $account, string $action, string $record_type = '', string $record_id = '', string $details = ''): void
{
    $statement = get_database_connection()->prepare(
        'INSERT INTO activity_log (shop_id, branch_id, account_id, action, record_type, record_id, details, ip_address)
         VALUES (:shop_id, :branch_id, :account_id, :action, :record_type, :record_id, :details, :ip_address)'
    );
    $statement->execute([
        'shop_id'     => $account['shop_id'] ?? null,
        'branch_id'   => $account['branch_id'] ?? null,
        'account_id'  => $account['id'] ?? null,
        'action'      => $action,
        'record_type' => $record_type,
        'record_id'   => $record_id,
        'details'     => $details,
        'ip_address'  => get_client_ip(),
    ]);
}
