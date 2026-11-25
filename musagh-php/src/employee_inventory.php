<?php
require_once __DIR__ . '/employee_common.php';
require_once __DIR__ . '/item_photos.php';

/** Financially linked items remain visible and are never archived by a branch employee. */
function employee_item_has_dependencies(PDO $db, int $id): bool
{
    $statement = $db->prepare("SELECT EXISTS(SELECT 1 FROM sale_lines WHERE item_id = :sale)
        OR EXISTS(SELECT 1 FROM return_requests WHERE item_id = :returned)
        OR EXISTS(SELECT 1 FROM transfers WHERE item_id = :transfer AND status IN ('in_transit', 'issue_reported'))
        OR EXISTS(SELECT 1 FROM discount_approvals WHERE :discount = ANY(item_ids) AND status IN ('pending', 'approved'))");
    $statement->execute(['sale' => $id, 'returned' => $id, 'transfer' => $id, 'discount' => $id]);
    return $statement->fetchColumn() === true;
}

function employee_archive_item(array $account, array $input, bool $restore = false): array
{
    $operation = $restore ? 'item_restore' : 'item_archive';
    return employee_mutation($account, 'register_inventory', $operation, $input, function ($db, $actor, $data) use ($restore, $operation) {
        $item = employee_item($db, $actor, employee_id($data['item_id'] ?? null), true);
        $reason = preg_replace('/\s+/u', ' ', employee_text($data, 'reason', 300));
        if ($item['status'] !== ($restore ? 'archived' : 'available')) {
            employee_fail('ITEM_NOT_EDITABLE', 409);
        }
        if (employee_item_has_dependencies($db, (int) $item['id'])) {
            employee_fail('ITEM_HAS_DEPENDENCIES', 409);
        }
        $status = $restore ? 'available' : 'archived';
        $db->prepare('UPDATE items SET status = :status, updated_at = now() WHERE id = :id')
            ->execute(['status' => $status, 'id' => $item['id']]);
        log_activity($actor, $restore ? 'item_restored' : 'item_archived', 'item', (string) $item['id'], $item['code'] . ($reason !== '' ? ' · ' . $reason : ''));
        return ['item_id' => (int) $item['id'], 'status' => $status];
    });
}

function employee_remove_item_photo(array $account, array $input): array
{
    $old_path = null;
    $result = employee_mutation($account, 'register_inventory', 'photo_remove', $input, function ($db, $actor, $data) use (&$old_path) {
        $item = employee_item($db, $actor, employee_id($data['item_id'] ?? null), true);
        if ($item['status'] === 'archived') {
            employee_fail('ITEM_NOT_EDITABLE', 409);
        }
        $old_path = $item['photo_path'];
        if ($old_path !== null) {
            $db->prepare('UPDATE items SET photo_path = NULL, updated_at = now() WHERE id = :id')->execute(['id' => $item['id']]);
            employee_item_event($actor, $item, 'item_photo_removed');
        }
        return ['saved' => true];
    });
    // Never unlink on persistence failure; a replay has no newly retired file.
    delete_unreferenced_item_photo_file(get_database_connection(), $old_path);
    return $result;
}
