<?php
/*
 * Register closing reports for the shop manager (public/register-reports.php, its CSV export and the PDF download).
 * Read only. Every query is limited to the manager's shop (and the branch scope when one is chosen).
 *
 * Which shifts: sessions whose BUSINESS DAY (the day the register was opened, Bahrain time) is in the period and that
 * have been closed at least once (closed, returned or approved). Open registers are not in the totals; they are counted
 * apart, because their figures can still change.
 *
 * No double counting:
 *   - one row per shift, from the snapshot saved with its LATEST count (cash_register_sessions.current_closing_id);
 *     earlier counts (returned for correction) are history, never added again;
 *   - a sale or refund belongs to one shift only (sales.register_session_id / return_requests.register_session_id).
 *
 * Three different things, never mixed:
 *   CASH (the drawer):  opening, expected, counted and the difference are BALANCES of one shift: shown per shift only,
 *                       never added across shifts (the cash left in the drawer is the next shift's opening cash).
 *                       What adds up across shifts are the cash MOVEMENTS: cash sales + cash in − cash refunds − cash
 *                       out = net cash of the shifts, and the counting differences (shortages and surpluses).
 *   NET SALES:          invoice totals (VAT included, after discounts) of every payment method − refunds of every method.
 *   PROFIT:             gross sales profit (src/sales_profit.php definition: revenue without VAT − saved purchase cost,
 *                       refunds reversed, lines without a reliable cost left out). Only for accounts allowed to see
 *                       purchase costs (checked on the server by the callers with sales_profit_allowed()).
 * Money in integer fils.
 */

require_once __DIR__ . '/cash_register.php';
require_once __DIR__ . '/cash_register_review.php';
require_once __DIR__ . '/report_periods.php';
require_once __DIR__ . '/sales_profit.php';

const REGISTER_REPORT_GROUPS = ['shift', 'day', 'week', 'month'];
const REGISTER_REPORT_DEFAULT_GROUP = 'day';
const REGISTER_REPORT_GROUP_LABELS = [
    'shift' => ['حسب الوردية', 'Per shift'], 'day' => ['يومي', 'Daily'], 'week' => ['أسبوعي', 'Weekly'], 'month' => ['شهري', 'Monthly'],
];
const REGISTER_REPORT_REVIEW_LABELS = [
    'pending' => ['بانتظار المراجعة', 'Awaiting review'], 'returned' => ['أُعيد للتصحيح', 'Returned'], 'approved' => ['معتمد', 'Approved'],
];
/** The figures that add up across shifts (cash movements, differences, sales, profit). */
const REGISTER_REPORT_SUMS = ['shifts', 'cash_sales_fils', 'cash_in_fils', 'cash_refunds_fils', 'cash_out_fils', 'net_cash_fils', 'shortage_fils', 'surplus_fils',
    'difference_fils', 'card_sales_fils', 'bank_sales_fils', 'gross_sales_fils', 'discount_fils', 'vat_fils', 'refunds_fils', 'net_sales_fils',
    'approved', 'pending', 'returned', 'profit_fils', 'profit_revenue_fils', 'profit_cost_fils', 'excluded_lines'];

/** Filters from the query: period (report_periods.php), group, branch (the manager's scope, already in ?branch=). */
function register_report_filters(array $query, array $branches, ?DateTimeImmutable $now = null): array
{
    $group = is_string($query['group'] ?? null) && in_array($query['group'], REGISTER_REPORT_GROUPS, true) ? $query['group'] : REGISTER_REPORT_DEFAULT_GROUP;
    $branch = null;
    if (is_string($query['branch'] ?? null) && ctype_digit($query['branch'])) {
        foreach ($branches as $row) {
            if ((int) $row['id'] === (int) $query['branch']) {
                $branch = (int) $query['branch'];
            }
        }
    }
    return ['period' => resolve_report_period($query, $now), 'group' => $group, 'branch_id' => $branch];
}

/** The filters as query parameters (links, CSV, PDF). The branch is left to the manager's scope. */
function register_report_query(array $filters, array $extra = []): array
{
    $query = ['period' => $filters['period']['key'], 'group' => $filters['group']];
    if ($filters['period']['key'] === 'custom') {
        $query += ['from' => $filters['period']['from_input'], 'to' => $filters['period']['to_input']];
    }
    return $query + $extra;
}

/** First and last business day of the period (Y-m-d, both included). */
function register_report_days(array $period): array
{
    return [$period['first_day'], $period['last_day']];
}

/** The group key and its label for a business day ('week' starts on Sunday, the Bahrain working week). */
function register_report_bucket(string $group, string $business_date, int $session_id): array
{
    $day = new DateTimeImmutable($business_date, report_timezone());
    return match ($group) {
        'shift' => [(string) $session_id, $business_date],
        'day' => [$business_date, $business_date],
        'week' => (function () use ($day) {
            $start = $day->modify('-' . (int) $day->format('w') . ' days');
            return [$start->format('Y-m-d'), $start->format('Y-m-d') . ' – ' . $start->modify('+6 days')->format('Y-m-d')];
        })(),
        'month' => [$day->format('Y-m'), $day->format('Y-m')],
    };
}

/** Empty sums. */
function register_report_zero(): array
{
    return array_fill_keys(REGISTER_REPORT_SUMS, 0);
}

/**
 * The report. $with_profit: the caller already checked sales_profit_allowed().
 * Returns: shifts (one row per closed shift, oldest first), groups (rows per group with sums), totals, by_branch,
 *          open (registers of the period not closed yet: count + rows), outside (sales of the period with no register
 *          shift: invoices + total), with_profit, days [from, to].
 */
function register_report_build(int $shop_id, array $filters, bool $with_profit): array
{
    $db = get_database_connection();
    [$from, $to] = register_report_days($filters['period']);
    [$scope, $params] = register_scope_sql($shop_id, $filters['branch_id']);
    $params += ['from' => $from, 'to' => $to];

    $statement = $db->prepare("SELECT s.id, s.branch_id, s.status, s.business_date, s.opened_at, s.closed_at, s.opened_by_name,
                                      b.name_ar AS branch_name_ar, b.name_en AS branch_name_en,
                                      c.id AS closing_id, c.revision, c.review_status, c.counted_by_name,
                                      c.opening_cash_fils, c.cash_sales_fils, c.cash_sales_count, c.card_sales_fils, c.bank_sales_fils,
                                      c.gross_sales_fils, c.discount_fils, c.vat_fils, c.cash_refunds_fils, c.card_refunds_fils, c.bank_refunds_fils,
                                      c.cash_in_fils, c.cash_out_fils, c.expected_cash_fils, c.counted_cash_fils, c.difference_fils, c.result
                                 FROM cash_register_sessions s
                                 JOIN cash_register_closings c ON c.id = s.current_closing_id
                                 JOIN branches b ON b.id = s.branch_id
                                WHERE {$scope} AND s.status <> 'open' AND s.business_date BETWEEN :from AND :to
                                ORDER BY s.business_date, s.opened_at, s.id");
    $statement->execute($params);
    $shifts = [];
    foreach ($statement->fetchAll() as $row) {
        foreach ($row as $key => $value) {
            if (str_ends_with($key, '_fils') || str_ends_with($key, '_count') || in_array($key, ['id', 'branch_id', 'closing_id', 'revision'], true)) {
                $row[$key] = (int) $value;
            }
        }
        $row['net_cash_fils'] = $row['cash_sales_fils'] + $row['cash_in_fils'] - $row['cash_refunds_fils'] - $row['cash_out_fils'];
        $row['refunds_fils'] = $row['cash_refunds_fils'] + $row['card_refunds_fils'] + $row['bank_refunds_fils'];
        $row['net_sales_fils'] = $row['gross_sales_fils'] - $row['refunds_fils'];
        $row['shortage_fils'] = $row['difference_fils'] < 0 ? -$row['difference_fils'] : 0;
        $row['surplus_fils'] = $row['difference_fils'] > 0 ? $row['difference_fils'] : 0;
        $row['shifts'] = 1;
        foreach (['approved', 'pending', 'returned'] as $state) {
            $row[$state] = $row['review_status'] === $state ? 1 : 0;
        }
        $row += ['profit_fils' => 0, 'profit_revenue_fils' => 0, 'profit_cost_fils' => 0, 'excluded_lines' => 0];
        $shifts[$row['id']] = $row;
    }

    // Gross profit of each shift's own sales and refunds (same definition as the sales report)
    if ($with_profit && $shifts !== []) {
        $ids = implode(',', array_map('intval', array_keys($shifts)));
        foreach ([1 => "SELECT s.register_session_id AS sid, l.total_fils, l.vat_fils, l.cost_fils FROM sale_lines l JOIN sales s ON s.id = l.sale_id
                        WHERE s.shop_id = :shop AND s.register_session_id IN ({$ids})",
                  -1 => "SELECT r.register_session_id AS sid, l.total_fils, l.vat_fils, l.cost_fils FROM return_requests r JOIN sale_lines l ON l.id = r.sale_line_id
                         WHERE r.shop_id = :shop AND r.status = 'refunded' AND r.register_session_id IN ({$ids})"] as $sign => $lines) {
            $statement = $db->prepare("SELECT sid, COALESCE(SUM(total_fils - vat_fils) FILTER (WHERE cost_fils > 0), 0) AS revenue,
                                              COALESCE(SUM(cost_fils) FILTER (WHERE cost_fils > 0), 0) AS cost, COUNT(*) FILTER (WHERE NOT (cost_fils > 0)) AS excluded
                                         FROM ({$lines}) l GROUP BY sid");
            $statement->execute(['shop' => $shop_id]);
            foreach ($statement->fetchAll() as $row) {
                $id = (int) $row['sid'];
                $shifts[$id]['profit_revenue_fils'] += $sign * (int) $row['revenue'];
                $shifts[$id]['profit_cost_fils'] += $sign * (int) $row['cost'];
                $shifts[$id]['excluded_lines'] += (int) $row['excluded'];
                $shifts[$id]['profit_fils'] = $shifts[$id]['profit_revenue_fils'] - $shifts[$id]['profit_cost_fils'];
            }
        }
    }

    $groups = [];
    $totals = register_report_zero();
    $by_branch = [];
    foreach ($shifts as $row) {
        [$key, $label] = register_report_bucket($filters['group'], $row['business_date'], $row['id']);
        $groups[$key] ??= ['key' => $key, 'label' => $label] + register_report_zero();
        $by_branch[$row['branch_id']] ??= ['branch_name_ar' => $row['branch_name_ar'], 'branch_name_en' => $row['branch_name_en']] + register_report_zero();
        foreach (REGISTER_REPORT_SUMS as $field) {
            $groups[$key][$field] += $row[$field];
            $totals[$field] += $row[$field];
            $by_branch[$row['branch_id']][$field] += $row[$field];
        }
        if ($filters['group'] === 'shift') {
            $groups[$key]['shift'] = $row;
        }
    }

    // Registers of the period that are still open: not in the totals
    $statement = $db->prepare("SELECT s.id, s.business_date, s.opened_at, b.name_ar AS branch_name_ar, b.name_en AS branch_name_en
                                 FROM cash_register_sessions s JOIN branches b ON b.id = s.branch_id
                                WHERE {$scope} AND s.status = 'open' AND s.business_date BETWEEN :from AND :to ORDER BY s.opened_at");
    $statement->execute($params);
    $open = $statement->fetchAll();

    // Sales of the period recorded without a register shift (register not required, or before registers were used)
    $outside_params = ['shop' => $shop_id, 'start' => period_time_param($filters['period']['start']), 'end' => period_time_param($filters['period']['end'])];
    $branch_sql = '';
    if ($filters['branch_id'] !== null) {
        $branch_sql = ' AND branch_id = :branch';
        $outside_params['branch'] = $filters['branch_id'];
    }
    $statement = $db->prepare("SELECT COUNT(*) AS invoices, COALESCE(SUM(total_fils), 0) AS total_fils FROM sales
                                WHERE shop_id = :shop AND register_session_id IS NULL AND created_at >= :start AND created_at < :end{$branch_sql}");
    $statement->execute($outside_params);
    $outside = array_map('intval', $statement->fetch());

    return ['shifts' => array_values($shifts), 'groups' => array_values($groups), 'totals' => $totals, 'by_branch' => $by_branch,
            'open' => $open, 'outside' => $outside, 'with_profit' => $with_profit, 'days' => [$from, $to]];
}

/* ---------------------------------------------------------------- Shared texts (page, CSV, PDF) ---------------------------------------------------------------- */

const REGISTER_REPORT_NOTES = [
    'balances' => ['الرصيد الافتتاحي والنقد المتوقع والمعدود أرصدة لوردية واحدة، فتظهر لكل وردية فقط ولا تُجمع؛ لأن النقد المتبقي في الدرج يصبح رصيد افتتاح الوردية التالية.',
                   'Opening, expected and counted cash are the balances of one shift, so they are shown per shift only and never added up: the cash left in the drawer becomes the next shift\'s opening cash.'],
    'net_cash' => ['صافي النقد = المبيعات النقدية + الإيداع النقدي − المرتجعات النقدية − السحب النقدي.',
                   'Net cash = cash sales + cash in − cash refunds − cash out.'],
    'latest'   => ['تُحسب كل وردية مرة واحدة من آخر عدّ لها؛ العدّات السابقة التي أُعيدت للتصحيح لا تُضاف.',
                   'Each shift counts once, from its latest count; earlier counts returned for correction are not added.'],
    'net_sales' => ['صافي المبيعات = إجمالي الفواتير بكل طرق الدفع (شامل الضريبة وبعد الخصم) − المرتجعات بكل الطرق. ليس ربحًا وليس نقدًا في الدرج.',
                    'Net sales = invoice totals of every payment method (VAT included, after discounts) − refunds of every method. It is not profit and not cash in the drawer.'],
    'days'     => ['الوردية تتبع يوم العمل الذي فُتح فيه الصندوق (بتوقيت البحرين). الأسبوع يبدأ يوم الأحد.',
                   'A shift belongs to the business day its register was opened (Bahrain time). Weeks start on Sunday.'],
];

/** Notes for this report (texts in the page language). */
function register_report_notes(array $report): array
{
    $notes = array_map(fn ($n) => tx($n[0], $n[1]), array_values(REGISTER_REPORT_NOTES));
    if ($report['with_profit']) {
        $notes[] = tx(SALES_PROFIT_NAME[0] . ' = ' . SALES_PROFIT_DEFINITION[0] . ' ' . SALES_PROFIT_EXCLUDES[0],
                      SALES_PROFIT_NAME[1] . ' = ' . SALES_PROFIT_DEFINITION[1] . ' ' . SALES_PROFIT_EXCLUDES[1]);
        if ($report['totals']['excluded_lines'] > 0) {
            $notes[] = tx('سطور بلا تكلفة شراء موثوقة لم تدخل في الربح: ', 'Lines without a reliable purchase cost left out of the profit: ') . $report['totals']['excluded_lines'];
        }
    }
    if ($report['open'] !== []) {
        $notes[] = tx('صناديق مفتوحة في هذه الفترة ولم تدخل في المجاميع لأنها لم تُقفل بعد: ', 'Registers of this period still open and not in the totals, because they are not closed yet: ') . count($report['open']);
    }
    if ($report['outside']['invoices'] > 0) {
        $notes[] = tx('فواتير الفترة المسجّلة خارج أي وردية صندوق (لا تدخل هنا وتظهر في تقرير المبيعات): ', 'Invoices of the period recorded outside any register shift (not included here; they are in the sales report): ')
            . $report['outside']['invoices'] . ' · ' . format_fils_as_bhd_display($report['outside']['total_fils']) . tx(' د.ب', ' BHD');
    }
    return $notes;
}

/**
 * Columns of the main table: [key, label_ar, label_en, 'num'|'text']. Per shift it adds the shift's balances (opening,
 * expected, counted), its difference and its review; grouped rows show the shortages and surpluses instead (balances
 * are never added up).
 */
function register_report_columns(string $group, bool $with_profit): array
{
    $per_shift = $group === 'shift';
    $columns = $per_shift
        ? [['day', 'يوم العمل', 'Business day', 'text'], ['branch', 'الفرع', 'Branch', 'text'], ['shift', 'الوردية', 'Shift', 'text'], ['opening_cash_fils', 'الافتتاح', 'Opening', 'num']]
        : [['label', ...['day' => ['اليوم', 'Day'], 'week' => ['الأسبوع', 'Week'], 'month' => ['الشهر', 'Month']][$group], 'text'], ['shifts', 'الورديات', 'Shifts', 'num']];
    $columns = array_merge($columns, [['cash_sales_fils', 'مبيعات نقدية', 'Cash sales', 'num'], ['cash_in_fils', 'إيداع نقدي', 'Cash in', 'num'],
        ['cash_refunds_fils', 'مرتجعات نقدية', 'Cash refunds', 'num'], ['cash_out_fils', 'سحب نقدي', 'Cash out', 'num'], ['net_cash_fils', 'صافي النقد', 'Net cash', 'num']]);
    $columns = array_merge($columns, $per_shift
        ? [['expected_cash_fils', 'المتوقع', 'Expected', 'num'], ['counted_cash_fils', 'المعدود', 'Counted', 'num'], ['difference_fils', 'الفرق', 'Difference', 'num']]
        : [['shortage_fils', 'العجز', 'Shortages', 'num'], ['surplus_fils', 'الزيادة', 'Surpluses', 'num']]);
    $columns[] = ['net_sales_fils', 'صافي المبيعات', 'Net sales', 'num'];
    if ($with_profit) {
        $columns[] = ['profit_fils', 'إجمالي الربح', 'Gross profit', 'num'];
    }
    $columns[] = $per_shift ? ['review', 'المراجعة', 'Review', 'text'] : ['approved', 'المعتمدة', 'Approved', 'text'];
    return $columns;
}

/** Columns of the per-branch table. */
function register_report_branch_columns(bool $with_profit): array
{
    $columns = [['branch', 'الفرع', 'Branch', 'text'], ['shifts', 'الورديات', 'Shifts', 'num'], ['net_cash_fils', 'صافي النقد', 'Net cash', 'num'],
                ['shortage_fils', 'العجز', 'Shortages', 'num'], ['surplus_fils', 'الزيادة', 'Surpluses', 'num'], ['net_sales_fils', 'صافي المبيعات', 'Net sales', 'num']];
    if ($with_profit) {
        $columns[] = ['profit_fils', 'إجمالي الربح', 'Gross profit', 'num'];
    }
    return $columns;
}

/**
 * One cell. $row: a group row (with 'shift' when per shift), a branch row, or the totals ($foot). Returns a plain string
 * (numbers, dates) or [ar, en] for text that follows the page language.
 */
function register_report_cell(string $key, array $row, bool $foot): string|array
{
    $shift = $row['shift'] ?? null;
    if (str_ends_with($key, '_fils')) {
        if (in_array($key, ['opening_cash_fils', 'expected_cash_fils', 'counted_cash_fils'], true)) {   // balances: per shift only
            return $foot || $shift === null ? '' : format_fils_as_bhd_display($shift[$key]);
        }
        return format_fils_as_bhd_display($row[$key]);
    }
    $time = fn (?string $t) => $t === null ? '' : (new DateTimeImmutable($t))->setTimezone(report_timezone())->format('H:i');
    return match ($key) {
        'day' => $foot ? ['الإجمالي', 'Total'] : $shift['business_date'],
        'branch' => $foot ? (isset($row['branch_name_ar']) ? ['الإجمالي', 'Total'] : '')
            : [($shift ?? $row)['branch_name_ar'], ($shift ?? $row)['branch_name_en'] ?: ($shift ?? $row)['branch_name_ar']],
        'shift' => $foot ? [$row['shifts'] . ' وردية', $row['shifts'] . ' shifts']
            : '#' . $shift['id'] . ' · ' . $time($shift['opened_at']) . '–' . $time($shift['closed_at'])
              . ($shift['revision'] > 1 ? ' · ' . $shift['revision'] . '×' : ''),
        'label' => $foot ? ['الإجمالي', 'Total'] : $row['label'],
        'shifts' => (string) $row['shifts'],
        'review' => $foot ? $row['approved'] . ' / ' . $row['shifts'] : REGISTER_REPORT_REVIEW_LABELS[$shift['review_status']],
        'approved' => $row['approved'] . ' / ' . $row['shifts'],
        default => '',
    };
}

/** A table as plain cells in the page language (CSV, PDF): [columns [[label, type]], rows, foot]. */
function register_report_plain(array $columns, array $rows, array $totals): array
{
    $text = fn ($cell) => is_array($cell) ? tx($cell[0], $cell[1]) : $cell;
    $money_col = fn ($c) => $c[3] === 'num' && str_ends_with($c[0], '_fils');
    return [array_map(fn ($c) => [tx($c[1] . ($money_col($c) ? ' (د.ب)' : ''), $c[2] . ($money_col($c) ? ' (BHD)' : '')), $c[3]], $columns),
            array_map(fn ($r) => array_map(fn ($c) => $text(register_report_cell($c[0], $r, false)), $columns), $rows),
            array_map(fn ($c) => $text(register_report_cell($c[0], $totals, true)), $columns)];
}

/** The main table, plain. */
function register_report_table(array $report, string $group): array
{
    return register_report_plain(register_report_columns($group, $report['with_profit']), $report['groups'], $report['totals']);
}

/** The per-branch table, plain. */
function register_report_branch_table(array $report): array
{
    $totals = $report['totals'] + ['branch_name_ar' => 'الإجمالي', 'branch_name_en' => 'Total'];
    return register_report_plain(register_report_branch_columns($report['with_profit']), array_values($report['by_branch']), $totals);
}

/** Report title, period line and branch name for the page, CSV and PDF. */
function register_report_period_text(array $filters): string
{
    $label = REPORT_PERIOD_LABELS[$filters['period']['key']] ?? [$filters['period']['key'], $filters['period']['key']];
    [$from, $to] = register_report_days($filters['period']);
    return tx($label[0], $label[1]) . ': ' . $from . ' – ' . $to . ' · ' . tx(...REGISTER_REPORT_GROUP_LABELS[$filters['group']]) . ' · ' . tx('أيام العمل بتوقيت البحرين', 'business days, Bahrain time');
}
