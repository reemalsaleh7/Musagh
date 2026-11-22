<?php
/*
 * GET /reports-export.php?section=branch|karat|type|age|oldest&branch=&karat=&type=&status=
 * Downloads one inventory report section as a CSV file for Excel (manager only, capability 'reports').
 *
 * - Same filters, numbers and permissions as reports.php (src/inventory_reports.php).
 * - UTF-8 with a byte order mark so Excel shows Arabic correctly; comma separated; numbers with a
 *   dot as the decimal point (BHD with 3 decimals, grams with 3 decimals).
 * - Column titles in the page language (musagh_lang cookie).
 * - The purchase cost column is only included with the 'view_cost' capability.
 * - Text that Excel could run as a formula (=, +, -, @) is written as text (csv_safe_text).
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/i18n.php';
require_once __DIR__ . '/../src/views/inventory_report_views.php';
require_once __DIR__ . '/../src/inventory_reports.php';

$account = require_capability_page('reports');
$shop_id = (int) $account['shop_id'];
$can_view_cost = account_can($account, 'view_cost');

$section = is_string($_GET['section'] ?? null) ? $_GET['section'] : '';
require_once __DIR__ . '/../src/subscription_billing.php';
if ($section === 'branch' && !plan_module_enabled((int) $account['shop_id'], 'branch_comparison')) {
    http_response_code(403);   // Branch comparison is not in this shop's plan
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Branch comparison is not included in the current plan';
    exit;
}
if (!in_array($section, REPORT_SECTIONS, true)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Unknown report section';
    exit;
}

$choices = get_report_choices($shop_id);
$filters = read_report_filters($_GET, $choices);
$report = build_inventory_reports($shop_id, $filters, $choices);
$unsold_only = $report['unsold_only'];

/** Header for the shared total columns. */
function total_columns(bool $can_view_cost, bool $unsold_only): array
{
    $columns = [label_text(REPORT_COLUMNS['items']), label_text(REPORT_COLUMNS['weight']), label_text(REPORT_COLUMNS['share']) . ' %'];
    if ($can_view_cost) {
        $columns[] = label_text(REPORT_COLUMNS['cost']);
    }
    if ($unsold_only) {
        $columns[] = label_text(REPORT_COLUMNS['value']);
    }
    return $columns;
}

function total_values(array $totals, int $whole_weight, bool $can_view_cost, bool $unsold_only): array
{
    $values = [(string) $totals['count'], format_mg_as_grams($totals['weight_mg']), share_text($totals['weight_mg'], $whole_weight)];
    if ($can_view_cost) {
        $values[] = format_fils_as_bhd($totals['cost_fils']);
    }
    if ($unsold_only) {
        $values[] = $totals['gold_value_fils'] === null ? '' : format_fils_as_bhd($totals['gold_value_fils']);
    }
    return $values;
}

$statuses = report_statuses($filters);
$whole = $report['summary']['weight_mg'];
$rows = [];

if ($section === 'branch') {
    $header = array_merge([label_text(REPORT_COLUMNS['branch'])], total_columns($can_view_cost, $unsold_only),
        array_map(fn ($status) => label_text(REPORT_STATUS_LABELS[$status]), $statuses));
    foreach ($report['by_branch'] as $totals) {
        $rows[] = array_merge([csv_safe_text(tx($totals['branch']['name_ar'], $totals['branch']['name_en']))],
            total_values($totals, $whole, $can_view_cost, $unsold_only),
            array_map(fn ($status) => (string) $totals['status_' . $status], $statuses));
    }
    $rows[] = array_merge([tx('الإجمالي', 'Total')], total_values($report['summary'], $whole, $can_view_cost, $unsold_only),
        array_map(fn ($status) => (string) $report['summary']['status_' . $status], $statuses));
} elseif ($section === 'karat') {
    $header = array_merge([label_text(REPORT_COLUMNS['karat'])], total_columns($can_view_cost, $unsold_only));
    foreach ($report['by_karat'] as $karat => $totals) {
        $rows[] = array_merge([$karat . 'K'], total_values($totals, $whole, $can_view_cost, $unsold_only));
    }
} elseif ($section === 'type') {
    $header = array_merge([label_text(REPORT_COLUMNS['type'])], total_columns($can_view_cost, $unsold_only));
    foreach ($report['by_type'] as $key => $totals) {
        [$name_ar, $name_en] = get_item_type_names($choices['types'], (string) $key);
        $rows[] = array_merge([csv_safe_text(tx($name_ar, $name_en))], total_values($totals, $whole, $can_view_cost, $unsold_only));
    }
} elseif ($section === 'age') {
    $header = array_merge([label_text(REPORT_COLUMNS['age'])], total_columns($can_view_cost, $unsold_only));
    $unsold_weight = array_sum(array_column($report['by_age'], 'weight_mg'));
    foreach ($report['by_age'] as $band => $totals) {
        $rows[] = array_merge([label_text(AGE_BAND_LABELS[$band])], total_values($totals, $unsold_weight, $can_view_cost, $unsold_only));
    }
} else {
    $header = array_map(fn ($key) => label_text(REPORT_COLUMNS[$key]),
        ['code', 'type', 'description', 'karat', 'weight', 'branch', 'status', 'registered', 'age_days']);
    if ($can_view_cost) {
        $header[] = label_text(REPORT_COLUMNS['cost']);
    }
    $status_names = get_translations();
    foreach ($report['oldest'] as $item) {
        [$type_ar, $type_en] = get_item_type_names($choices['types'], $item['item_type']);
        $status = $status_names['status.' . $item['status']] ?? [$item['status'], $item['status']];
        $row = [
            csv_safe_text($item['code']),
            csv_safe_text(tx($type_ar, $type_en)),
            csv_safe_text(tx($item['description_ar'] !== '' ? $item['description_ar'] : $item['description_en'],
                             $item['description_en'] !== '' ? $item['description_en'] : $item['description_ar'])),
            $item['karat'] . 'K',
            format_mg_as_grams((int) $item['weight_mg']),
            csv_safe_text(tx($item['branch_name_ar'], $item['branch_name_en'])),
            tx($status[0], $status[1]),
            substr($item['created_at'], 0, 10),
            (string) (int) $item['age_days'],
        ];
        if ($can_view_cost) {
            $row[] = format_fils_as_bhd((int) $item['cost_fils']);
        }
        $rows[] = $row;
    }
}

$file_name = 'musagh-inventory-' . $section . '-' . date('Y-m-d') . '.csv';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $file_name . '"');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
echo write_csv($header, $rows);
