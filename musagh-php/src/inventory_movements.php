<?php
/*
 * Inventory movements for the shop manager (reports-movements.php): what was recorded during a period.
 *
 * What is reliable, and therefore reported:
 *   - Registrations: items.created_at is set once when an item is registered and never changes.
 *
 * What is NOT reported (and the page says so instead of showing zero):
 *   - Sales, transfers, returns and inventory adjustments over time, and opening / closing stock
 *     balances. They need every movement to be recorded with its time; until the sales, transfers
 *     and returns modules record them (and adjustments have a place to be recorded), a past stock
 *     balance cannot be rebuilt reliably.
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
        'period_start' => $filters['period']['start']->format('c'),
        'period_end'   => $filters['period']['end']->format('c'),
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
