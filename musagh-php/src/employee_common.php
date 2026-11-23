<?php
require_once __DIR__ . '/inventory.php';

class EmployeeWorkflowError extends RuntimeException
{
    public function __construct(string $code, public readonly int $http_status = 422)
    {
        parent::__construct($code);
    }
}

function employee_fail(string $code, int $status = 422): never
{
    throw new EmployeeWorkflowError($code, $status);
}

/** Reload live permissions; mutations hold account/shop/branch share locks until commit. */
function employee_actor(array $account, string $capability, bool $lock = false): array
{
    if ($lock) {
        // Match manager account/branch changes: shop, then account/branch, then domain rows.
        $shop = get_database_connection()->prepare('SELECT id FROM shops WHERE id = :id FOR SHARE');
        $shop->execute(['id' => $account['shop_id']]);
        if ($shop->fetchColumn() === false) employee_fail('FORBIDDEN', 403);
    }
    $sql = 'SELECT a.*, s.status AS shop_status
              FROM accounts a JOIN shops s ON s.id = a.shop_id
              WHERE a.id = :id';
    $statement = get_database_connection()->prepare($sql . ($lock ? ' FOR SHARE OF a, s' : ''));
    $statement->execute(['id' => $account['id']]);
    $actor = $statement->fetch();
    if (!$actor || !in_array($actor['role'], ['branch', 'manager'], true)
        || (int) $actor['shop_id'] !== (int) ($account['shop_id'] ?? 0)) {
        employee_fail('FORBIDDEN', 403);
    }
    if ($actor['role'] === 'manager') {
        // Resolve from the server session and this shop's branches, never a submitted branch/account value.
        // Keep the real manager role/ID: branch context is not impersonation of the shared branch account.
        require_once __DIR__ . '/navigation.php';
        $branch = get_active_branch($actor, list_account_branches($actor));
        $actor['branch_id'] = $branch['id'] ?? null;
    }
    $branch = get_database_connection()->prepare('SELECT is_active FROM branches WHERE id = :id AND shop_id = :shop'
        . ($lock ? ' FOR SHARE' : ''));
    $branch->execute(['id' => $actor['branch_id'], 'shop' => $actor['shop_id']]);
    $actor['branch_is_active'] = $branch->fetchColumn() === true;
    if (!account_may_sign_in($actor) || !account_can($actor, $capability)) employee_fail('FORBIDDEN', 403);
    if (!$actor['branch_is_active']) employee_fail($actor['role'] === 'manager' ? 'NO_ACTIVE_BRANCH' : 'FORBIDDEN', 403);
    return $actor;
}

function employee_id($value): int
{
    if ((!is_int($value) && !is_string($value)) || !ctype_digit((string) $value)
        || (int) $value < 1 || strlen((string) $value) > 18) {
        employee_fail('VALIDATION');
    }
    return (int) $value;
}

function employee_text(array $input, string $key, int $max, bool $required = false): string
{
    if (array_key_exists($key, $input) && (!is_string($input[$key]) || str_contains($input[$key], "\0") || !mb_check_encoding($input[$key], 'UTF-8'))) {
        employee_fail('VALIDATION');
    }
    $text = get_string_field($input, $key);
    if (($required && $text === '') || mb_strlen($text) > $max) {
        employee_fail('VALIDATION');
    }
    return $text;
}

function employee_hash($data): string
{
    return hash('sha256', json_encode(canonical_registration_payload($data), JSON_THROW_ON_ERROR));
}

/** Response, domain writes and audit entries are one transaction; failed operations leave no key. */
function employee_mutation(array $account, string $capability, string $operation, array $input, callable $work): array
{
    $key = get_string_field($input, 'idempotency_key');
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{15,127}$/D', $key)) {
        employee_fail('IDEMPOTENCY_KEY_INVALID');
    }
    unset($input['idempotency_key'], $input['operation']);
    $hash = employee_hash($input);
    $db = get_database_connection();
    $db->beginTransaction();
    try {
        $actor = employee_actor($account, $capability, true);
        $statement = $db->prepare('INSERT INTO employee_operation_requests
            (account_id, operation, request_key, shop_id, branch_id, payload_hash)
            VALUES (:actor, :operation, :key, :shop, :branch, :hash)
            ON CONFLICT (account_id, operation, request_key) DO NOTHING RETURNING account_id');
        $identity = ['actor' => $actor['id'], 'operation' => $operation, 'key' => $key];
        $statement->execute($identity + ['shop' => $actor['shop_id'], 'branch' => $actor['branch_id'], 'hash' => $hash]);
        if ($statement->fetchColumn() === false) {
            $statement = $db->prepare('SELECT payload_hash, response, shop_id, branch_id FROM employee_operation_requests
                WHERE account_id = :actor AND operation = :operation AND request_key = :key');
            $statement->execute($identity);
            $previous = $statement->fetch();
            if (!$previous || !hash_equals($previous['payload_hash'], $hash)
                || (int) $previous['shop_id'] !== (int) $actor['shop_id'] || (int) $previous['branch_id'] !== (int) $actor['branch_id']) {
                employee_fail('IDEMPOTENCY_KEY_CONFLICT', 409);
            }
            if ($previous['response'] === null) {
                throw new RuntimeException('Missing committed employee operation response');
            }
            $result = json_decode($previous['response'], true, 512, JSON_THROW_ON_ERROR);
        } else {
            $result = $work($db, $actor, $input, $key);
            $db->prepare('UPDATE employee_operation_requests SET response = :response
                WHERE account_id = :actor AND operation = :operation AND request_key = :key')
                ->execute($identity + ['response' => json_encode($result, JSON_THROW_ON_ERROR)]);
        }
        $db->commit();
        return $result;
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

function employee_insert(PDO $db, string $table, array $values): int
{
    // Table/column names are exclusively supplied by these backend modules, never request data.
    $columns = array_keys($values);
    $statement = $db->prepare('INSERT INTO ' . $table . ' (' . implode(', ', $columns) . ') VALUES (:'
        . implode(', :', $columns) . ') RETURNING id');
    $statement->execute($values);
    return (int) $statement->fetchColumn();
}

function employee_item(PDO $db, array $actor, int $id, bool $lock = false): array
{
    $statement = $db->prepare('SELECT * FROM items WHERE id = :id AND shop_id = :shop AND branch_id = :branch'
        . ($lock ? ' FOR UPDATE' : ''));
    $statement->execute(['id' => $id, 'shop' => $actor['shop_id'], 'branch' => $actor['branch_id']]);
    $item = $statement->fetch();
    if (!$item) {
        employee_fail('NOT_FOUND', 404);
    }
    return $item;
}

function employee_item_event(array $actor, array $item, string $action): void
{
    log_activity($actor, $action, 'item', (string) $item['id'], $item['code']);
}
