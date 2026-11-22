<?php
/*
 * Shop manager dashboard (overview.php): read-only numbers for one shop.
 *
 * Every query is limited to the manager's own shop (shop_id), and optionally to one of the
 * shop's branches. Nothing here writes to the database.
 *
 * Sales numbers are read from the existing sales / sale_lines tables, so they appear by
 * themselves once the Sales module records sales. Until then they are zero and the page shows
 * an empty state.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/gold_rates.php';
require_once __DIR__ . '/approvals.php';
require_once __DIR__ . '/report_periods.php';

const DASHBOARD_RECENT_SALES = 5;
const DASHBOARD_RECENT_ACTIVITY = 8;

/** The shop's branches: id, names, active flag. */
function list_shop_branches(int $shop_id): array
{
    $statement = get_database_connection()->prepare(
        'SELECT id, name_ar, name_en, is_active FROM branches WHERE shop_id = :shop_id ORDER BY created_at, id'
    );
    $statement->execute(['shop_id' => $shop_id]);
    return $statement->fetchAll();
}

/** The branch id from the filter when it belongs to this shop, otherwise null (= all branches). */
function read_dashboard_branch_filter(array $branches, $value): ?int
{
    if (!is_string($value) || !ctype_digit($value)) {
        return null;
    }
    foreach ($branches as $branch) {
        if ((int) $branch['id'] === (int) $value) {
            return (int) $value;
        }
    }
    return null;
}

/** SQL condition and parameters for "this shop" and optionally "this branch" on a table alias. */
function dashboard_scope(string $alias, int $shop_id, ?int $branch_id): array
{
    $sql = "{$alias}.shop_id = :shop_id";
    $params = ['shop_id' => $shop_id];
    if ($branch_id !== null) {
        $sql .= " AND {$alias}.branch_id = :branch_id";
        $params['branch_id'] = $branch_id;
    }
    return [$sql, $params];
}

function fetch_one_row(string $sql, array $params): array
{
    $statement = get_database_connection()->prepare($sql);
    $statement->execute($params);
    return $statement->fetch() ?: [];
}

function fetch_all_rows(string $sql, array $params): array
{
    $statement = get_database_connection()->prepare($sql);
    $statement->execute($params);
    return $statement->fetchAll();
}

/** Start of today in Bahrain, as an ISO time (the shop's business day). */
function bahrain_day_start(string $relative = 'today'): string
{
    return (new DateTimeImmutable($relative, new DateTimeZone('Asia/Bahrain')))->format('c');
}

/**
 * Inventory numbers: counts per status, available weight and cost, and available stock per karat.
 * Weights in mg, money in fils.
 */
function get_inventory_summary(int $shop_id, ?int $branch_id): array
{
    [$scope, $params] = dashboard_scope('i', $shop_id, $branch_id);
    $totals = fetch_one_row(
        "SELECT COUNT(*) FILTER (WHERE i.status = 'available')                        AS available_count,
                COALESCE(SUM(i.weight_mg) FILTER (WHERE i.status = 'available'), 0)   AS available_weight_mg,
                COALESCE(SUM(i.cost_fils) FILTER (WHERE i.status = 'available'), 0)   AS available_cost_fils,
                COUNT(*) FILTER (WHERE i.status = 'sold')                             AS sold_count,
                COUNT(*) FILTER (WHERE i.status = 'in_transit')                       AS in_transit_count,
                COUNT(*) FILTER (WHERE i.status = 'pending_inspection')               AS pending_inspection_count,
                COUNT(*)                                                              AS total_count
           FROM items i WHERE {$scope}",
        $params
    );

    $by_karat = [];
    foreach (KARATS as $karat) {
        $by_karat[$karat] = ['count' => 0, 'weight_mg' => 0];
    }
    $rows = fetch_all_rows(
        "SELECT i.karat, COUNT(*) AS count, SUM(i.weight_mg) AS weight_mg
           FROM items i WHERE {$scope} AND i.status = 'available' GROUP BY i.karat",
        $params
    );
    foreach ($rows as $row) {
        $by_karat[(int) $row['karat']] = ['count' => (int) $row['count'], 'weight_mg' => (int) $row['weight_mg']];
    }

    return array_map('intval', $totals) + ['by_karat' => $by_karat];
}

/**
 * Raw gold value of the available stock at the saved gold rate (24K x karat / 24, the same rule
 * as all prices). Excludes making charges, fees, VAT and margin.
 * Returns ['value_fils' => int|null, 'rate_status' => fresh|stale|unavailable, 'rate_fetched_at' => ?string].
 */
function estimate_stock_gold_value(array $by_karat, int $rate_max_age_hours): array
{
    $rate = get_latest_gold_rate();
    $status = get_gold_rate_status($rate, $rate_max_age_hours);
    if ($rate === null) {
        return ['value_fils' => null, 'rate_status' => $status, 'rate_fetched_at' => null];
    }
    $value = 0;
    foreach ($by_karat as $karat => $stock) {
        $value += round_div($stock['weight_mg'] * karat_rate_from_24k((int) $rate['price_per_unit_fils'], $karat), 1000);
    }
    return ['value_fils' => $value, 'rate_status' => $status, 'rate_fetched_at' => $rate['fetched_at']];
}

/** One row per branch: stock, weight, items in transit, active branch accounts. */
function get_branch_summaries(int $shop_id, ?int $branch_id): array
{
    $params = ['shop_id' => $shop_id];
    $branch_condition = '';
    if ($branch_id !== null) {
        $branch_condition = ' AND b.id = :branch_id';
        $params['branch_id'] = $branch_id;
    }
    return fetch_all_rows(
        "SELECT b.id, b.name_ar, b.name_en, b.is_active, b.discount_limit_bp,
                (SELECT COUNT(*) FROM items i WHERE i.branch_id = b.id AND i.status = 'available')                  AS available_count,
                (SELECT COALESCE(SUM(i.weight_mg), 0) FROM items i WHERE i.branch_id = b.id AND i.status = 'available') AS available_weight_mg,
                (SELECT COUNT(*) FROM items i WHERE i.branch_id = b.id AND i.status = 'in_transit')                 AS in_transit_count,
                (SELECT COUNT(*) FROM accounts a WHERE a.branch_id = b.id AND a.role = 'branch' AND a.status = 'active') AS active_accounts
           FROM branches b
          WHERE b.shop_id = :shop_id{$branch_condition}
          ORDER BY b.created_at, b.id",
        $params
    );
}

/** Branch and branch-account counts for the whole shop. */
function get_branch_counts(int $shop_id): array
{
    $row = fetch_one_row(
        "SELECT (SELECT COUNT(*) FROM branches WHERE shop_id = :shop_id)                                    AS branches_total,
                (SELECT COUNT(*) FROM branches WHERE shop_id = :shop_id AND is_active)                      AS branches_active,
                (SELECT COUNT(*) FROM accounts WHERE shop_id = :shop_id AND role = 'branch' AND status = 'active')   AS accounts_active,
                (SELECT COUNT(*) FROM accounts WHERE shop_id = :shop_id AND role = 'branch' AND status = 'invited')  AS accounts_invited,
                (SELECT COUNT(*) FROM accounts WHERE shop_id = :shop_id AND role = 'branch' AND status = 'disabled') AS accounts_disabled",
        ['shop_id' => $shop_id]
    );
    return array_map('intval', $row);
}

/** Sales today and this month (Bahrain time), from the sales tables. */
function get_sales_summary(int $shop_id, ?int $branch_id): array
{
    [$scope, $params] = dashboard_scope('s', $shop_id, $branch_id);
    $params['today'] = bahrain_day_start('today');
    $params['month'] = bahrain_day_start('first day of this month midnight');
    $row = fetch_one_row(
        "SELECT COUNT(*) FILTER (WHERE s.created_at >= :today)                         AS today_count,
                COALESCE(SUM(s.total_fils) FILTER (WHERE s.created_at >= :today), 0)   AS today_total_fils,
                COALESCE(SUM(s.vat_fils) FILTER (WHERE s.created_at >= :today), 0)     AS today_vat_fils,
                COUNT(*) FILTER (WHERE s.created_at >= :month)                         AS month_count,
                COALESCE(SUM(s.total_fils) FILTER (WHERE s.created_at >= :month), 0)   AS month_total_fils,
                COUNT(*)                                                               AS all_count
           FROM sales s WHERE {$scope}",
        $params
    );
    $gold = fetch_one_row(
        "SELECT COALESCE(SUM(l.weight_mg), 0) AS today_weight_mg
           FROM sale_lines l JOIN sales s ON s.id = l.sale_id
          WHERE {$scope} AND s.created_at >= :today",
        array_intersect_key($params, ['shop_id' => 1, 'branch_id' => 1, 'today' => 1])
    );
    return array_map('intval', $row + $gold);
}

/**
 * Gross sales, completed refunds and net sales in a period (same rules as the sales reports):
 *   gross   = invoice totals (VAT included, after discounts) of invoices created in the period,
 *   refunds = refunds COMPLETED in the period (return_requests.refunded_at), even for older invoices,
 *   net     = gross - refunds (can be negative when refunds exceed the period's sales).
 * Limited to the shop, and to one branch when the filter is set. Money in fils.
 */
function get_period_sales_summary(int $shop_id, ?int $branch_id, array $period): array
{
    $range = ['period_start' => period_time_param($period['start']), 'period_end' => period_time_param($period['end'])];

    [$scope, $params] = dashboard_scope('s', $shop_id, $branch_id);
    $sales = fetch_one_row(
        "SELECT COUNT(*) AS invoices, COALESCE(SUM(s.total_fils), 0) AS gross_fils
           FROM sales s WHERE {$scope} AND s.created_at >= :period_start AND s.created_at < :period_end",
        $params + $range
    );

    [$scope, $params] = dashboard_scope('r', $shop_id, $branch_id);
    $refunds = fetch_one_row(
        "SELECT COUNT(*) AS refunds, COALESCE(SUM(r.refund_fils), 0) AS refund_fils
           FROM return_requests r
          WHERE {$scope} AND r.status = 'refunded' AND r.refunded_at >= :period_start AND r.refunded_at < :period_end",
        $params + $range
    );

    $summary = array_map('intval', $sales + $refunds);
    $summary['net_fils'] = $summary['gross_fils'] - $summary['refund_fils'];
    return $summary;
}

/** The latest sales with their branch name. */
function list_recent_sales(int $shop_id, ?int $branch_id): array
{
    [$scope, $params] = dashboard_scope('s', $shop_id, $branch_id);
    return fetch_all_rows(
        "SELECT s.id, s.invoice_no, s.created_at, s.total_fils, s.branch_name_ar, s.branch_name_en, s.payment_method
           FROM sales s WHERE {$scope} ORDER BY s.created_at DESC, s.id DESC LIMIT " . DASHBOARD_RECENT_SALES,
        $params
    );
}

/** Requests waiting for the manager: discounts, returns, and transfers still on the way. */
function get_pending_counts(int $shop_id, ?int $branch_id): array
{
    $counts = [];
    foreach (['discounts' => 'discount_approvals', 'returns' => 'return_requests'] as $key => $table) {
        [$scope, $params] = dashboard_scope('r', $shop_id, $branch_id);
        $counts[$key] = (int) (fetch_one_row("SELECT COUNT(*) AS c FROM {$table} r WHERE {$scope} AND r.status = 'pending'", $params)['c'] ?? 0);
    }
    $params = ['shop_id' => $shop_id];
    $branch_condition = '';
    if ($branch_id !== null) {
        $branch_condition = ' AND (t.from_branch_id = :branch_id OR t.to_branch_id = :branch_id)';
        $params['branch_id'] = $branch_id;
    }
    $counts['transfers'] = (int) (fetch_one_row(
        "SELECT COUNT(*) AS c FROM transfers t WHERE t.shop_id = :shop_id AND t.status = 'in_transit'{$branch_condition}", $params
    )['c'] ?? 0);
    // Also waiting for the manager: transfer issues and items awaiting inspection (src/approvals.php)
    $approvals = count_pending_approvals($shop_id, $branch_id);
    $counts['transfer_issues'] = $approvals['transfer'];
    $counts['inspection'] = $approvals['inspection'];
    return $counts;
}

/**
 * Everything the dashboard shows, for one shop and optionally one of its branches.
 * $period (resolve_report_period) applies to gross / refunds / net only; the default is this month.
 */
function build_dashboard(int $shop_id, ?int $branch_id, ?array $period = null): array
{
    $inventory = get_inventory_summary($shop_id, $branch_id);
    $period ??= resolve_report_period([]);
    return [
        'branch_id'   => $branch_id,
        'period'      => $period,
        'period_sales' => get_period_sales_summary($shop_id, $branch_id, $period),
        'inventory'   => $inventory,
        // get_shop_rate_max_age_hours() only reads (get_shop_settings() may create a missing row)
        'gold_value'  => estimate_stock_gold_value($inventory['by_karat'], get_shop_rate_max_age_hours($shop_id)),
        'branches'    => get_branch_summaries($shop_id, $branch_id),
        'counts'      => get_branch_counts($shop_id),   // Always shop-wide (not filtered by branch)
        'sales'       => get_sales_summary($shop_id, $branch_id),
        'recent'      => list_recent_sales($shop_id, $branch_id),
        'pending'     => get_pending_counts($shop_id, $branch_id),
    ];
}
