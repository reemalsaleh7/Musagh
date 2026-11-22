<?php
/*
 * Inventory movements for the shop manager (reports-movements.php): what was recorded during a period.
 *
 * Reported, each from the record that saves its time (one row per event, so nothing is counted twice):
 *   - registered         items.created_at, the item's current branch, karat, type and weight
 *   - sold               sales.created_at + sale_lines (karat, type and weight saved on the invoice line)
 *   - dispatched         transfers.dispatched_at, from the sending branch
 *   - received           transfers.received_at, or resolved_at when a reported issue was resolved as
 *                        "received" (a transfer is received in one of the two ways, never both)
 *   - transfer_returned  transfers.resolved_at when an issue was resolved as "returned to source"
 *   - refunded           return_requests.refunded_at + the sale line's values; split (not added) into
 *                        items put back in stock and items sent to inspection (return_requests.restocked)
 *   Transfers use the item's CURRENT karat, type and weight (transfers do not save them).
 *
 * NOT reported (the page says so instead of showing zero):
 *   - Release of an inspected item back into stock (no time is saved for it), inventory adjustments
 *     (no place to record them), and opening / closing stock balances (they would need all of these).
 *
 * Honesty about the grouping: an item's branch, karat, type and weight are its CURRENT values.
 * Items edited after registration (items.updated_at) or moved between branches (a transfers row)
 * are counted and the page warns that the breakdown may differ from the time of registration.
 *
 * Read only. Every query is limited to the manager's own shop; filters accept only the shop's values.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/report_periods.php';
require_once __DIR__ . '/inventory_reports.php';

/** Filters: the period plus branch, karat and item type (as in the current inventory report). */
function read_movement_filters(array $query, array $choices, ?DateTimeImmutable $now = null): array
{
    $filters = read_report_filters($query, $choices);
    unset($filters['status']);   // Registrations are counted whatever the item's status is today
    $filters['period'] = resolve_report_period($query, $now);
    return $filters;
}

/** WHERE clause for items registered in the period, in the shop, with the filters (alias "i"). */
function movement_conditions(int $shop_id, array $filters): array
{
    $conditions = ['i.shop_id = :shop_id', 'i.created_at >= :period_start', 'i.created_at < :period_end'];
    $params = [
        'shop_id'      => $shop_id,
        'period_start' => period_time_param($filters['period']['start']),
        'period_end'   => period_time_param($filters['period']['end']),
    ];
    foreach (['branch_id' => 'i.branch_id', 'karat' => 'i.karat', 'type' => 'i.item_type'] as $key => $column) {
        if ($filters[$key] !== null) {
            $conditions[] = "{$column} = :{$key}";
            $params[$key] = $filters[$key];
        }
    }
    return [implode(' AND ', $conditions), $params];
}

/** Empty totals for one group of registrations. */
function empty_registration_totals(): array
{
    return ['count' => 0, 'weight_mg' => 0, 'cost_fils' => 0];
}

function add_registration_totals(array &$totals, array $row): void
{
    $totals['count'] += (int) $row['count'];
    $totals['weight_mg'] += (int) $row['weight_mg'];
    $totals['cost_fils'] += (int) $row['cost_fils'];
}

/**
 * Registrations in the period: summary, by_branch, by_karat, by_type, timeline (every day or month,
 * zeros included), edited_count (changed after registration), moved_count (moved between branches).
 */
function build_registration_report(int $shop_id, array $filters, array $choices): array
{
    $period = $filters['period'];
    [$where, $params] = movement_conditions($shop_id, $filters);
    $bucket_format = $period['granularity'] === 'day' ? 'YYYY-MM-DD' : 'YYYY-MM';

    $statement = get_database_connection()->prepare(
        "SELECT i.branch_id, i.karat, i.item_type,
                to_char(i.created_at AT TIME ZONE '" . REPORT_TIMEZONE . "', '{$bucket_format}') AS bucket,
                COUNT(*) AS count, SUM(i.weight_mg) AS weight_mg, SUM(i.cost_fils) AS cost_fils
           FROM items i
          WHERE {$where}
          GROUP BY 1, 2, 3, 4"
    );
    $statement->execute($params);

    $summary = empty_registration_totals();
    $by_branch = [];
    foreach ($choices['branches'] as $branch) {
        if ($filters['branch_id'] === null || $filters['branch_id'] === (int) $branch['id']) {
            $by_branch[(int) $branch['id']] = empty_registration_totals() + ['branch' => $branch];
        }
    }
    $by_karat = [];
    foreach (KARATS as $karat) {
        if ($filters['karat'] === null || $filters['karat'] === $karat) {
            $by_karat[$karat] = empty_registration_totals();
        }
    }
    $by_type = [];
    $timeline = array_fill_keys(period_buckets($period), empty_registration_totals());

    foreach ($statement->fetchAll() as $row) {
        add_registration_totals($summary, $row);
        if (isset($by_branch[(int) $row['branch_id']])) {
            add_registration_totals($by_branch[(int) $row['branch_id']], $row);
        }
        add_registration_totals($by_karat[(int) $row['karat']], $row);
        $by_type[$row['item_type']] ??= empty_registration_totals();
        add_registration_totals($by_type[$row['item_type']], $row);
        if (isset($timeline[$row['bucket']])) {
            add_registration_totals($timeline[$row['bucket']], $row);
        }
    }
    uasort($by_type, fn ($a, $b) => [$b['count'], $b['weight_mg']] <=> [$a['count'], $a['weight_mg']]);

    // Items whose current values may differ from the time of registration
    $changes = get_database_connection()->prepare(
        "SELECT COUNT(*) FILTER (WHERE i.updated_at IS NOT NULL) AS edited,
                COUNT(*) FILTER (WHERE EXISTS (SELECT 1 FROM transfers t WHERE t.item_id = i.id)) AS moved
           FROM items i WHERE {$where}"
    );
    $changes->execute($params);
    $counts = $changes->fetch();

    return [
        'summary'      => $summary,
        'by_branch'    => $by_branch,
        'by_karat'     => $by_karat,
        'by_type'      => $by_type,
        'timeline'     => $timeline,
        'edited_count' => (int) $counts['edited'],
        'moved_count'  => (int) $counts['moved'],
    ];
}

/** Every item registered in the period (for the CSV file), oldest first. */
function list_registered_items(int $shop_id, array $filters): array
{
    [$where, $params] = movement_conditions($shop_id, $filters);
    $statement = get_database_connection()->prepare(
        "SELECT i.id, i.code, i.item_type, i.karat, i.weight_mg, i.cost_fils, i.status, i.description_ar, i.description_en,
                to_char(i.created_at AT TIME ZONE '" . REPORT_TIMEZONE . "', 'YYYY-MM-DD HH24:MI') AS registered_at,
                i.updated_at IS NOT NULL AS edited,
                EXISTS (SELECT 1 FROM transfers t WHERE t.item_id = i.id) AS moved,
                b.name_ar AS branch_name_ar, b.name_en AS branch_name_en
           FROM items i JOIN branches b ON b.id = i.branch_id
          WHERE {$where}
          ORDER BY i.created_at, i.id"
    );
    $statement->execute($params);
    return $statement->fetchAll();
}

/* ---------- All recorded movements ---------- */

/** Movement kinds, in the order they are shown. */
const MOVEMENT_KINDS = ['registered', 'sold', 'dispatched', 'received', 'transfer_returned', 'refunded'];

/**
 * Every recorded movement as one row: kind, shop, time, branch, karat, item type, weight, item, restocked.
 * Each source row gives at most one row per kind, so an event is never counted twice.
 */
const MOVEMENT_EVENTS_SQL = "
    SELECT 'registered' AS kind, i.shop_id, i.created_at AS moved_at, i.branch_id, i.karat, i.item_type, i.weight_mg,
           i.id AS item_id, NULL::boolean AS restocked
      FROM items i
    UNION ALL
    SELECT 'sold', s.shop_id, s.created_at, s.branch_id, l.karat, l.item_type, l.weight_mg, l.item_id, NULL
      FROM sale_lines l JOIN sales s ON s.id = l.sale_id
    UNION ALL
    SELECT 'dispatched', t.shop_id, t.dispatched_at, t.from_branch_id, i.karat, i.item_type, i.weight_mg, i.id, NULL
      FROM transfers t JOIN items i ON i.id = t.item_id AND i.shop_id = t.shop_id
    UNION ALL
    SELECT 'received', t.shop_id, CASE WHEN t.received_at IS NOT NULL THEN t.received_at ELSE t.resolved_at END,
           t.to_branch_id, i.karat, i.item_type, i.weight_mg, i.id, NULL
      FROM transfers t JOIN items i ON i.id = t.item_id AND i.shop_id = t.shop_id
     WHERE t.received_at IS NOT NULL OR (t.status = 'resolved' AND t.resolution_outcome = 'received')
    UNION ALL
    SELECT 'transfer_returned', t.shop_id, t.resolved_at, t.from_branch_id, i.karat, i.item_type, i.weight_mg, i.id, NULL
      FROM transfers t JOIN items i ON i.id = t.item_id AND i.shop_id = t.shop_id
     WHERE t.status = 'resolved' AND t.resolution_outcome = 'returned_to_source'
    UNION ALL
    SELECT 'refunded', r.shop_id, r.refunded_at, r.branch_id, l.karat, l.item_type, l.weight_mg, r.item_id, r.restocked
      FROM return_requests r JOIN sale_lines l ON l.id = r.sale_line_id
     WHERE r.status = 'refunded' AND r.refunded_at IS NOT NULL
";

/** WHERE clause on the movement rows (alias "m") for the shop, period and filters. */
function movement_event_conditions(int $shop_id, array $filters): array
{
    $conditions = ['m.shop_id = :shop_id', 'm.moved_at >= :period_start', 'm.moved_at < :period_end'];
    $params = [
        'shop_id'      => $shop_id,
        'period_start' => period_time_param($filters['period']['start']),
        'period_end'   => period_time_param($filters['period']['end']),
    ];
    foreach (['branch_id' => 'm.branch_id', 'karat' => 'm.karat', 'type' => 'm.item_type'] as $key => $column) {
        if ($filters[$key] !== null) {
            $conditions[] = "{$column} = :{$key}";
            $params[$key] = $filters[$key];
        }
    }
    return [implode(' AND ', $conditions), $params];
}

/** count / weight for every kind (refunds also: back in stock, sent to inspection). */
function empty_movement_totals(): array
{
    $totals = [];
    foreach (MOVEMENT_KINDS as $kind) {
        $totals[$kind] = ['count' => 0, 'weight_mg' => 0, 'restocked' => 0, 'inspection' => 0];
    }
    return $totals;
}

function add_movement_row(array &$totals, array $row): void
{
    $kind = $row['kind'];
    $totals[$kind]['count'] += (int) $row['count'];
    $totals[$kind]['weight_mg'] += (int) $row['weight_mg'];
    $totals[$kind]['restocked'] += (int) $row['restocked'];
    $totals[$kind]['inspection'] += (int) $row['inspection'];
}

/**
 * All recorded movements in the period: totals per kind, and per kind by branch (the branch where it
 * happened), karat, item type and day / month (zeros included). has_any: at least one movement.
 */
function build_movement_report(int $shop_id, array $filters, array $choices): array
{
    $period = $filters['period'];
    [$where, $params] = movement_event_conditions($shop_id, $filters);
    $bucket_format = $period['granularity'] === 'day' ? 'YYYY-MM-DD' : 'YYYY-MM';

    $statement = get_database_connection()->prepare(
        "SELECT m.kind, m.branch_id, m.karat, m.item_type,
                to_char(m.moved_at AT TIME ZONE '" . REPORT_TIMEZONE . "', '{$bucket_format}') AS bucket,
                COUNT(*) AS count, SUM(m.weight_mg) AS weight_mg,
                COUNT(*) FILTER (WHERE m.restocked IS TRUE) AS restocked,
                COUNT(*) FILTER (WHERE m.restocked IS FALSE) AS inspection
           FROM (" . MOVEMENT_EVENTS_SQL . ") m
          WHERE {$where}
          GROUP BY 1, 2, 3, 4, 5"
    );
    $statement->execute($params);

    $totals = empty_movement_totals();
    $by_branch = [];
    foreach ($choices['branches'] as $branch) {
        if ($filters['branch_id'] === null || $filters['branch_id'] === (int) $branch['id']) {
            $by_branch[(int) $branch['id']] = ['branch' => $branch, 'totals' => empty_movement_totals()];
        }
    }
    $by_karat = [];
    foreach (KARATS as $karat) {
        if ($filters['karat'] === null || $filters['karat'] === $karat) {
            $by_karat[$karat] = empty_movement_totals();
        }
    }
    $by_type = [];
    $timeline = array_fill_keys(period_buckets($period), empty_movement_totals());

    foreach ($statement->fetchAll() as $row) {
        add_movement_row($totals, $row);
        if (isset($by_branch[(int) $row['branch_id']])) {
            add_movement_row($by_branch[(int) $row['branch_id']]['totals'], $row);
        }
        if (isset($by_karat[(int) $row['karat']])) {
            add_movement_row($by_karat[(int) $row['karat']], $row);
        }
        $by_type[$row['item_type']] ??= empty_movement_totals();
        add_movement_row($by_type[$row['item_type']], $row);
        if (isset($timeline[$row['bucket']])) {
            add_movement_row($timeline[$row['bucket']], $row);
        }
    }
    ksort($by_type);

    return [
        'totals'    => $totals,
        'by_branch' => $by_branch,
        'by_karat'  => $by_karat,
        'by_type'   => $by_type,
        'timeline'  => $timeline,
        'has_any'   => array_sum(array_column($totals, 'count')) > 0,
    ];
}

/** Every movement in the period (for the CSV file), oldest first. */
function list_movement_events(int $shop_id, array $filters): array
{
    [$where, $params] = movement_event_conditions($shop_id, $filters);
    $statement = get_database_connection()->prepare(
        "SELECT m.kind, to_char(m.moved_at AT TIME ZONE '" . REPORT_TIMEZONE . "', 'YYYY-MM-DD HH24:MI') AS moved_at,
                m.karat, m.item_type, m.weight_mg, m.restocked, i.code, b.name_ar AS branch_name_ar, b.name_en AS branch_name_en
           FROM (" . MOVEMENT_EVENTS_SQL . ") m
           JOIN items i ON i.id = m.item_id
           JOIN branches b ON b.id = m.branch_id
          WHERE {$where}
          ORDER BY m.moved_at, m.kind, i.id"
    );
    $statement->execute($params);
    return $statement->fetchAll();
}
