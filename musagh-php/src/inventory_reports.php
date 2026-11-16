<?php
/*
 * Inventory reports for the shop manager (reports.php and reports-export.php).
 *
 * - Read only. Every query is limited to the manager's own shop (shop_id).
 * - Filters (branch, karat, item type, status) only accept the shop's own values.
 * - One grouped query (branch x karat x type x status x age band) feeds every report, so all
 *   reports always agree with each other.
 * - Estimated gold value = weight x (24K rate x karat / 24) at the saved gold rate, the same
 *   rule as every price in Musagh (src/pricing.php). It is the raw gold value only: no making
 *   charges, fees, VAT or margin. It is only given for unsold items.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/gold_rates.php';
require_once __DIR__ . '/item_types.php';
require_once __DIR__ . '/dashboard.php';

const OLDEST_ITEMS_LIMIT = 20;
const UNSOLD_STATUSES = ['available', 'in_transit', 'pending_inspection'];
const ALL_ITEM_STATUSES = ['available', 'in_transit', 'pending_inspection', 'sold'];

/**
 * Status filter choices: 'stock' (every unsold item, the default), one status, or 'all'.
 */
const REPORT_STATUS_CHOICES = ['stock', 'available', 'in_transit', 'pending_inspection', 'sold', 'all'];

/** Age bands in days (from registration), in their natural order: [key, from day, to day or null]. */
const AGE_BANDS = [
    ['0_30', 0, 30],
    ['31_90', 31, 90],
    ['91_180', 91, 180],
    ['181_365', 181, 365],
    ['over_365', 366, null],
];

/** Everything the filters may offer for this shop: branches and item types. */
function get_report_choices(int $shop_id): array
{
    return [
        'branches' => list_shop_branches($shop_id),
        'types'    => list_item_types($shop_id),
    ];
}

/** Reads the filter form (GET). Anything unknown or from another shop is ignored. */
function read_report_filters(array $query, array $choices): array
{
    $text = fn ($value) => is_string($value) ? $value : '';

    $branch_id = null;
    $branch = $text($query['branch'] ?? '');
    if (ctype_digit($branch)) {
        foreach ($choices['branches'] as $row) {
            if ((int) $row['id'] === (int) $branch) {
                $branch_id = (int) $branch;
            }
        }
    }
    $karat = $text($query['karat'] ?? '');
    $type = $text($query['type'] ?? '');
    $status = $text($query['status'] ?? '');

    return [
        'branch_id' => $branch_id,
        'karat'     => ctype_digit($karat) && in_array((int) $karat, KARATS, true) ? (int) $karat : null,
        'type'      => in_array($type, get_item_type_keys($choices['types']), true) ? $type : null,
        'status'    => in_array($status, REPORT_STATUS_CHOICES, true) ? $status : 'stock',
    ];
}

/** True when the chosen statuses are all unsold (so a gold value makes sense). */
function report_covers_unsold_only(array $filters): bool
{
    return $filters['status'] !== 'sold' && $filters['status'] !== 'all';
}

/** The statuses a filter selects. */
function report_statuses(array $filters): array
{
    if ($filters['status'] === 'stock') {
        return UNSOLD_STATUSES;
    }
    return $filters['status'] === 'all' ? ALL_ITEM_STATUSES : [$filters['status']];
}

/** WHERE clause and parameters for the shop and the filters (items alias "i"). */
function report_conditions(int $shop_id, array $filters): array
{
    $conditions = ['i.shop_id = :shop_id'];
    $params = ['shop_id' => $shop_id];
    if ($filters['branch_id'] !== null) {
        $conditions[] = 'i.branch_id = :branch_id';
        $params['branch_id'] = $filters['branch_id'];
    }
    if ($filters['karat'] !== null) {
        $conditions[] = 'i.karat = :karat';
        $params['karat'] = $filters['karat'];
    }
    if ($filters['type'] !== null) {
        $conditions[] = 'i.item_type = :item_type';
        $params['item_type'] = $filters['type'];
    }
    $placeholders = [];
    foreach (report_statuses($filters) as $index => $status) {
        $placeholders[] = ':status' . $index;
        $params['status' . $index] = $status;
    }
    $conditions[] = 'i.status IN (' . implode(', ', $placeholders) . ')';
    return [implode(' AND ', $conditions), $params];
}

/** SQL for the age band of an item (whole days since it was registered). */
function age_band_sql(): string
{
    $cases = [];
    foreach (AGE_BANDS as [$key, $from, $to]) {
        $cases[] = $to === null
            ? "ELSE '{$key}'"
            : "WHEN ((now() AT TIME ZONE 'Asia/Bahrain')::date - (i.created_at AT TIME ZONE 'Asia/Bahrain')::date) <= {$to} THEN '{$key}'";
    }
    return 'CASE ' . implode(' ', $cases) . ' END';
}

/** Empty totals for one report row. */
function empty_report_totals(): array
{
    $totals = ['count' => 0, 'weight_mg' => 0, 'cost_fils' => 0, 'weight_by_karat' => array_fill_keys(KARATS, 0),
               'unsold_count' => 0, 'age_days_sum' => 0];
    foreach (ALL_ITEM_STATUSES as $status) {
        $totals['status_' . $status] = 0;
    }
    return $totals;
}

/** Adds one grouped row to a totals array. */
function add_to_report_totals(array &$totals, array $row): void
{
    $totals['count'] += (int) $row['count'];
    $totals['weight_mg'] += (int) $row['weight_mg'];
    $totals['cost_fils'] += (int) $row['cost_fils'];
    $totals['weight_by_karat'][(int) $row['karat']] += (int) $row['weight_mg'];
    $totals['status_' . $row['status']] += (int) $row['count'];
    if ($row['status'] !== 'sold') {
        $totals['unsold_count'] += (int) $row['count'];
        $totals['age_days_sum'] += (int) $row['age_days_sum'];
    }
}

/** Estimated raw gold value (fils) of weights per karat at the saved 24K rate, or null without a rate. */
function gold_value_for_weights(array $weight_by_karat, ?array $rate): ?int
{
    if ($rate === null) {
        return null;
    }
    $value = 0;
    foreach ($weight_by_karat as $karat => $weight_mg) {
        $value += round_div($weight_mg * karat_rate_from_24k((int) $rate['price_per_unit_fils'], (int) $karat), 1000);
    }
    return $value;
}

/** Adds the estimated gold value to a totals array (null when not meaningful or no rate). */
function finish_report_totals(array $totals, ?array $rate, bool $unsold_only): array
{
    $totals['gold_value_fils'] = $unsold_only ? gold_value_for_weights($totals['weight_by_karat'], $rate) : null;
    $totals['average_age_days'] = $totals['unsold_count'] > 0 ? (int) round($totals['age_days_sum'] / $totals['unsold_count']) : null;
    return $totals;
}

/**
 * Builds every inventory report for the shop and filters:
 *   summary, by_branch, by_karat, by_type, by_age, oldest, rate (+ rate_status).
 */
function build_inventory_reports(int $shop_id, array $filters, array $choices): array
{
    [$where, $params] = report_conditions($shop_id, $filters);
    $statement = get_database_connection()->prepare(
        'SELECT i.branch_id, i.karat, i.item_type, i.status, ' . age_band_sql() . " AS age_band,
                COUNT(*) AS count, SUM(i.weight_mg) AS weight_mg, SUM(i.cost_fils) AS cost_fils,
                SUM((now() AT TIME ZONE 'Asia/Bahrain')::date - (i.created_at AT TIME ZONE 'Asia/Bahrain')::date) AS age_days_sum
           FROM items i
          WHERE {$where}
          GROUP BY 1, 2, 3, 4, 5"
    );
    $statement->execute($params);
    $rows = $statement->fetchAll();

    $unsold_only = report_covers_unsold_only($filters);
    $rate = get_latest_gold_rate();

    $summary = empty_report_totals();
    $by_branch = [];
    foreach ($choices['branches'] as $branch) {
        if ($filters['branch_id'] === null || $filters['branch_id'] === (int) $branch['id']) {
            $by_branch[(int) $branch['id']] = empty_report_totals() + ['branch' => $branch];
        }
    }
    $by_karat = [];
    foreach (KARATS as $karat) {
        if ($filters['karat'] === null || $filters['karat'] === $karat) {
            $by_karat[$karat] = empty_report_totals();
        }
    }
    $by_type = [];
    $by_age = [];
    foreach (AGE_BANDS as [$key]) {
        $by_age[$key] = empty_report_totals();
    }

    foreach ($rows as $row) {
        add_to_report_totals($summary, $row);
        if (isset($by_branch[(int) $row['branch_id']])) {
            add_to_report_totals($by_branch[(int) $row['branch_id']], $row);
        }
        add_to_report_totals($by_karat[(int) $row['karat']], $row);
        $by_type[$row['item_type']] ??= empty_report_totals();
        add_to_report_totals($by_type[$row['item_type']], $row);
        if ($row['status'] !== 'sold') {
            add_to_report_totals($by_age[$row['age_band']], $row);   // Age is about unsold stock only
        }
    }

    $finish = fn (array $list) => array_map(fn ($totals) => finish_report_totals($totals, $rate, $unsold_only), $list);
    $by_type = $finish($by_type);
    uasort($by_type, fn ($a, $b) => [$b['count'], $b['weight_mg']] <=> [$a['count'], $a['weight_mg']]);   // Largest first

    return [
        'summary'     => finish_report_totals($summary, $rate, $unsold_only),
        'by_branch'   => $finish($by_branch),
        'by_karat'    => $finish($by_karat),
        'by_type'     => $by_type,
        'by_age'      => $finish($by_age),
        'oldest'      => list_oldest_unsold_items($shop_id, $filters),
        'unsold_only' => $unsold_only,
        'rate'        => $rate,
        'rate_status' => get_gold_rate_status($rate, get_shop_rate_max_age_hours($shop_id)),
    ];
}

/** The oldest unsold items (registered longest ago), within the filters. */
function list_oldest_unsold_items(int $shop_id, array $filters): array
{
    [$where, $params] = report_conditions($shop_id, $filters);
    $statement = get_database_connection()->prepare(
        "SELECT i.id, i.code, i.item_type, i.karat, i.weight_mg, i.cost_fils, i.status, i.created_at,
                i.description_ar, i.description_en, b.name_ar AS branch_name_ar, b.name_en AS branch_name_en,
                (now() AT TIME ZONE 'Asia/Bahrain')::date - (i.created_at AT TIME ZONE 'Asia/Bahrain')::date AS age_days
           FROM items i JOIN branches b ON b.id = i.branch_id
          WHERE {$where} AND i.status <> 'sold'
          ORDER BY i.created_at ASC, i.id ASC
          LIMIT " . OLDEST_ITEMS_LIMIT
    );
    $statement->execute($params);
    return $statement->fetchAll();
}

/* ---------- CSV export ---------- */

const REPORT_SECTIONS = ['branch', 'karat', 'type', 'age', 'oldest'];

/**
 * Protects spreadsheet cells against formula injection: text starting with = + - @ (or a tab /
 * carriage return) is prefixed with an apostrophe so Excel shows it as text instead of running it.
 * Numbers are written by the code itself and never start with these characters except "-".
 */
function csv_safe_text(string $text): string
{
    return $text !== '' && strpbrk($text[0], "=+-@\t\r") !== false ? "'" . $text : $text;
}

/**
 * Writes rows as CSV for Excel: UTF-8 with a byte order mark (so Arabic shows correctly),
 * comma separated, CRLF line ends. $rows: list of lists of strings (already formatted).
 */
function write_csv(array $header, array $rows): string
{
    $handle = fopen('php://temp', 'r+');
    fwrite($handle, "\xEF\xBB\xBF");
    fputcsv($handle, $header, ',', '"', '', "\r\n");
    foreach ($rows as $row) {
        fputcsv($handle, $row, ',', '"', '', "\r\n");
    }
    rewind($handle);
    $csv = stream_get_contents($handle);
    fclose($handle);
    return $csv;
}
