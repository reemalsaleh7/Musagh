<?php
/* Item-detail history only. Does not change the manager's activity log or its writers. */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/permissions.php';

/**
 * Legacy details are free text, not structured field snapshots. Do not try to split a
 * mixed cost/edit record and risk leaking its purchase cost. Unknown event details may
 * contain costs or internal notes, so employees receive the event but not that free text.
 */
function item_history_details_are_visible(array $account, string $action, string $details): bool
{
    if (account_can($account, 'view_cost') || $details === '') {
        return true;
    }
    if ($action === 'item_registered') {
        return preg_match('/^MS-[0-9]+ · (18|21|22|24)K · [0-9]+(?:\.[0-9]+)? g$/uD', $details) === 1;
    }
    if (in_array($action, ['item_archived', 'item_restored', 'item_status_corrected'], true) && preg_match('/^MS-[0-9]+ · [^\n]{1,700}$/uD', $details) === 1) {
        return true;
    }
    if (in_array($action, ['item_photo_changed', 'item_photo_removed', 'item_archived', 'item_restored', 'item_transfer_issue_reported',
        'item_sold', 'item_dispatched', 'item_received', 'item_return_requested', 'item_refunded'], true)) {
        return preg_match('/^MS-[0-9]+$/D', $details) === 1;
    }
    if ($action === 'item_edited') {
        return preg_match('/^MS-[0-9]+ · (type|karat|weight|making basis|making value|fees|description \(AR\)|description \(EN\)|supplier): /u', $details) === 1
            && stripos($details, 'purchase cost:') === false;
    }
    return false;
}

/**
 * Current item access and historical event access are both checked in SQL. Branch accounts
 * see only their branch's events, even when the item previously belonged to another branch.
 * Shop-wide (NULL branch) events are available only to a manager with shop-wide access.
 * Only directly recorded item events are included; sale/transfer references are not guessed.
 */
function get_item_history(?array $account, int $item_id): array
{
    if (!account_can($account, 'view_inventory')) {
        return [];
    }
    $branches = get_allowed_branch_ids($account);
    if ($branches === []) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($branches), '?'));
    $event_scope = "l.branch_id IN ({$placeholders})";
    if ($account['role'] === 'manager') {
        $event_scope = "({$event_scope} OR l.branch_id IS NULL)";
    }
    $statement = get_database_connection()->prepare(
        "SELECT l.id, l.action, l.details, l.created_at, a.display_name_ar, a.display_name_en
           FROM items i
           JOIN branches b ON b.id = i.branch_id AND b.shop_id = i.shop_id
           JOIN activity_log l ON l.record_type = 'item' AND l.record_id = i.id::text AND l.shop_id = i.shop_id
           LEFT JOIN accounts a ON a.id = l.account_id AND (a.shop_id = l.shop_id OR a.role = 'admin')
          WHERE i.id = ? AND i.shop_id = ? AND i.branch_id IN ({$placeholders})
            AND {$event_scope}
          ORDER BY l.created_at ASC, l.id ASC"
    );
    $statement->execute(array_merge([$item_id, $account['shop_id']], $branches, $branches));
    $history = $statement->fetchAll();
    foreach ($history as &$entry) {
        $entry['details_restricted'] = !item_history_details_are_visible($account, $entry['action'], $entry['details']);
        if ($entry['details_restricted']) {
            $entry['details'] = ''; // Keep restricted details out of the presentation layer entirely.
        }
    }
    unset($entry);
    return $history;
}
