<?php
/*
 * "Item journey" (Item traceability): what actually happened to ONE item, newest first, built ONLY from what the
 * system already saved - nothing is recalculated or guessed:
 *   - the item's own events in activity_log (registration, edits with old -> new, photo changes, archive / restore with
 *     their reason, release after inspection), written inside the same transaction as each operation;
 *   - transfers (sent, received, issue reported, issue resolved), discount requests and decisions, sales (the invoice
 *     and the price SAVED at sale time) and return requests (request, decision, refund, condition), read from their
 *     own tables. The matching activity_log rows (item_dispatched, item_sold ...) are NOT shown again, so one fact
 *     appears once.
 * Not recorded by the system (so never shown): label printing.
 *
 * Access (checked in every query): a manager sees items of the own shop; a branch account sees an item that is in its
 * branch now, and only the events of its own branch (as the existing item history). Purchase cost and its changes are
 * left out for accounts without "view_cost". Platform administrators have no access (no "view_inventory").
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/money.php';

const JOURNEY_KINDS = ['register', 'edit', 'status', 'transfer', 'discount', 'sale', 'return'];
// activity_log actions already covered by their own tables (never shown twice)
const JOURNEY_LOG_ACTIONS = ['item_registered', 'item_edited', 'item_photo_changed', 'item_photo_removed', 'item_archived', 'item_restored', 'item_released'];

/** The item if the account may open its journey, with its type, branch name and code; else null. */
function journey_item(array $account, int $item_id): ?array
{
    if (!account_can($account, 'view_inventory') || empty($account['shop_id'])) {
        return null;
    }
    $branches = get_allowed_branch_ids($account);
    if ($branches === []) {
        return null;
    }
    $placeholders = implode(',', array_fill(0, count($branches), '?'));
    $statement = get_database_connection()->prepare(
        "SELECT i.*, b.name_ar AS branch_name_ar, b.name_en AS branch_name_en
           FROM items i JOIN branches b ON b.id = i.branch_id AND b.shop_id = i.shop_id
          WHERE i.id = ? AND i.shop_id = ? AND i.branch_id IN ({$placeholders})"
    );
    $statement->execute(array_merge([$item_id, (int) $account['shop_id']], $branches));
    $item = $statement->fetch();
    return $item === false ? null : $item;
}

/** Splits an item_edited text ("CODE · weight: 3.000 g → 3.200 g; fees: ...") into [label, old, new] changes. */
function journey_parse_changes(string $details, bool $can_cost): array
{
    $text = preg_replace('/^[^·]*·\s*/u', '', $details, 1);
    $changes = [];
    foreach (preg_split('/;\s*/u', (string) $text) as $part) {
        if (!$can_cost && stripos($part, 'purchase cost') !== false) {
            continue;   // never shown to accounts without "view_cost"
        }
        if (!preg_match('/^(.+?):\s*(.*?)\s*→\s*(.*)$/u', trim($part), $m)) {
            continue;
        }
        if (!$can_cost && stripos($m[1], 'purchase cost') !== false) {
            continue;   // never shown to accounts without "view_cost"
        }
        $changes[] = ['field' => $m[1], 'old' => $m[2], 'new' => $m[3]];
    }
    return $changes;
}

/** The text after "CODE · " in a log detail (a reason or a note), or ''. */
function journey_note(string $details): string
{
    $parts = preg_split('/\s·\s/u', $details, 2);
    return trim((string) ($parts[1] ?? ''));
}

/** All events of the item the account may see, newest first. */
function journey_events(array $account, array $item): array
{
    $database = get_database_connection();
    $shop = (int) $account['shop_id'];
    $id = (int) $item['id'];
    $can_cost = account_can($account, 'view_cost');
    $is_manager = $account['role'] === 'manager';
    $allowed = get_allowed_branch_ids($account);
    $in_scope = fn (?int $branch) => $is_manager || ($branch !== null && in_array($branch, $allowed, true));
    $events = [];
    $add = function (string $kind, string $type, ?string $at, ?int $actor, ?int $branch, array $data = []) use (&$events) {
        if ($at !== null) {
            $events[] = ['kind' => $kind, 'type' => $type, 'at' => $at, 'actor' => $actor, 'branch' => $branch, 'data' => $data, 'order' => count($events)];
        }
    };

    // 1) The item's own events (activity_log)
    $placeholders = implode(',', array_fill(0, count(JOURNEY_LOG_ACTIONS), '?'));
    $statement = $database->prepare(
        "SELECT action, details, created_at, account_id, branch_id FROM activity_log
          WHERE shop_id = ? AND record_type = 'item' AND record_id = ? AND action IN ({$placeholders}) ORDER BY created_at, id"
    );
    $statement->execute(array_merge([$shop, (string) $id], JOURNEY_LOG_ACTIONS));
    $registered = false;
    foreach ($statement->fetchAll() as $row) {
        $registered = $registered || $row['action'] === 'item_registered';   // recorded, even if in a branch this account cannot see
        $branch = $row['branch_id'] === null ? null : (int) $row['branch_id'];
        if (!$in_scope($branch) && !($is_manager && $branch === null)) {
            continue;
        }
        $actor = $row['account_id'] === null ? null : (int) $row['account_id'];
        switch ($row['action']) {
            case 'item_registered':
                $add('register', 'registered', $row['created_at'], $actor, $branch, ['note' => journey_note($row['details'])]);
                break;
            case 'item_edited':
                $changes = journey_parse_changes((string) $row['details'], $can_cost);
                $add('edit', 'edited', $row['created_at'], $actor, $branch, ['changes' => $changes, 'hidden' => $changes === []]);
                break;
            case 'item_photo_changed':
            case 'item_photo_removed':
                $add('edit', $row['action'] === 'item_photo_changed' ? 'photo_changed' : 'photo_removed', $row['created_at'], $actor, $branch);
                break;
            case 'item_archived':
            case 'item_restored':
                $add('status', $row['action'] === 'item_archived' ? 'archived' : 'restored', $row['created_at'], $actor, $branch, ['reason' => journey_note($row['details'])]);
                break;
            case 'item_released':
                $add('status', 'released', $row['created_at'], $actor, $branch, ['note' => journey_note($row['details'])]);
                break;
        }
    }
    if (!$registered && $is_manager) {
        // Older data without the registration event: the item's own creation time and creator (marked as such). Only for
        // the manager: the branch that registered it is unknown, so a branch account is not shown another branch's step.
        $add('register', 'registered', $item['created_at'], $item['created_by'] === null ? null : (int) $item['created_by'], null, ['from_item' => true]);
    }

    // 2) Transfers
    $statement = $database->prepare('SELECT * FROM transfers WHERE shop_id = :shop AND item_id = :id ORDER BY dispatched_at, id');
    $statement->execute(['shop' => $shop, 'id' => $id]);
    foreach ($statement->fetchAll() as $t) {
        $from = (int) $t['from_branch_id'];
        $to = (int) $t['to_branch_id'];
        if (!$in_scope($from) && !$in_scope($to)) {
            continue;
        }
        $base = ['transfer_id' => (int) $t['id'], 'from' => $from, 'to' => $to];
        $add('transfer', 'dispatched', $t['dispatched_at'], (int) $t['dispatched_by'], $from, $base + ['note' => (string) $t['note']]);
        $add('transfer', 'received', $t['received_at'], $t['received_by'] === null ? null : (int) $t['received_by'], $to, $base);
        $add('transfer', 'issue', $t['issue_reported_at'], $t['issue_reported_by'] === null ? null : (int) $t['issue_reported_by'], $to, $base + ['reason' => (string) $t['issue_reason']]);
        $add('transfer', 'resolved', $t['resolved_at'], $t['resolved_by'] === null ? null : (int) $t['resolved_by'], null,
            $base + ['outcome' => (string) $t['resolution_outcome'], 'note' => (string) $t['resolution_note']]);
    }

    // 3) Discount requests that include this item
    $statement = $database->prepare('SELECT * FROM discount_approvals WHERE shop_id = :shop AND :id = ANY(item_ids) ORDER BY requested_at, id');
    $statement->execute(['shop' => $shop, 'id' => $id]);
    foreach ($statement->fetchAll() as $d) {
        $branch = (int) $d['branch_id'];
        if (!$in_scope($branch)) {
            continue;
        }
        $base = ['request_id' => (int) $d['id'], 'subtotal' => (int) $d['subtotal_fils'], 'discount' => (int) $d['discount_fils'],
            'items' => count(array_filter(explode(',', trim((string) $d['item_ids'], '{}'))))];
        $add('discount', 'discount_requested', $d['requested_at'], (int) $d['requested_by'], $branch, $base + ['note' => (string) $d['note']]);
        if ($d['decided_at'] !== null) {
            $add('discount', $d['status'] === 'rejected' ? 'discount_rejected' : 'discount_approved', $d['decided_at'],
                $d['decided_by'] === null ? null : (int) $d['decided_by'], $branch, $base + ['reason' => (string) $d['decision_reason']]);
        }
    }

    // 4) Sales: the invoice and the price saved at sale time
    $statement = $database->prepare(
        'SELECT l.*, s.invoice_no, s.created_at AS sold_at, s.account_id AS seller_id, s.branch_id AS sale_branch_id, s.id AS sale_id
           FROM sale_lines l JOIN sales s ON s.id = l.sale_id WHERE s.shop_id = :shop AND l.item_id = :id ORDER BY s.created_at, l.id'
    );
    $statement->execute(['shop' => $shop, 'id' => $id]);
    foreach ($statement->fetchAll() as $l) {
        $branch = (int) $l['sale_branch_id'];
        if (!$in_scope($branch)) {
            continue;
        }
        $add('sale', 'sold', $l['sold_at'], (int) $l['seller_id'], $branch, ['sale_id' => (int) $l['sale_id'], 'invoice_no' => $l['invoice_no'],
            'total' => (int) $l['total_fils'], 'gold' => (int) $l['gold_fils'], 'making' => (int) $l['making_fils'], 'fees' => (int) $l['fees_fils'],
            'discount' => (int) $l['discount_fils'], 'vat' => (int) $l['vat_fils'], 'rate' => (int) $l['karat_rate_fils'], 'karat' => (int) $l['karat'],
            'weight' => (int) $l['weight_mg'], 'rate_source' => (string) $l['rate_source'], 'rate_at' => $l['rate_fetched_at']]);
    }

    // 5) Returns: request, decision, refund (and the condition the item came back in)
    $statement = $database->prepare(
        'SELECT r.*, s.invoice_no FROM return_requests r JOIN sales s ON s.id = r.sale_id WHERE r.shop_id = :shop AND r.item_id = :id ORDER BY r.requested_at, r.id'
    );
    $statement->execute(['shop' => $shop, 'id' => $id]);
    foreach ($statement->fetchAll() as $r) {
        $branch = (int) $r['branch_id'];
        if (!$in_scope($branch)) {
            continue;
        }
        $base = ['return_id' => (int) $r['id'], 'invoice_no' => $r['invoice_no'], 'sale_id' => (int) $r['sale_id'], 'paid' => (int) $r['paid_fils']];
        $add('return', 'return_requested', $r['requested_at'], (int) $r['requested_by'], $branch, $base + ['reason' => (string) $r['reason']]);
        if ($r['decided_at'] !== null) {
            $add('return', in_array($r['status'], ['approved', 'refunded'], true) ? 'return_approved' : 'return_rejected', $r['decided_at'],
                $r['decided_by'] === null ? null : (int) $r['decided_by'], $branch, $base + ['reason' => (string) $r['decision_reason']]);
        }
        if ($r['refunded_at'] !== null) {
            $add('return', 'refunded', $r['refunded_at'], $r['refunded_by'] === null ? null : (int) $r['refunded_by'], $branch,
                $base + ['refund' => $r['refund_fils'] === null ? null : (int) $r['refund_fils'], 'method' => (string) $r['refund_method'],
                    'condition' => (string) $r['item_condition'], 'restocked' => $r['restocked']]);
        }
    }

    // Names of the people (this shop's accounts and platform administrators only) and of the branches
    $ids = array_values(array_unique(array_filter(array_column($events, 'actor'))));
    $names = [];
    if ($ids !== []) {
        $statement = $database->prepare('SELECT id, display_name_ar, display_name_en FROM accounts WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') AND (shop_id = ? OR role = \'admin\')');
        $statement->execute(array_merge($ids, [$shop]));
        foreach ($statement->fetchAll() as $row) {
            $names[(int) $row['id']] = [$row['display_name_ar'], $row['display_name_en']];
        }
    }
    $statement = $database->prepare('SELECT id, name_ar, name_en FROM branches WHERE shop_id = :shop');
    $statement->execute(['shop' => $shop]);
    $branch_names = [];
    foreach ($statement->fetchAll() as $row) {
        $branch_names[(int) $row['id']] = [$row['name_ar'], $row['name_en']];
    }
    foreach ($events as &$event) {
        $event['actor_name'] = $event['actor'] !== null ? ($names[$event['actor']] ?? null) : null;
        $event['branch_name'] = $event['branch'] !== null ? ($branch_names[$event['branch']] ?? null) : null;
        foreach (['from', 'to'] as $k) {
            if (isset($event['data'][$k])) {
                $event['data'][$k . '_name'] = $branch_names[$event['data'][$k]] ?? ['—', '—'];
            }
        }
    }
    unset($event);
    // Newest first, to the microsecond (steps done within the same second keep their real order)
    foreach ($events as &$event) {
        $event['moment'] = (new DateTimeImmutable($event['at']))->format('U.u');
    }
    unset($event);
    usort($events, fn ($a, $b) => [strlen($b['moment']), $b['moment'], $b['order']] <=> [strlen($a['moment']), $a['moment'], $a['order']]);
    return $events;
}
