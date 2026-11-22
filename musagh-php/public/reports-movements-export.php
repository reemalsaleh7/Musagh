<?php
/*
 * GET /reports-movements-export.php?section=movements|events|timeline|branch|karat|type|items&period=&from=&to=&branch=&karat=&type=
 * Downloads one section of the inventory movements report as a CSV file for Excel
 * (manager only, capability 'reports').
 *
 * - Same period, filters and numbers as reports-movements.php.
 *   movements: totals per movement kind; events: every recorded movement; the other sections: registrations.
 * - UTF-8 with a byte order mark (Arabic shows correctly in Excel), comma separated, CRLF lines,
 *   column titles in the page language, cost only with 'view_cost', and text that Excel could
 *   run as a formula written as text (csv_safe_text).
 * - The file name carries the period, e.g. musagh-registrations-branch-2026-11-01_2026-11-17.csv
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/i18n.php';
require_once __DIR__ . '/../src/views/inventory_report_views.php';
require_once __DIR__ . '/../src/views/movement_report_views.php';
require_once __DIR__ . '/../src/inventory_movements.php';

const MOVEMENT_SECTIONS = ['movements', 'events', 'timeline', 'branch', 'karat', 'type', 'items'];

$account = require_capability_page('reports');
$shop_id = (int) $account['shop_id'];
$can_view_cost = account_can($account, 'view_cost');

$section = is_string($_GET['section'] ?? null) ? $_GET['section'] : '';
if (!in_array($section, MOVEMENT_SECTIONS, true)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Unknown report section';
    exit;
}

$choices = get_report_choices($shop_id);
$filters = read_movement_filters($_GET, $choices);
$period = $filters['period'];

$items_label = tx('قطع مسجّلة', 'Items registered');
$total_header = [$items_label, label_text(REPORT_COLUMNS['weight']), label_text(REPORT_COLUMNS['share']) . ' %'];
if ($can_view_cost) {
    $total_header[] = label_text(REPORT_COLUMNS['cost']);
}

function registration_values(array $totals, int $whole_weight, bool $can_view_cost): array
{
    $values = [(string) $totals['count'], format_mg_as_grams($totals['weight_mg']), share_text($totals['weight_mg'], $whole_weight)];
    if ($can_view_cost) {
        $values[] = format_fils_as_bhd($totals['cost_fils']);
    }
    return $values;
}

$rows = [];
$kind_name = fn (string $kind) => tx(MOVEMENT_KIND_LABELS[$kind][0][0], MOVEMENT_KIND_LABELS[$kind][0][1]);
if ($section === 'movements') {
    $header = [tx('الحركة', 'Movement'), tx('العدد', 'Count'), label_text(REPORT_COLUMNS['weight']),
               tx('أُعيدت للمخزون', 'Back in stock'), tx('للفحص', 'To inspection')];
    $movements = build_movement_report($shop_id, $filters, $choices);
    foreach (MOVEMENT_KINDS as $kind) {
        $totals = $movements['totals'][$kind];
        $rows[] = [$kind_name($kind), (string) $totals['count'], format_mg_as_grams($totals['weight_mg']),
                   $kind === 'refunded' ? (string) $totals['restocked'] : '', $kind === 'refunded' ? (string) $totals['inspection'] : ''];
    }
} elseif ($section === 'events') {
    $header = [tx('الوقت (البحرين)', 'Time (Bahrain)'), tx('الحركة', 'Movement'), label_text(REPORT_COLUMNS['code']),
               label_text(REPORT_COLUMNS['branch']), label_text(REPORT_COLUMNS['type']), label_text(REPORT_COLUMNS['karat']),
               label_text(REPORT_COLUMNS['weight']), tx('بعد الاسترداد', 'After refund')];
    foreach (list_movement_events($shop_id, $filters) as $event) {
        [$type_ar, $type_en] = get_item_type_names($choices['types'], $event['item_type']);
        $after = $event['restocked'] === null ? '' : ($event['restocked'] ? tx('أُعيدت للمخزون', 'Back in stock') : tx('للفحص', 'To inspection'));
        $rows[] = [$event['moved_at'], $kind_name($event['kind']), csv_safe_text($event['code']),
                   csv_safe_text(tx($event['branch_name_ar'], $event['branch_name_en'])), csv_safe_text(tx($type_ar, $type_en)),
                   $event['karat'] . 'K', format_mg_as_grams((int) $event['weight_mg']), $after];
    }
} elseif ($section === 'items') {
    $header = [label_text(REPORT_COLUMNS['code']), tx('وقت التسجيل (البحرين)', 'Registered (Bahrain time)'), label_text(REPORT_COLUMNS['branch']),
               label_text(REPORT_COLUMNS['type']), label_text(REPORT_COLUMNS['description']), label_text(REPORT_COLUMNS['karat']),
               label_text(REPORT_COLUMNS['weight']), label_text(REPORT_COLUMNS['status']),
               tx('عُدّلت بعد التسجيل', 'Edited after registration'), tx('نُقلت بين الفروع', 'Moved between branches')];
    if ($can_view_cost) {
        $header[] = label_text(REPORT_COLUMNS['cost']);
    }
    $status_names = get_translations();
    $yes_no = fn (bool $value) => $value ? tx('نعم', 'Yes') : tx('لا', 'No');
    foreach (list_registered_items($shop_id, $filters) as $item) {
        [$type_ar, $type_en] = get_item_type_names($choices['types'], $item['item_type']);
        $status = $status_names['status.' . $item['status']] ?? [$item['status'], $item['status']];
        $row = [
            csv_safe_text($item['code']), $item['registered_at'], csv_safe_text(tx($item['branch_name_ar'], $item['branch_name_en'])),
            csv_safe_text(tx($type_ar, $type_en)),
            csv_safe_text(tx($item['description_ar'] !== '' ? $item['description_ar'] : $item['description_en'],
                             $item['description_en'] !== '' ? $item['description_en'] : $item['description_ar'])),
            $item['karat'] . 'K', format_mg_as_grams((int) $item['weight_mg']), tx($status[0], $status[1]),
            $yes_no((bool) $item['edited']), $yes_no((bool) $item['moved']),
        ];
        if ($can_view_cost) {
            $row[] = format_fils_as_bhd((int) $item['cost_fils']);
        }
        $rows[] = $row;
    }
} else {
    $report = build_registration_report($shop_id, $filters, $choices);
    $whole = $report['summary']['weight_mg'];
    if ($section === 'timeline') {
        $header = array_merge([$period['granularity'] === 'day' ? tx('التاريخ', 'Date') : tx('الشهر', 'Month')], $total_header);
        foreach ($report['timeline'] as $bucket => $totals) {
            $rows[] = array_merge([bucket_label((string) $bucket)], registration_values($totals, $whole, $can_view_cost));
        }
    } elseif ($section === 'branch') {
        $header = array_merge([label_text(REPORT_COLUMNS['branch'])], $total_header);
        foreach ($report['by_branch'] as $totals) {
            $rows[] = array_merge([csv_safe_text(tx($totals['branch']['name_ar'], $totals['branch']['name_en']))],
                registration_values($totals, $whole, $can_view_cost));
        }
    } elseif ($section === 'karat') {
        $header = array_merge([label_text(REPORT_COLUMNS['karat'])], $total_header);
        foreach ($report['by_karat'] as $karat => $totals) {
            $rows[] = array_merge([$karat . 'K'], registration_values($totals, $whole, $can_view_cost));
        }
    } else {
        $header = array_merge([label_text(REPORT_COLUMNS['type'])], $total_header);
        foreach ($report['by_type'] as $key => $totals) {
            [$name_ar, $name_en] = get_item_type_names($choices['types'], (string) $key);
            $rows[] = array_merge([csv_safe_text(tx($name_ar, $name_en))], registration_values($totals, $whole, $can_view_cost));
        }
    }
    $rows[] = array_merge([tx('الإجمالي', 'Total')], registration_values($report['summary'], $whole, $can_view_cost));
}

$file_prefix = in_array($section, ['movements', 'events'], true) ? 'musagh-movements-' : 'musagh-registrations-';
$file_name = $file_prefix . $section . '-' . $period['first_day'] . '_' . $period['last_day'] . '.csv';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $file_name . '"');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
echo write_csv($header, $rows);
