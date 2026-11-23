<?php
/* Live inventory authorization. Call inside the write transaction, before locking items. */
require_once __DIR__ . '/permissions.php';

function inventory_read_id($value): ?int
{
    return (is_int($value) || is_string($value)) && preg_match('/^[0-9]{1,18}$/D', (string) $value)
        && (int) $value > 0 ? (int) $value : null;
}

function inventory_live_actor(PDO $database, array $account): ?array
{
    // Manager branch/account writes lock the shop first. Use that order too, so a permission
    // change never holds the shop while waiting on an account lock held by this request.
    $shop = $database->prepare('SELECT id FROM shops WHERE id = :id FOR SHARE');
    $shop->execute(['id' => $account['shop_id']]);
    if ($shop->fetchColumn() === false) return null;
    $statement = $database->prepare('SELECT a.*, s.status AS shop_status FROM accounts a
        JOIN shops s ON s.id = a.shop_id WHERE a.id = :id FOR SHARE OF a, s');
    $statement->execute(['id' => $account['id']]);
    $actor = $statement->fetch();
    if (!$actor || !in_array($actor['role'], ['manager', 'branch'], true)
        || (int) $actor['shop_id'] !== (int) $account['shop_id']) {
        return null;
    }
    if ($actor['role'] === 'branch') {
        $statement = $database->prepare('SELECT is_active FROM branches WHERE id = :id AND shop_id = :shop FOR SHARE');
        $statement->execute(['id' => $actor['branch_id'], 'shop' => $actor['shop_id']]);
        $actor['branch_is_active'] = $statement->fetchColumn() === true;
    }
    return account_may_sign_in($actor) && account_can($actor, 'register_inventory') ? $actor : null;
}

function inventory_item_is_authorized(PDO $database, array $actor, array $item): bool
{
    if ((int) $item['shop_id'] !== (int) $actor['shop_id']
        || ($actor['role'] === 'branch' && (int) $item['branch_id'] !== (int) $actor['branch_id'])) {
        return false;
    }
    $statement = $database->prepare('SELECT id FROM branches WHERE id = :id AND shop_id = :shop AND is_active FOR SHARE');
    $statement->execute(['id' => $item['branch_id'], 'shop' => $actor['shop_id']]);
    return $statement->fetchColumn() !== false;
}
