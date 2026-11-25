<?php
/*
 * Gross sales profit ("إجمالي ربح المبيعات") for the shop manager: sales report, its CSV / PDF and the assistant.
 * Read only. Shown ONLY to accounts with the 'view_cost' capability (the shop manager): every caller checks it on
 * the server with sales_profit_allowed() before computing or sending anything.
 *
 * Definition (per sold line, from what was SAVED on the line at the moment of sale; nothing is recalculated):
 *   revenue = line total − line VAT          (the sale value after the line discount, without VAT; the making
 *                                             charges and fees paid by the customer are part of it, never a cost)
 *   cost    = the line's saved purchase cost  (sale_lines.cost_fils, copied from the item at checkout; a later edit
 *                                             of the item's cost never changes the profit of an old invoice)
 *   profit  = revenue − cost
 * Completed refunds reverse the refunded line's revenue (without VAT) and its ORIGINAL cost, on the refund date
 * (return_requests.refunded_at), like the refunds on the sales page; the invoice itself is never changed.
 *
 * A line without a reliable cost (saved cost of 0 or less: never treated as a real zero cost) is left out of the
 * profit, on both the sale and the refund side, and counted, so the page can say how many lines were excluded.
 *
 * Filters: the sales page's own (period, branch, payment method, seller, invoice number). Sales use the invoice
 * time; refund reversals use the refund time with the same branch / payment / seller / invoice filters on the
 * original invoice. Not included: salaries, rent and other operating expenses (it is a gross profit).
 */

require_once __DIR__ . '/sales_reports.php';
require_once __DIR__ . '/permissions.php';

/** Only accounts allowed to see purchase costs (the shop manager) may see profit. */
function sales_profit_allowed(array $account): bool
{
    return account_can($account, 'view_cost') && account_can($account, 'reports');
}

/** The filter conditions of the sales page, without the period (alias "s" = sales). */
function sales_profit_filter_conditions(array $filters, array &$params): string
{
    $sql = '';
    foreach (['branch_id' => 's.branch_id', 'payment' => 's.payment_method', 'seller_id' => 's.account_id'] as $key => $column) {
        if (($filters[$key] ?? null) !== null) {
            $sql .= " AND {$column} = :{$key}";
            $params[$key] = $filters[$key];
        }
    }
    if (($filters['search'] ?? '') !== '') {
        $sql .= ' AND s.invoice_no ILIKE :search';
        $params['search'] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $filters['search']) . '%';
    }
    return $sql;
}

/**
 * Gross sales profit for the shop and the sales filters. Amounts in fils.
 * Returns ['sales' => side, 'refunds' => side, 'net' => [...], 'excluded' => [...], 'by_branch' => [branch_id => net]]
 * where a side is ['lines', 'revenue_fils', 'cost_fils', 'profit_fils'] (reliable-cost lines only).
 */
function build_sales_profit(int $shop_id, array $filters): array
{
    $params = [
        'shop_id'      => $shop_id,
        'period_start' => period_time_param($filters['period']['start']),
        'period_end'   => period_time_param($filters['period']['end']),
    ];
    $more = sales_profit_filter_conditions($filters, $params);
    $reliable = 'l.cost_fils > 0';

    $side = "COUNT(*) FILTER (WHERE {$reliable}) AS lines,
             COALESCE(SUM(l.total_fils - l.vat_fils) FILTER (WHERE {$reliable}), 0) AS revenue_fils,
             COALESCE(SUM(l.cost_fils) FILTER (WHERE {$reliable}), 0) AS cost_fils,
             COUNT(*) FILTER (WHERE NOT ({$reliable})) AS excluded_lines,
             COALESCE(SUM(l.total_fils - l.vat_fils) FILTER (WHERE NOT ({$reliable})), 0) AS excluded_revenue_fils";

    // Sold lines of the invoices issued in the period
    $sales_sql = "FROM sale_lines l JOIN sales s ON s.id = l.sale_id
                  WHERE s.shop_id = :shop_id AND s.created_at >= :period_start AND s.created_at < :period_end{$more}";
    // Lines whose refund was completed in the period (any invoice date), same filters on the original invoice
    $refund_sql = "FROM return_requests r JOIN sale_lines l ON l.id = r.sale_line_id JOIN sales s ON s.id = l.sale_id
                   WHERE r.shop_id = :shop_id AND s.shop_id = :shop_id AND r.status = 'refunded'
                     AND r.refunded_at >= :period_start AND r.refunded_at < :period_end{$more}";

    $read = function (string $sql) use ($params): array {
        $row = sales_rows($sql, $params)[0];
        $row = array_map('intval', $row);
        $row['profit_fils'] = $row['revenue_fils'] - $row['cost_fils'];
        return $row;
    };
    $sales = $read("SELECT {$side} {$sales_sql}");
    $refunds = $read("SELECT {$side} {$refund_sql}");

    $net_revenue = $sales['revenue_fils'] - $refunds['revenue_fils'];
    $net_cost = $sales['cost_fils'] - $refunds['cost_fils'];
    $net_profit = $net_revenue - $net_cost;
    $net = [
        'revenue_fils' => $net_revenue,
        'cost_fils'    => $net_cost,
        'profit_fils'  => $net_profit,
        // Profit as a share of the revenue (basis points, rounded half away from zero); none without positive revenue
        'margin_bp'    => $net_revenue > 0 ? ($net_profit < 0 ? -1 : 1) * round_div(abs($net_profit) * 10000, $net_revenue) : null,
        'lines'        => $sales['lines'],
        'refund_lines' => $refunds['lines'],
    ];

    // Per branch (the branch that issued the invoice; a refund is completed in that same branch)
    $by_branch = [];
    foreach (['sales' => $sales_sql, 'refunds' => $refund_sql] as $name => $sql) {
        foreach (sales_rows("SELECT s.branch_id, COALESCE(SUM(l.total_fils - l.vat_fils), 0) AS revenue_fils, COALESCE(SUM(l.cost_fils), 0) AS cost_fils
                               {$sql} AND {$reliable} GROUP BY s.branch_id", $params) as $row) {
            $id = (int) $row['branch_id'];
            $by_branch[$id] ??= ['revenue_fils' => 0, 'cost_fils' => 0, 'profit_fils' => 0];
            $sign = $name === 'sales' ? 1 : -1;
            $by_branch[$id]['revenue_fils'] += $sign * (int) $row['revenue_fils'];
            $by_branch[$id]['cost_fils'] += $sign * (int) $row['cost_fils'];
            $by_branch[$id]['profit_fils'] = $by_branch[$id]['revenue_fils'] - $by_branch[$id]['cost_fils'];
        }
    }

    return [
        'sales'     => array_intersect_key($sales, array_flip(['lines', 'revenue_fils', 'cost_fils', 'profit_fils'])),
        'refunds'   => array_intersect_key($refunds, array_flip(['lines', 'revenue_fils', 'cost_fils', 'profit_fils'])),
        'net'       => $net,
        'excluded'  => [
            'sale_lines'          => $sales['excluded_lines'],
            'sale_revenue_fils'   => $sales['excluded_revenue_fils'],
            'refund_lines'        => $refunds['excluded_lines'],
            'refund_revenue_fils' => $refunds['excluded_revenue_fils'],
            'total_lines'         => $sales['excluded_lines'] + $refunds['excluded_lines'],
        ],
        'by_branch' => $by_branch,
    ];
}

/** A margin in basis points as text, e.g. 1234 -> "12.34", -50 -> "-0.5" (null -> "—"). */
function format_profit_margin(?int $basis_points): string
{
    if ($basis_points === null) {
        return '—';
    }
    $sign = $basis_points < 0 ? '-' : '';
    return $sign . format_bp_as_percent(abs($basis_points));
}

/** The exclusion sentence (or null when every line had a reliable cost). */
function sales_profit_exclusion_text(array $profit): ?array
{
    $excluded = $profit['excluded'];
    if ($excluded['total_lines'] === 0) {
        return null;
    }
    $parts_ar = [];
    $parts_en = [];
    if ($excluded['sale_lines'] > 0) {
        $parts_ar[] = $excluded['sale_lines'] . ' سطر بيع (إيراده بدون الضريبة ' . format_fils_as_bhd($excluded['sale_revenue_fils']) . ' د.ب)';
        $parts_en[] = $excluded['sale_lines'] . ' sold line(s) (revenue without VAT ' . format_fils_as_bhd($excluded['sale_revenue_fils']) . ' BHD)';
    }
    if ($excluded['refund_lines'] > 0) {
        $parts_ar[] = $excluded['refund_lines'] . ' استرداد (إيراده بدون الضريبة ' . format_fils_as_bhd($excluded['refund_revenue_fils']) . ' د.ب)';
        $parts_en[] = $excluded['refund_lines'] . ' refund(s) (revenue without VAT ' . format_fils_as_bhd($excluded['refund_revenue_fils']) . ' BHD)';
    }
    return [
        'استُبعد من الربح ' . implode(' و', $parts_ar) . ' لعدم وجود تكلفة شراء موثوقة محفوظة معها. لم تُعتبر تكلفتها صفرًا.',
        'Left out of the profit: ' . implode(' and ', $parts_en) . ', because no reliable purchase cost was saved with them. Their cost was not treated as zero.',
    ];
}

const SALES_PROFIT_NAME = ['إجمالي ربح المبيعات', 'Gross sales profit'];
const SALES_PROFIT_DEFINITION = [
    'قيمة البيع بعد الخصم وبدون الضريبة، ناقص تكلفة شراء القطعة المحفوظة وقت البيع. المصنعية والرسوم المحصّلة من العميل جزء من الإيراد. المرتجعات المكتملة تُعكس بتاريخ الاسترداد.',
    'Sale value after discounts and without VAT, minus the purchase cost saved with each item at the time of sale. Making charges and fees paid by the customer are part of the revenue. Completed refunds are reversed on the refund date.',
];
const SALES_PROFIT_EXCLUDES = [
    'لا يشمل الرواتب والإيجار والمصاريف التشغيلية.',
    'It does not include salaries, rent or other operating expenses.',
];
