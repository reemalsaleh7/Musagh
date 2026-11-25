<?php
/*
 * GET /sales-reports-export.php?section=invoices|vat|branch|timeline|profit&period=&from=&to=&branch=&payment=&seller=&q=
 * The 'profit' section (gross sales profit, src/sales_profit.php) only for accounts allowed to see purchase costs.
 * One section of the sales report as a CSV file for Excel (manager only, capability 'reports').
 * Same filters and numbers as sales-reports.php. UTF-8 with BOM, comma separated, column titles in the
 * page language, text that Excel could run as a formula written as text (csv_safe_text).
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/i18n.php';
require_once __DIR__ . '/../src/inventory_reports.php';
require_once __DIR__ . '/../src/sales_reports.php';
require_once __DIR__ . '/../src/sales_profit.php';

const SALES_SECTIONS = ['invoices', 'vat', 'branch', 'timeline', 'profit'];

$account = require_capability_page('reports');
$shop_id = (int) $account['shop_id'];
$section = is_string($_GET['section'] ?? null) ? $_GET['section'] : '';
require_once __DIR__ . '/../src/subscription_billing.php';
if ($section === 'branch' && !plan_module_enabled((int) $account['shop_id'], 'branch_comparison')) {
    http_response_code(403);   // Branch comparison is not in this shop's plan
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Branch comparison is not included in the current plan';
    exit;
}
if ($section === 'profit' && !sales_profit_allowed($account)) {
    http_response_code(403);   // Profit uses purchase costs: the shop manager only (checked on the server)
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not allowed';
    exit;
}
if (!in_array($section, SALES_SECTIONS, true)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Unknown report section';
    exit;
}

$branches = list_shop_branches($shop_id);
$filters = read_sales_filters($_GET, $branches, list_shop_sellers($shop_id));
$money = fn (int $fils) => format_fils_as_bhd($fils);
$payment = function (string $method): string {
    $label = get_translations()['pay.' . $method] ?? [$method, $method];
    return tx($label[0], $label[1]);
};
$rows = [];

if ($section === 'invoices') {
    $header = [tx('رقم الفاتورة', 'Invoice no.'), tx('التاريخ والوقت (البحرين)', 'Date and time (Bahrain)'), tx('الفرع', 'Branch'), tx('البائع', 'Seller'),
               tx('طريقة الدفع', 'Payment method'), tx('القطع', 'Items'), tx('قبل الخصم (د.ب)', 'Before discount (BHD)'), tx('الخصم (د.ب)', 'Discount (BHD)'),
               tx('الضريبة (د.ب)', 'VAT (BHD)'), tx('الإجمالي (د.ب)', 'Total (BHD)'), tx('فيها استرداد', 'Has a refund')];
    foreach (list_sales_invoices($shop_id, $filters, null)['invoices'] as $invoice) {
        $rows[] = [csv_safe_text($invoice['invoice_no']), $invoice['sold_at'], csv_safe_text(tx($invoice['branch_name_ar'], $invoice['branch_name_en'])),
                   csv_safe_text(tx($invoice['seller_name_ar'], $invoice['seller_name_en'])), $payment($invoice['payment_method']), (string) (int) $invoice['lines'],
                   $money((int) $invoice['subtotal_fils']), $money((int) $invoice['discount_fils']), $money((int) $invoice['vat_fils']),
                   $money((int) $invoice['total_fils']), (int) $invoice['refunded_lines'] > 0 ? tx('نعم', 'Yes') : tx('لا', 'No')];
    }
} elseif ($section === 'profit') {
    $profit = build_sales_profit($shop_id, $filters);
    $header = [tx('البند', 'Item'), tx('القطع', 'Items'), tx('الإيراد بدون الضريبة (د.ب)', 'Revenue without VAT (BHD)'),
               tx('تكلفة الشراء (د.ب)', 'Purchase cost (BHD)'), tx('الربح (د.ب)', 'Profit (BHD)'), tx('هامش الربح %', 'Margin %')];
    $rows[] = [tx('مبيعات الفترة', 'Sales in the period'), (string) $profit['sales']['lines'], $money($profit['sales']['revenue_fils']),
               $money($profit['sales']['cost_fils']), $money($profit['sales']['profit_fils']), ''];
    $rows[] = [tx('عكس المرتجعات المكتملة في الفترة', 'Refunds completed in the period (reversed)'), (string) $profit['refunds']['lines'],
               $money(-$profit['refunds']['revenue_fils']), $money(-$profit['refunds']['cost_fils']), $money(-$profit['refunds']['profit_fils']), ''];
    $rows[] = [tx(SALES_PROFIT_NAME[0], SALES_PROFIT_NAME[1]), '', $money($profit['net']['revenue_fils']), $money($profit['net']['cost_fils']),
               $money($profit['net']['profit_fils']), format_profit_margin($profit['net']['margin_bp'])];
    $rows[] = [tx('سطور مستبعدة (بلا تكلفة موثوقة)', 'Excluded lines (no reliable cost)'), (string) $profit['excluded']['total_lines'],
               '', '', '', ''];
    $rows[] = [tx(SALES_PROFIT_EXCLUDES[0], SALES_PROFIT_EXCLUDES[1]), '', '', '', '', ''];
} else {
    $report = build_sales_report($shop_id, $filters, $branches);
    if ($section === 'vat') {
        $header = [tx('ضريبة مطبقة', 'VAT applied'), tx('النسبة %', 'Rate %'), tx('تُحسب على', 'Charged on'), tx('الفواتير', 'Invoices'),
                   tx('الخاضع للضريبة (د.ب)', 'Taxable (BHD)'), tx('الضريبة (د.ب)', 'VAT (BHD)')];
        foreach ($report['vat'] as $row) {
            $rows[] = [$row['tax_enabled'] ? tx('نعم', 'Yes') : tx('لا', 'No'), format_bp_as_percent((int) $row['tax_rate_bp']),
                       $row['tax_base'] === 'full' ? tx('كامل السعر', 'Full price') : tx('المصنعية والرسوم', 'Making charges and fees'),
                       (string) $row['invoices'], $money($row['taxable_fils']), $money($row['vat_fils'])];
        }
        $rows[] = [tx('الإجمالي', 'Total'), '', '', (string) $report['summary']['invoices'], $money(array_sum(array_column($report['vat'], 'taxable_fils'))),
                   $money($report['summary']['vat_fils'])];
    } elseif ($section === 'branch') {
        $header = [tx('الفرع', 'Branch'), tx('الفواتير', 'Invoices'), tx('الإجمالي (د.ب)', 'Total (BHD)'), tx('الضريبة (د.ب)', 'VAT (BHD)'), tx('الخصومات (د.ب)', 'Discounts (BHD)')];
        foreach ($report['by_branch'] as $row) {
            $rows[] = [csv_safe_text(tx($row['branch']['name_ar'], $row['branch']['name_en'])), (string) $row['invoices'], $money($row['total_fils']),
                       $money($row['vat_fils']), $money($row['discount_fils'])];
        }
        $rows[] = [tx('الإجمالي', 'Total'), (string) $report['summary']['invoices'], $money($report['summary']['total_fils']),
                   $money($report['summary']['vat_fils']), $money($report['summary']['discount_fils'])];
    } else {
        $header = [$filters['period']['granularity'] === 'day' ? tx('التاريخ', 'Date') : tx('الشهر', 'Month'), tx('الفواتير', 'Invoices'),
                   tx('الإجمالي (د.ب)', 'Total (BHD)'), tx('الضريبة (د.ب)', 'VAT (BHD)')];
        foreach ($report['timeline'] as $bucket => $row) {
            $rows[] = [(string) $bucket, (string) $row['invoices'], $money($row['total_fils']), $money($row['vat_fils'])];
        }
    }
}

$period = $filters['period'];
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="musagh-sales-' . $section . '-' . $period['first_day'] . '_' . $period['last_day'] . '.csv"');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
echo write_csv($header, $rows);
