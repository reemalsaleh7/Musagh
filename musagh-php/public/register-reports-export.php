<?php
/*
 * GET /register-reports-export.php?section=main|branch|shifts&group=&period=&from=&to=   (branch: the manager's scope)
 * One table of the register closing report as a CSV file for Excel (capability 'register_review'). Same filters, rows and
 * totals as register-reports.php (src/cash_register_reports.php). Gross profit only for accounts allowed to see purchase
 * costs. UTF-8 with BOM, column titles in the page language, text that Excel could run as a formula written as text.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/i18n.php';
require_once __DIR__ . '/../src/inventory_reports.php';
require_once __DIR__ . '/../src/cash_register_reports.php';

$manager = require_capability_page('register_review');
$section = is_string($_GET['section'] ?? null) ? $_GET['section'] : '';
if (!in_array($section, ['main', 'branch', 'shifts'], true) || !register_schema_ready()) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Unknown report section';
    exit;
}
$shop_id = (int) $manager['shop_id'];
$filters = register_report_filters($_GET, list_shop_branches($shop_id));
if ($section === 'shifts') {
    $filters['group'] = 'shift';
}
$report = register_report_build($shop_id, $filters, sales_profit_allowed($manager));
[$columns, $rows, $foot] = $section === 'branch' ? register_report_branch_table($report) : register_report_table($report, $filters['group']);
$text_columns = array_keys(array_filter($columns, fn ($c) => $c[1] === 'text'));
$safe = fn (array $row) => array_map(fn ($cell, $i) => in_array($i, $text_columns, true) ? csv_safe_text((string) $cell) : (string) $cell, $row, array_keys($row));
$body = array_map($safe, $rows);
$body[] = $safe($foot);

[$from, $to] = $report['days'];
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="musagh-registers-' . ($section === 'main' ? $filters['group'] : $section) . '-' . $from . '_' . $to . '.csv"');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
echo write_csv(array_column($columns, 0), $body);
