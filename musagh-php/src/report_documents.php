<?php
/*
 * Report documents for the PDF download (public/report-pdf.php): ONE snapshot of a report, built from the same data
 * functions and filters as its page and its CSV files, so the charts, tables and totals in the file always agree.
 *
 *   [
 *     'key', 'file', 'title', 'scope', 'period',            texts in the page language
 *     'kpis'    => [[label, value, hint], ...],
 *     'charts'  => [['key', 'title', 'rows' => [[label, value (int), display], ...]], ...],
 *     'tables'  => [['key', 'title', 'columns' => [[label, 'num'|'text'], ...], 'rows' => [[cell, ...], ...], 'foot' => ?row, 'wide' => bool], ...],
 *     'details' => same as a table (every matching row, not one page) or null,
 *     'notes'   => [text, ...],
 *   ]
 * Access is decided HERE on the server, never by the page: the account's own shop only, purchase cost only with
 * 'view_cost', the branch comparison only when the plan includes it. Read only.
 */

require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/money.php';
require_once __DIR__ . '/dashboard.php';
require_once __DIR__ . '/sales_reports.php';
require_once __DIR__ . '/sales_profit.php';
require_once __DIR__ . '/inventory_reports.php';
require_once __DIR__ . '/inventory_movements.php';
require_once __DIR__ . '/subscription_billing.php';
require_once __DIR__ . '/views/i18n.php';
require_once __DIR__ . '/views/inventory_report_views.php';
require_once __DIR__ . '/views/movement_report_views.php';
require_once __DIR__ . '/views/item_type_views.php';

const REPORT_DOCUMENT_KINDS = ['sales', 'inventory', 'movements', 'registers'];

/** "Period: 2026-11-01 – 2026-11-24 (Bahrain time)". */
function report_document_period(array $period): string
{
    $label = REPORT_PERIOD_LABELS[$period['key']] ?? [$period['key'], $period['key']];
    $end = $period['ends_now'] ? $period['end'] : $period['end']->modify('-1 second');
    return tx($label[0], $label[1]) . ': ' . $period['start']->format('Y-m-d') . ' – ' . $end->format('Y-m-d') . ' ' . tx('(بتوقيت البحرين)', '(Bahrain time)');
}

function report_document_branch_name(array $branches, ?int $branch_id): string
{
    foreach ($branches as $branch) {
        if ((int) $branch['id'] === $branch_id) {
            return tx($branch['name_ar'], $branch['name_en'] ?: $branch['name_ar']);
        }
    }
    return tx('جميع الفروع', 'All branches');
}

/** The sections a document offers in the download window: summary, charts, each table, details. */
function report_document_sections(array $doc): array
{
    $sections = [];
    if ($doc['kpis'] !== []) {
        $sections[] = ['summary', tx('ملخص المؤشرات', 'Key figures')];
    }
    if ($doc['charts'] !== []) {
        $sections[] = ['charts', tx('الرسوم البيانية', 'Charts')];
    }
    foreach ($doc['tables'] as $table) {
        $sections[] = ['table:' . $table['key'], $table['title']];
    }
    if ($doc['details'] !== null) {
        $sections[] = ['details', $doc['details']['title']];
    }
    return $sections;
}

function build_report_document(string $kind, array $account, array $query): array
{
    return match ($kind) {
        'sales' => sales_report_document($account, $query),
        'inventory' => inventory_report_document($account, $query),
        'movements' => movement_report_document($account, $query),
        'registers' => register_report_document($account, $query),
    };
}

/* ---------- Sales and invoices ---------- */

function sales_report_document(array $account, array $query): array
{
    $shop_id = (int) $account['shop_id'];
    $branches = list_shop_branches($shop_id);
    $sellers = list_shop_sellers($shop_id);
    $filters = read_sales_filters($query, $branches, $sellers);
    $report = build_sales_report($shop_id, $filters, $branches);
    $summary = $report['summary'];
    $money = fn (int $fils) => format_fils_as_bhd_display($fils);
    $bhd = tx(' د.ب', ' BHD');
    $comparison = plan_module_enabled($shop_id, 'branch_comparison');
    $payment = fn (string $method) => tx(...(get_translations()['pay.' . $method] ?? [$method, $method]));

    $scope = [report_document_branch_name($branches, $filters['branch_id'])];
    if ($filters['payment'] !== null) {
        $scope[] = $payment($filters['payment']);
    }
    if ($filters['seller_id'] !== null) {
        foreach ($sellers as $seller) {
            if ((int) $seller['id'] === $filters['seller_id']) {
                $scope[] = tx($seller['display_name_ar'], $seller['display_name_en']);
            }
        }
    }
    if ($filters['search'] !== '') {
        $scope[] = tx('رقم الفاتورة: ', 'Invoice no.: ') . $filters['search'];
    }

    $kpis = [
        [tx('عدد الفواتير', 'Invoices'), (string) $summary['invoices'], tx('متوسط الفاتورة: ', 'Average invoice: ') . $money($summary['average_fils']) . $bhd],
        [tx('إجمالي المبيعات', 'Total sales'), $money($summary['total_fils']) . $bhd, tx('شامل الضريبة وبعد الخصم', 'Including VAT, after discounts')],
        [tx('ضريبة القيمة المضافة', 'VAT'), $money($summary['vat_fils']) . $bhd, ''],
        [tx('الخصومات', 'Discounts given'), $money($summary['discount_fils']) . $bhd, ''],
        [tx('مبالغ مستردة في الفترة', 'Refunded in the period'), $money($report['refunds']['refund_fils']) . $bhd, $report['refunds']['refunds'] . ' ' . tx('استرداد مكتمل', 'refunds completed')],
    ];
    // Gross sales profit: purchase costs, so only for accounts allowed to see them (checked here, on the server)
    $profit = sales_profit_allowed($account) ? build_sales_profit($shop_id, $filters) : null;
    if ($profit !== null) {
        $kpis[] = [tx(SALES_PROFIT_NAME[0], SALES_PROFIT_NAME[1]), $money($profit['net']['profit_fils']) . $bhd,
            tx('هامش الربح: ', 'Margin: ') . format_profit_margin($profit['net']['margin_bp']) . ($profit['net']['margin_bp'] === null ? '' : '%') . tx(' · بدون الضريبة', ' · without VAT')];
    }
    $charts = [];
    $tables = [];
    if ($comparison) {
        $charts[] = ['key' => 'branch', 'title' => tx('إجمالي المبيعات حسب الفرع (د.ب)', 'Total sales by branch (BHD)'),
            'rows' => array_map(fn ($r) => [tx($r['branch']['name_ar'], $r['branch']['name_en']), $r['total_fils'], $money($r['total_fils'])], array_values($report['by_branch']))];
        $tables[] = ['key' => 'branch', 'title' => tx('المبيعات حسب الفرع', 'Sales by branch'), 'wide' => false,
            'columns' => [[tx('الفرع', 'Branch'), 'text'], [tx('الفواتير', 'Invoices'), 'num'], [tx('الإجمالي (د.ب)', 'Total (BHD)'), 'num'], [tx('الضريبة (د.ب)', 'VAT (BHD)'), 'num'], [tx('الخصومات (د.ب)', 'Discounts (BHD)'), 'num']],
            'rows' => array_map(fn ($r) => [tx($r['branch']['name_ar'], $r['branch']['name_en']), (string) $r['invoices'], $money($r['total_fils']), $money($r['vat_fils']), $money($r['discount_fils'])], array_values($report['by_branch'])),
            'foot' => [tx('الإجمالي', 'Total'), (string) $summary['invoices'], $money($summary['total_fils']), $money($summary['vat_fils']), $money($summary['discount_fils'])]];
    }
    $charts[] = ['key' => 'payment', 'title' => tx('المبيعات حسب طريقة الدفع (د.ب)', 'Sales by payment method (BHD)'),
        'rows' => array_map(fn ($m, $r) => [$payment($m), $r['total_fils'], $money($r['total_fils'])], array_keys($report['by_payment']), array_values($report['by_payment']))];
    $charts[] = ['key' => 'karat', 'title' => tx('الذهب المباع حسب العيار (غ)', 'Gold sold by karat (g)'),
        'rows' => array_map(fn ($k, $r) => [$k . 'K', $r['weight_mg'], format_mg_as_grams($r['weight_mg'])], array_keys($report['by_karat']), array_values($report['by_karat']))];
    $charts[] = ['key' => 'timeline', 'title' => ($filters['period']['granularity'] === 'day' ? tx('المبيعات حسب اليوم (د.ب)', 'Sales per day (BHD)') : tx('المبيعات حسب الشهر (د.ب)', 'Sales per month (BHD)')),
        'rows' => array_map(fn ($b, $r) => [(string) $b, $r['total_fils'], $money($r['total_fils'])], array_keys($report['timeline']), array_values($report['timeline']))];

    $tax_base = ['value_add' => ['على المصنعية والرسوم', 'On making charges and fees'], 'full' => ['على كامل السعر', 'On the full price']];
    $tables[] = ['key' => 'vat', 'title' => tx('ضريبة القيمة المضافة حسب القاعدة', 'VAT by tax rule'), 'wide' => true,
        'columns' => [[tx('القاعدة', 'Rule'), 'text'], [tx('الفواتير', 'Invoices'), 'num'], [tx('الخاضع للضريبة (د.ب)', 'Taxable (BHD)'), 'num'], [tx('الضريبة (د.ب)', 'VAT (BHD)'), 'num']],
        'rows' => array_map(fn ($r) => [$r['tax_enabled'] ? format_bp_as_percent((int) $r['tax_rate_bp']) . '% · ' . tx(...($tax_base[$r['tax_base']] ?? [$r['tax_base'], $r['tax_base']])) : tx('بدون ضريبة', 'No VAT'),
            (string) $r['invoices'], $money($r['taxable_fils']), $money($r['vat_fils'])], $report['vat']),
        'foot' => [tx('الإجمالي', 'Total'), (string) $summary['invoices'], $money(array_sum(array_column($report['vat'], 'taxable_fils'))), $money($summary['vat_fils'])]];
    $tables[] = ['key' => 'payment', 'title' => tx('طرق الدفع', 'Payment methods'), 'wide' => false,
        'columns' => [[tx('الطريقة', 'Method'), 'text'], [tx('الفواتير', 'Invoices'), 'num'], [tx('الإجمالي (د.ب)', 'Total (BHD)'), 'num'], [tx('النسبة', 'Share'), 'num']],
        'rows' => array_map(fn ($m, $r) => [$payment($m), (string) $r['invoices'], $money($r['total_fils']), share_text($r['total_fils'], $summary['total_fils']) . '%'],
            array_keys($report['by_payment']), array_values($report['by_payment']))];
    $tables[] = ['key' => 'karat', 'title' => tx('الذهب المباع حسب العيار', 'Gold sold by karat'), 'wide' => false,
        'columns' => [[tx('العيار', 'Karat'), 'text'], [tx('القطع', 'Items'), 'num'], [tx('الوزن (غ)', 'Weight (g)'), 'num'], [tx('قيمة الذهب (د.ب)', 'Gold value (BHD)'), 'num']],
        'rows' => array_map(fn ($k, $r) => [$k . 'K', (string) $r['lines'], format_mg_as_grams($r['weight_mg']), $money($r['gold_fils'])], array_keys($report['by_karat']), array_values($report['by_karat']))];
    $tables[] = ['key' => 'seller', 'title' => tx('المبيعات حسب البائع', 'Sales by seller'), 'wide' => true,
        'columns' => [[tx('البائع', 'Seller'), 'text'], [tx('الفواتير', 'Invoices'), 'num'], [tx('الإجمالي (د.ب)', 'Total (BHD)'), 'num'], [tx('الخصومات (د.ب)', 'Discounts (BHD)'), 'num']],
        'rows' => array_map(fn ($r) => [tx($r['seller_name_ar'], $r['seller_name_en']), (string) $r['invoices'], $money($r['total_fils']), $money($r['discount_fils'])], $report['by_seller'])];
    $tables[] = ['key' => 'timeline', 'title' => $filters['period']['granularity'] === 'day' ? tx('المبيعات حسب اليوم', 'Sales per day') : tx('المبيعات حسب الشهر', 'Sales per month'), 'wide' => false,
        'columns' => [[$filters['period']['granularity'] === 'day' ? tx('التاريخ', 'Date') : tx('الشهر', 'Month'), 'text'], [tx('الفواتير', 'Invoices'), 'num'], [tx('الإجمالي (د.ب)', 'Total (BHD)'), 'num'], [tx('الضريبة (د.ب)', 'VAT (BHD)'), 'num']],
        'rows' => array_map(fn ($b, $r) => [(string) $b, (string) $r['invoices'], $money($r['total_fils']), $money($r['vat_fils'])], array_keys($report['timeline']), array_values($report['timeline'])),
        'foot' => [tx('الإجمالي', 'Total'), (string) $summary['invoices'], $money($summary['total_fils']), $money($summary['vat_fils'])]];

    if ($profit !== null) {
        $tables[] = ['key' => 'profit', 'title' => tx(SALES_PROFIT_NAME[0], SALES_PROFIT_NAME[1]), 'wide' => true,
            'columns' => [[tx('البند', 'Item'), 'text'], [tx('القطع', 'Items'), 'num'], [tx('الإيراد بدون الضريبة (د.ب)', 'Revenue without VAT (BHD)'), 'num'],
                [tx('تكلفة الشراء (د.ب)', 'Purchase cost (BHD)'), 'num'], [tx('الربح (د.ب)', 'Profit (BHD)'), 'num']],
            'rows' => [
                [tx('مبيعات الفترة', 'Sales in the period'), (string) $profit['sales']['lines'], $money($profit['sales']['revenue_fils']),
                    $money($profit['sales']['cost_fils']), $money($profit['sales']['profit_fils'])],
                [tx('عكس المرتجعات المكتملة في الفترة', 'Refunds completed in the period (reversed)'), (string) $profit['refunds']['lines'],
                    $money(-$profit['refunds']['revenue_fils']), $money(-$profit['refunds']['cost_fils']), $money(-$profit['refunds']['profit_fils'])],
            ],
            'foot' => [tx(SALES_PROFIT_NAME[0], SALES_PROFIT_NAME[1]), '', $money($profit['net']['revenue_fils']), $money($profit['net']['cost_fils']), $money($profit['net']['profit_fils'])]];
    }

    $details = ['key' => 'details', 'title' => tx('تفاصيل الفواتير', 'Invoice details'), 'wide' => true,
        'columns' => [[tx('رقم الفاتورة', 'Invoice no.'), 'text'], [tx('التاريخ والوقت', 'Date and time'), 'text'], [tx('الفرع', 'Branch'), 'text'], [tx('البائع', 'Seller'), 'text'],
            [tx('الدفع', 'Payment'), 'text'], [tx('القطع', 'Items'), 'num'], [tx('الخصم (د.ب)', 'Discount (BHD)'), 'num'], [tx('الضريبة (د.ب)', 'VAT (BHD)'), 'num'], [tx('الإجمالي (د.ب)', 'Total (BHD)'), 'num']],
        'rows' => [], 'foot' => null];
    foreach (list_sales_invoices($shop_id, $filters, null)['invoices'] as $inv) {   // every matching invoice, not one page
        $details['rows'][] = [$inv['invoice_no'] . ((int) $inv['refunded_lines'] > 0 ? tx(' (فيها استرداد)', ' (refund)') : ''), (string) $inv['sold_at'],
            tx($inv['branch_name_ar'], $inv['branch_name_en']), tx($inv['seller_name_ar'], $inv['seller_name_en']), $payment($inv['payment_method']),
            (string) (int) $inv['lines'], $money((int) $inv['discount_fils']), $money((int) $inv['vat_fils']), $money((int) $inv['total_fils'])];
    }
    $details['foot'] = [tx('الإجمالي', 'Total'), count($details['rows']) . ' ' . tx('فاتورة', 'invoices'), '', '', '', '', $money($summary['discount_fils']), $money($summary['vat_fils']), $money($summary['total_fils'])];

    return ['key' => 'sales', 'file' => 'sales-report', 'title' => tx('تقرير المبيعات والفواتير', 'Sales and invoices report'),
        'scope' => implode(' · ', $scope), 'period' => report_document_period($filters['period']), 'kpis' => $kpis, 'charts' => $charts,
        'tables' => $tables, 'details' => $details,
        'notes' => array_values(array_filter([
            tx('المبالغ كما سُجّلت في الفواتير. المبالغ المستردة هي الاستردادات المكتملة خلال الفترة وقد تخص فواتير أقدم.',
               'Amounts are as recorded on the invoices. Refunds are those completed during the period and may belong to older invoices.'),
            $profit === null ? null : tx(SALES_PROFIT_NAME[0] . ' = ' . SALES_PROFIT_DEFINITION[0] . ' ' . SALES_PROFIT_EXCLUDES[0],
                                          SALES_PROFIT_NAME[1] . ' = ' . SALES_PROFIT_DEFINITION[1] . ' ' . SALES_PROFIT_EXCLUDES[1]),
            $profit === null || ($exclusion = sales_profit_exclusion_text($profit)) === null ? null : tx($exclusion[0], $exclusion[1]),
        ]))];
}

/* ---------- Current inventory ---------- */

function inventory_report_document(array $account, array $query): array
{
    $shop_id = (int) $account['shop_id'];
    $can_cost = account_can($account, 'view_cost');
    $choices = get_report_choices($shop_id);
    $filters = read_report_filters($query, $choices);
    $report = build_inventory_reports($shop_id, $filters, $choices);
    $summary = $report['summary'];
    $grams = fn (int $mg) => format_mg_as_grams($mg);
    $money = fn (?int $fils) => $fils === null ? '—' : format_fils_as_bhd_display($fils);
    $comparison = plan_module_enabled($shop_id, 'branch_comparison');
    $type_name = fn (string $key) => tx(...get_item_type_names($choices['types'], $key));
    $statuses = report_statuses($filters);

    $scope = [report_document_branch_name($choices['branches'], $filters['branch_id'])];
    if ($filters['karat'] !== null) {
        $scope[] = $filters['karat'] . 'K';
    }
    if ($filters['type'] !== null) {
        $scope[] = $type_name($filters['type']);
    }
    $scope[] = implode(' / ', array_map(fn ($s) => label_text(REPORT_STATUS_LABELS[$s]), $statuses));

    $kpis = [[tx('عدد القطع', 'Items'), (string) $summary['count'], ''], [tx('إجمالي الوزن', 'Total weight'), $grams($summary['weight_mg']) . tx(' غ', ' g'), '']];
    if ($report['unsold_only']) {
        $kpis[] = [tx('القيمة التقديرية للذهب', 'Estimated gold value'), $summary['gold_value_fils'] === null ? '—' : $money($summary['gold_value_fils']) . tx(' د.ب', ' BHD'),
            $report['rate_status'] === 'fresh' ? tx('قيمة الذهب الخام فقط', 'Raw gold value only') : tx('بآخر سعر محفوظ، وهو قديم', 'At the last saved rate, out of date')];
    }
    if ($can_cost) {
        $kpis[] = [tx('تكلفة المخزون', 'Inventory cost'), $money($summary['cost_fils']) . tx(' د.ب', ' BHD'), tx('سعر الشراء', 'Purchase cost')];
    }
    $kpis[] = [tx('متوسط عمر المخزون', 'Average stock age'), $summary['average_age_days'] === null ? '—' : $summary['average_age_days'] . tx(' يوم', ' days'), ''];

    // The same columns as the page's tables (cost only with view_cost; value only for unsold stock)
    $total_columns = [[tx('القطع', 'Items'), 'num'], [tx('الوزن (غ)', 'Weight (g)'), 'num'], [tx('النسبة من الوزن', 'Share of weight'), 'num']];
    if ($can_cost) {
        $total_columns[] = [tx('التكلفة (د.ب)', 'Cost (BHD)'), 'num'];
    }
    if ($report['unsold_only']) {
        $total_columns[] = [tx('القيمة التقديرية (د.ب)', 'Estimated value (BHD)'), 'num'];
    }
    $cells = function (array $t, int $whole) use ($grams, $money, $can_cost, $report): array {
        $row = [(string) $t['count'], $grams($t['weight_mg']), share_text($t['weight_mg'], $whole) . '%'];
        if ($can_cost) {
            $row[] = $money($t['cost_fils']);
        }
        if ($report['unsold_only']) {
            $row[] = $money($t['gold_value_fils']);
        }
        return $row;
    };
    $charts = [];
    $tables = [];
    if ($comparison) {
        $charts[] = ['key' => 'branch', 'title' => tx('الوزن حسب الفرع (غ)', 'Weight by branch (g)'),
            'rows' => array_map(fn ($t) => [tx($t['branch']['name_ar'], $t['branch']['name_en']), $t['weight_mg'], $grams($t['weight_mg'])], array_values($report['by_branch']))];
        $tables[] = ['key' => 'branch', 'title' => tx('المخزون حسب الفرع', 'Stock by branch'), 'wide' => false, 'columns' => array_merge([[tx('الفرع', 'Branch'), 'text']], $total_columns),
            'rows' => array_map(fn ($t) => array_merge([tx($t['branch']['name_ar'], $t['branch']['name_en'])], $cells($t, $summary['weight_mg'])), array_values($report['by_branch'])),
            'foot' => array_merge([tx('الإجمالي', 'Total')], $cells($summary, $summary['weight_mg']))];
    }
    $charts[] = ['key' => 'karat', 'title' => tx('الوزن حسب العيار (غ)', 'Weight by karat (g)'),
        'rows' => array_map(fn ($k, $t) => [$k . 'K', $t['weight_mg'], $grams($t['weight_mg'])], array_keys($report['by_karat']), array_values($report['by_karat']))];
    $charts[] = ['key' => 'type', 'title' => tx('عدد القطع حسب النوع', 'Items by type'),
        'rows' => array_map(fn ($k, $t) => [$type_name((string) $k), $t['count'], (string) $t['count']], array_keys($report['by_type']), array_values($report['by_type']))];
    $unsold_weight = array_sum(array_column($report['by_age'], 'weight_mg'));
    if ($report['unsold_only'] || array_intersect($statuses, ['available', 'in_transit', 'pending_inspection']) !== []) {
        $charts[] = ['key' => 'age', 'title' => tx('عدد القطع حسب العمر', 'Items by age'),
            'rows' => array_map(fn ($b, $t) => [label_text(AGE_BAND_LABELS[$b]), $t['count'], (string) $t['count']], array_keys($report['by_age']), array_values($report['by_age']))];
    }
    $tables[] = ['key' => 'karat', 'title' => tx('المخزون حسب العيار', 'Stock by karat'), 'wide' => false, 'columns' => array_merge([[tx('العيار', 'Karat'), 'text']], $total_columns),
        'rows' => array_map(fn ($k, $t) => array_merge([$k . 'K'], $cells($t, $summary['weight_mg'])), array_keys($report['by_karat']), array_values($report['by_karat']))];
    $tables[] = ['key' => 'age', 'title' => tx('عمر المخزون (غير المباع)', 'Stock age (unsold)'), 'wide' => false, 'columns' => array_merge([[tx('العمر', 'Age'), 'text']], $total_columns),
        'rows' => array_map(fn ($b, $t) => array_merge([label_text(AGE_BAND_LABELS[$b])], $cells($t, $unsold_weight)), array_keys($report['by_age']), array_values($report['by_age']))];
    $tables[] = ['key' => 'type', 'title' => tx('المخزون حسب نوع القطعة', 'Stock by item type'), 'wide' => false, 'columns' => array_merge([[tx('النوع', 'Item type'), 'text']], $total_columns),
        'rows' => array_map(fn ($k, $t) => array_merge([$type_name((string) $k)], $cells($t, $summary['weight_mg'])), array_keys($report['by_type']), array_values($report['by_type']))];

    // Details: every item that matches the filters (not only the 20 oldest shown on the page)
    [$where, $params] = report_conditions($shop_id, $filters);
    $statement = get_database_connection()->prepare(
        "SELECT i.code, i.item_type, i.karat, i.weight_mg, i.cost_fils, i.status, i.created_at, i.description_ar, i.description_en,
                b.name_ar AS branch_name_ar, b.name_en AS branch_name_en
           FROM items i JOIN branches b ON b.id = i.branch_id AND b.shop_id = i.shop_id WHERE {$where} ORDER BY i.created_at, i.id"
    );
    $statement->execute($params);
    $status_names = get_translations();
    $columns = [[tx('الرمز', 'Code'), 'text'], [tx('النوع', 'Type'), 'text'], [tx('الوصف', 'Description'), 'text'], [tx('العيار', 'Karat'), 'text'],
        [tx('الوزن (غ)', 'Weight (g)'), 'num'], [tx('الفرع', 'Branch'), 'text'], [tx('الحالة', 'Status'), 'text'], [tx('تاريخ التسجيل', 'Registered'), 'text']];
    if ($can_cost) {
        $columns[] = [tx('التكلفة (د.ب)', 'Cost (BHD)'), 'num'];
    }
    $details = ['key' => 'details', 'title' => tx('قائمة القطع المطابقة', 'Matching items'), 'wide' => true, 'columns' => $columns, 'rows' => [], 'foot' => null];
    foreach ($statement->fetchAll() as $item) {
        $row = [$item['code'], $type_name($item['item_type']), tx($item['description_ar'], $item['description_en'] ?: $item['description_ar']), $item['karat'] . 'K',
            $grams((int) $item['weight_mg']), tx($item['branch_name_ar'], $item['branch_name_en']), tx(...($status_names['status.' . $item['status']] ?? [$item['status'], $item['status']])),
            (new DateTimeImmutable($item['created_at']))->setTimezone(new DateTimeZone('Asia/Bahrain'))->format('Y-m-d')];
        if ($can_cost) {
            $row[] = $money((int) $item['cost_fils']);
        }
        $details['rows'][] = $row;
    }
    $foot = [tx('الإجمالي', 'Total'), count($details['rows']) . ' ' . tx('قطعة', 'items'), '', '', $grams($summary['weight_mg']), '', '', ''];
    if ($can_cost) {
        $foot[] = $money($summary['cost_fils']);
    }
    $details['foot'] = $foot;

    return ['key' => 'inventory', 'file' => 'inventory-report', 'title' => tx('تقرير المخزون الحالي', 'Current inventory report'),
        'scope' => implode(' · ', $scope), 'period' => tx('المخزون كما هو الآن', 'Stock as it is now'), 'kpis' => $kpis, 'charts' => $charts,
        'tables' => $tables, 'details' => $details,
        'notes' => [tx('القيمة التقديرية = وزن كل قطعة × سعر عيارها، للذهب الخام فقط بدون المصنعية والرسوم والضريبة.',
            'Estimated value = each item\'s weight × its karat rate, raw gold only, without making charges, fees or VAT.')]];
}

/* ---------- Inventory movements ---------- */

function movement_report_document(array $account, array $query): array
{
    $shop_id = (int) $account['shop_id'];
    $can_cost = account_can($account, 'view_cost');
    $choices = get_report_choices($shop_id);
    $filters = read_movement_filters($query, $choices);
    $movements = build_movement_report($shop_id, $filters, $choices);
    $registered = build_registration_report($shop_id, $filters, $choices);
    $grams = fn (int $mg) => format_mg_as_grams($mg);
    $type_name = fn (string $key) => tx(...get_item_type_names($choices['types'], $key));
    $kind_name = fn (string $kind) => tx(...MOVEMENT_KIND_LABELS[$kind][0]);

    $scope = [report_document_branch_name($choices['branches'], $filters['branch_id'])];
    if ($filters['karat'] !== null) {
        $scope[] = $filters['karat'] . 'K';
    }
    if ($filters['type'] !== null) {
        $scope[] = $type_name($filters['type']);
    }
    $kpis = [];
    foreach (MOVEMENT_KINDS as $kind) {
        $t = $movements['totals'][$kind];
        $kpis[] = [$kind_name($kind), (string) $t['count'], $grams($t['weight_mg']) . tx(' غ', ' g')];
    }
    if ($can_cost) {
        $kpis[] = [tx('تكلفة القطع المسجّلة', 'Cost of items registered'), format_fils_as_bhd_display($registered['summary']['cost_fils']) . tx(' د.ب', ' BHD'), tx('سعر الشراء', 'Purchase cost')];
    }
    $charts = [['key' => 'kinds', 'title' => tx('عدد الحركات حسب النوع', 'Movements by kind'),
        'rows' => array_map(fn ($k) => [$kind_name($k), $movements['totals'][$k]['count'], (string) $movements['totals'][$k]['count']], MOVEMENT_KINDS)]];
    $kind_columns = array_map(fn ($k) => [$kind_name($k), 'num'], MOVEMENT_KINDS);
    $kind_cells = fn (array $totals) => array_map(fn ($k) => $totals[$k]['count'] . ($totals[$k]['count'] > 0 ? ' · ' . $grams($totals[$k]['weight_mg']) . tx(' غ', ' g') : ''), MOVEMENT_KINDS);
    $tables = [
        ['key' => 'kinds', 'title' => tx('كل الحركات المسجّلة', 'All recorded movements'), 'wide' => false,
         'columns' => [[tx('الحركة', 'Movement'), 'text'], [tx('العدد', 'Count'), 'num'], [tx('الوزن (غ)', 'Weight (g)'), 'num']],
         'rows' => array_map(fn ($k) => [$kind_name($k), (string) $movements['totals'][$k]['count'], $grams($movements['totals'][$k]['weight_mg'])], MOVEMENT_KINDS)],
        ['key' => 'branch', 'title' => tx('الحركات حسب الفرع', 'Movements by branch'), 'wide' => true, 'columns' => array_merge([[tx('الفرع', 'Branch'), 'text']], $kind_columns),
         'rows' => array_map(fn ($r) => array_merge([tx($r['branch']['name_ar'], $r['branch']['name_en'])], $kind_cells($r['totals'])), array_values($movements['by_branch']))],
        ['key' => 'karat', 'title' => tx('الحركات حسب العيار', 'Movements by karat'), 'wide' => true, 'columns' => array_merge([[tx('العيار', 'Karat'), 'text']], $kind_columns),
         'rows' => array_map(fn ($k, $t) => array_merge([$k . 'K'], $kind_cells($t)), array_keys($movements['by_karat']), array_values($movements['by_karat']))],
        ['key' => 'type', 'title' => tx('الحركات حسب النوع', 'Movements by item type'), 'wide' => true, 'columns' => array_merge([[tx('النوع', 'Item type'), 'text']], $kind_columns),
         'rows' => array_map(fn ($k, $t) => array_merge([$type_name((string) $k)], $kind_cells($t)), array_keys($movements['by_type']), array_values($movements['by_type']))],
        ['key' => 'timeline', 'title' => $filters['period']['granularity'] === 'day' ? tx('الحركات حسب اليوم', 'Movements per day') : tx('الحركات حسب الشهر', 'Movements per month'), 'wide' => true,
         'columns' => array_merge([[$filters['period']['granularity'] === 'day' ? tx('التاريخ', 'Date') : tx('الشهر', 'Month'), 'text']], $kind_columns),
         'rows' => array_map(fn ($b, $t) => array_merge([(string) $b], $kind_cells($t)), array_keys($movements['timeline']), array_values($movements['timeline']))],
    ];
    $details = ['key' => 'details', 'title' => tx('تفاصيل حركة المخزون', 'Movement details'), 'wide' => true, 'foot' => null, 'rows' => [],
        'columns' => [[tx('الوقت', 'Time'), 'text'], [tx('الحركة', 'Movement'), 'text'], [tx('الرمز', 'Code'), 'text'], [tx('الفرع', 'Branch'), 'text'],
            [tx('النوع', 'Type'), 'text'], [tx('العيار', 'Karat'), 'text'], [tx('الوزن (غ)', 'Weight (g)'), 'num'], [tx('بعد الاسترداد', 'After refund'), 'text']]];
    foreach (list_movement_events($shop_id, $filters) as $e) {   // every movement in the period, not one page
        $details['rows'][] = [(string) $e['moved_at'], $kind_name($e['kind']), $e['code'], tx($e['branch_name_ar'], $e['branch_name_en']), $type_name($e['item_type']),
            $e['karat'] . 'K', $grams((int) $e['weight_mg']), $e['restocked'] === null ? '' : ($e['restocked'] ? tx('أُعيدت للمخزون', 'Back in stock') : tx('للفحص', 'To inspection'))];
    }
    return ['key' => 'movements', 'file' => 'inventory-movements', 'title' => tx('تقرير حركة المخزون', 'Inventory movements report'),
        'scope' => implode(' · ', $scope), 'period' => report_document_period($filters['period']), 'kpis' => $kpis, 'charts' => $charts,
        'tables' => $tables, 'details' => $details,
        'notes' => [tx('كل حركة تُحسب مرة واحدة بوقتها الدقيق، ولا تُجمع أنواع الحركات معًا. هذا ليس رصيدًا للمخزون في تاريخ سابق.',
            'Each movement is counted once at its exact time; kinds are not added together. This is not a stock balance for a past date.')]];
}

/* ---------- Register closings (src/cash_register_reports.php) ---------- */

function register_report_document(array $account, array $query): array
{
    require_once __DIR__ . '/cash_register_reports.php';
    $shop_id = (int) $account['shop_id'];
    $branches = list_shop_branches($shop_id);
    $filters = register_report_filters($query, $branches);
    // Gross profit: purchase costs, so only for accounts allowed to see them (checked here, on the server)
    $report = register_report_build($shop_id, $filters, sales_profit_allowed($account));
    $t = $report['totals'];
    $money = fn (int $fils) => format_fils_as_bhd_display($fils);
    $bhd = tx(' د.ب', ' BHD');

    $kpis = [
        [tx('الورديات المقفلة', 'Closed shifts'), (string) $t['shifts'], $t['approved'] . ' ' . tx('معتمدة', 'approved') . ' · ' . $t['pending'] . ' ' . tx('بانتظار المراجعة', 'awaiting review')
            . ($t['returned'] > 0 ? ' · ' . $t['returned'] . ' ' . tx('أُعيدت', 'returned') : '')],
        [tx('صافي النقد', 'Net cash'), $money($t['net_cash_fils']) . $bhd, tx('حركة النقد في الدرج، بدون أرصدة الافتتاح', 'Cash movement in the drawer, without opening balances')],
        [tx('فروق العدّ', 'Counting differences'), $money($t['difference_fils']) . $bhd, tx('عجز ', 'Shortages ') . $money($t['shortage_fils']) . ' · ' . tx('زيادة ', 'Surpluses ') . $money($t['surplus_fils'])],
        [tx('صافي المبيعات', 'Net sales'), $money($t['net_sales_fils']) . $bhd, tx('كل طرق الدفع بعد المرتجعات · ليس ربحًا', 'All payment methods after refunds · not profit')],
    ];
    if ($report['with_profit']) {
        $kpis[] = [tx(SALES_PROFIT_NAME[0], SALES_PROFIT_NAME[1]), $money($t['profit_fils']) . $bhd, tx('بدون الضريبة، بعد تكلفة الشراء', 'Without VAT, after purchase cost')];
    }
    $group_title = $filters['group'] === 'shift' ? tx('الورديات', 'Shifts') : tx('حسب ' . ['day' => 'اليوم', 'week' => 'الأسبوع', 'month' => 'الشهر'][$filters['group']], 'By ' . $filters['group']);
    [$columns, $rows, $foot] = register_report_table($report, $filters['group']);
    $tables = [['key' => 'main', 'title' => $group_title, 'wide' => true, 'columns' => $columns, 'rows' => $rows, 'foot' => $foot]];
    if ($filters['branch_id'] === null && count($branches) > 1) {
        [$columns, $rows, $foot] = register_report_branch_table($report);
        $tables[] = ['key' => 'branch', 'title' => tx('حسب الفرع', 'By branch'), 'wide' => false, 'columns' => $columns, 'rows' => $rows, 'foot' => $foot];
    }
    $details = null;
    if ($filters['group'] !== 'shift') {   // every shift behind the grouped rows
        [$columns, $rows, $foot] = register_report_table(register_report_build($shop_id, ['group' => 'shift'] + $filters, $report['with_profit']), 'shift');
        $details = ['key' => 'details', 'title' => tx('تفاصيل الورديات', 'Shift details'), 'wide' => true, 'columns' => $columns, 'rows' => $rows, 'foot' => $foot];
    }
    [$from, $to] = $report['days'];
    return ['key' => 'registers', 'file' => 'register-closing-report', 'title' => tx('تقرير إقفال الصناديق', 'Register closing report'),
        'scope' => report_document_branch_name($branches, $filters['branch_id']),
        'period' => register_report_period_text($filters), 'kpis' => $kpis, 'charts' => [], 'tables' => $tables, 'details' => $details,
        'notes' => register_report_notes($report)];
}
