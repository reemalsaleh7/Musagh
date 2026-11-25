<?php
/*
 * Sales and invoice monitoring for the shop manager (sales-reports.php): read only.
 *
 * Every number is read from what the sales module RECORDS (sales, sale_lines, return_requests);
 * nothing is recalculated or estimated:
 *   - totals, discounts and VAT are the amounts saved on each invoice,
 *   - VAT per rate uses each invoice's own tax rule and lines (taxable amount and VAT as saved),
 *   - gold sold uses the karat and weight saved on each sold line,
 *   - refunds are the refunds completed during the period (return_requests.refunded_at).
 * Gross sales profit (revenue without VAT − saved cost) is in sales_profit.php, for the manager only.
 * Until the sales module records sales, every section shows an empty state.
 *
 * Read only. Every query is limited to the manager's own shop; filters accept only the shop's values.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/pricing.php';
require_once __DIR__ . '/report_periods.php';

const SALES_PAYMENT_METHODS = ['cash', 'card', 'bank_transfer'];
const INVOICES_PER_PAGE = 25;
const INVOICE_SEARCH_MAX_LENGTH = 40;

/** The shop's accounts that can appear as sellers (branch accounts and the manager). */
function list_shop_sellers(int $shop_id): array
{
    $statement = get_database_connection()->prepare(
        "SELECT id, role, display_name_ar, display_name_en FROM accounts WHERE shop_id = :shop_id ORDER BY role = 'manager' DESC, display_name_en, id"
    );
    $statement->execute(['shop_id' => $shop_id]);
    return $statement->fetchAll();
}

/** Filters (GET): period, branch, payment method, seller, invoice number search, page. */
function read_sales_filters(array $query, array $branches, array $sellers, ?DateTimeImmutable $now = null): array
{
    $id_in = function ($value, array $rows): ?int {
        if (!is_string($value) || !ctype_digit($value)) {
            return null;
        }
        foreach ($rows as $row) {
            if ((int) $row['id'] === (int) $value) {
                return (int) $value;
            }
        }
        return null;
    };
    $payment = is_string($query['payment'] ?? null) ? $query['payment'] : '';
    return [
        'period'     => resolve_report_period($query, $now),
        'branch_id'  => $id_in($query['branch'] ?? '', $branches),
        'payment'    => in_array($payment, SALES_PAYMENT_METHODS, true) ? $payment : null,
        'seller_id'  => $id_in($query['seller'] ?? '', $sellers),
        'search'     => mb_substr(trim(is_string($query['q'] ?? null) ? $query['q'] : ''), 0, INVOICE_SEARCH_MAX_LENGTH),
        'page'       => max(1, min(10000, (int) ($query['page'] ?? 1))),
    ];
}

/** WHERE clause for the shop's invoices in the period with the filters (sales alias "s"). */
function sales_conditions(int $shop_id, array $filters): array
{
    $conditions = ['s.shop_id = :shop_id', 's.created_at >= :period_start', 's.created_at < :period_end'];
    $params = [
        'shop_id'      => $shop_id,
        'period_start' => period_time_param($filters['period']['start']),
        'period_end'   => period_time_param($filters['period']['end']),   // Also used for refunds
    ];
    foreach (['branch_id' => 's.branch_id', 'payment' => 's.payment_method', 'seller_id' => 's.account_id'] as $key => $column) {
        if ($filters[$key] !== null) {
            $conditions[] = "{$column} = :{$key}";
            $params[$key] = $filters[$key];
        }
    }
    if ($filters['search'] !== '') {
        $conditions[] = 's.invoice_no ILIKE :search';
        $params['search'] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $filters['search']) . '%';
    }
    return [implode(' AND ', $conditions), $params];
}

function sales_rows(string $sql, array $params): array
{
    $statement = get_database_connection()->prepare($sql);
    $statement->execute($params);
    return $statement->fetchAll();
}

/** True when the shop has never recorded a sale (explains why every section is empty). */
function shop_has_sales(int $shop_id): bool
{
    $statement = get_database_connection()->prepare('SELECT EXISTS (SELECT 1 FROM sales WHERE shop_id = :shop_id)');
    $statement->execute(['shop_id' => $shop_id]);
    return (bool) $statement->fetchColumn();
}

/** Every section of the sales report for the shop and filters. Amounts in fils, weights in mg. */
function build_sales_report(int $shop_id, array $filters, array $branches): array
{
    [$where, $params] = sales_conditions($shop_id, $filters);
    $int = fn (array $row) => array_map(fn ($value) => is_numeric($value) ? (int) $value : $value, $row);

    $summary = $int(sales_rows(
        "SELECT COUNT(*) AS invoices, COALESCE(SUM(s.gold_fils), 0) AS gold_fils, COALESCE(SUM(s.making_fils), 0) AS making_fils,
                COALESCE(SUM(s.fees_fils), 0) AS fees_fils, COALESCE(SUM(s.subtotal_fils), 0) AS subtotal_fils,
                COALESCE(SUM(s.discount_fils), 0) AS discount_fils, COALESCE(SUM(s.vat_fils), 0) AS vat_fils,
                COALESCE(SUM(s.total_fils), 0) AS total_fils
           FROM sales s WHERE {$where}", $params)[0]);
    $summary['average_fils'] = $summary['invoices'] > 0 ? round_div($summary['total_fils'], $summary['invoices']) : 0;

    // By branch: every branch of the shop (or the chosen one), zeros included
    $by_branch = [];
    foreach ($branches as $branch) {
        if ($filters['branch_id'] === null || $filters['branch_id'] === (int) $branch['id']) {
            $by_branch[(int) $branch['id']] = ['branch' => $branch, 'invoices' => 0, 'total_fils' => 0, 'vat_fils' => 0, 'discount_fils' => 0];
        }
    }
    foreach (sales_rows("SELECT s.branch_id, COUNT(*) AS invoices, SUM(s.total_fils) AS total_fils, SUM(s.vat_fils) AS vat_fils,
                                SUM(s.discount_fils) AS discount_fils
                           FROM sales s WHERE {$where} GROUP BY s.branch_id", $params) as $row) {
        if (isset($by_branch[(int) $row['branch_id']])) {
            $by_branch[(int) $row['branch_id']] = ['branch' => $by_branch[(int) $row['branch_id']]['branch']] + $int($row);
        }
    }

    $by_payment = array_fill_keys(SALES_PAYMENT_METHODS, ['invoices' => 0, 'total_fils' => 0]);
    foreach (sales_rows("SELECT s.payment_method, COUNT(*) AS invoices, SUM(s.total_fils) AS total_fils
                           FROM sales s WHERE {$where} GROUP BY s.payment_method", $params) as $row) {
        $by_payment[$row['payment_method']] = ['invoices' => (int) $row['invoices'], 'total_fils' => (int) $row['total_fils']];
    }

    // Sellers as recorded on each invoice (the name at the time of sale)
    $by_seller = array_map($int, sales_rows(
        "SELECT s.account_id, s.seller_name_ar, s.seller_name_en, COUNT(*) AS invoices, SUM(s.total_fils) AS total_fils,
                SUM(s.discount_fils) AS discount_fils
           FROM sales s WHERE {$where}
          GROUP BY s.account_id, s.seller_name_ar, s.seller_name_en
          ORDER BY SUM(s.total_fils) DESC, s.account_id", $params));

    // Gold sold, from the karat and weight saved on each sold line
    $by_karat = array_fill_keys(KARATS, ['lines' => 0, 'weight_mg' => 0, 'gold_fils' => 0]);
    foreach (sales_rows("SELECT l.karat, COUNT(*) AS lines, SUM(l.weight_mg) AS weight_mg, SUM(l.gold_fils) AS gold_fils
                           FROM sale_lines l JOIN sales s ON s.id = l.sale_id WHERE {$where} GROUP BY l.karat", $params) as $row) {
        $by_karat[(int) $row['karat']] = ['lines' => (int) $row['lines'], 'weight_mg' => (int) $row['weight_mg'], 'gold_fils' => (int) $row['gold_fils']];
    }

    // VAT per tax rule, from the amounts saved on the lines of each invoice
    $vat = array_map($int, sales_rows(
        "SELECT s.tax_enabled, s.tax_rate_bp, s.tax_base, COUNT(DISTINCT s.id) AS invoices,
                SUM(l.taxable_fils) AS taxable_fils, SUM(l.vat_fils) AS vat_fils
           FROM sales s JOIN sale_lines l ON l.sale_id = s.id
          WHERE {$where}
          GROUP BY s.tax_enabled, s.tax_rate_bp, s.tax_base
          ORDER BY s.tax_enabled DESC, s.tax_rate_bp DESC, s.tax_base", $params));

    // Per day (or month), every bucket of the period
    $timeline = array_fill_keys(period_buckets($filters['period']), ['invoices' => 0, 'total_fils' => 0, 'vat_fils' => 0]);
    $format = $filters['period']['granularity'] === 'day' ? 'YYYY-MM-DD' : 'YYYY-MM';
    foreach (sales_rows("SELECT to_char(s.created_at AT TIME ZONE '" . REPORT_TIMEZONE . "', '{$format}') AS bucket,
                                COUNT(*) AS invoices, SUM(s.total_fils) AS total_fils, SUM(s.vat_fils) AS vat_fils
                           FROM sales s WHERE {$where} GROUP BY 1", $params) as $row) {
        if (isset($timeline[$row['bucket']])) {
            $timeline[$row['bucket']] = ['invoices' => (int) $row['invoices'], 'total_fils' => (int) $row['total_fils'], 'vat_fils' => (int) $row['vat_fils']];
        }
    }

    // Refunds completed during the period (by the returns module), in the shop / branch
    $refund_params = ['shop_id' => $shop_id, 'period_start' => $params['period_start'], 'period_end' => $params['period_end']];
    $refund_branch = '';
    if ($filters['branch_id'] !== null) {
        $refund_branch = ' AND r.branch_id = :branch_id';
        $refund_params['branch_id'] = $filters['branch_id'];
    }
    $refunds = $int(sales_rows(
        "SELECT COUNT(*) AS refunds, COALESCE(SUM(r.refund_fils), 0) AS refund_fils FROM return_requests r
          WHERE r.shop_id = :shop_id AND r.status = 'refunded' AND r.refunded_at >= :period_start AND r.refunded_at < :period_end{$refund_branch}",
        $refund_params)[0]);

    return [
        'summary'    => $summary,
        'by_branch'  => $by_branch,
        'by_payment' => $by_payment,
        'by_seller'  => $by_seller,
        'by_karat'   => $by_karat,
        'vat'        => $vat,
        'timeline'   => $timeline,
        'refunds'    => $refunds,
        'has_sales'  => shop_has_sales($shop_id),
    ];
}

/** One page of invoices, newest first. Returns ['invoices', 'total', 'page', 'page_count']. */
function list_sales_invoices(int $shop_id, array $filters, ?int $limit = INVOICES_PER_PAGE): array
{
    [$where, $params] = sales_conditions($shop_id, $filters);
    $count = get_database_connection()->prepare("SELECT COUNT(*) FROM sales s WHERE {$where}");
    $count->execute($params);
    $total = (int) $count->fetchColumn();
    $page_count = $limit === null ? 1 : max(1, (int) ceil($total / $limit));
    $page = min($filters['page'], $page_count);
    $paging = $limit === null ? '' : ' LIMIT ' . $limit . ' OFFSET ' . (($page - 1) * $limit);
    $invoices = sales_rows(
        "SELECT s.id, s.invoice_no, to_char(s.created_at AT TIME ZONE '" . REPORT_TIMEZONE . "', 'YYYY-MM-DD HH24:MI') AS sold_at,
                s.branch_name_ar, s.branch_name_en, s.seller_name_ar, s.seller_name_en, s.payment_method,
                s.subtotal_fils, s.discount_fils, s.vat_fils, s.total_fils,
                (SELECT COUNT(*) FROM sale_lines l WHERE l.sale_id = s.id) AS lines,
                (SELECT COUNT(*) FROM return_requests r WHERE r.sale_id = s.id AND r.status = 'refunded') AS refunded_lines
           FROM sales s WHERE {$where}
          ORDER BY s.created_at DESC, s.id DESC{$paging}", $params);
    return ['invoices' => $invoices, 'total' => $total, 'page' => $page, 'page_count' => $page_count];
}
