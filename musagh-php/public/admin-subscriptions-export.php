<?php
/*
 * Platform administrator: CSV export of the Subscriptions overview, with the SAME filters and sort as the page
 * (GET q, plan, status, payment, expiry, sort, direction). UTF-8 with BOM so Excel shows Arabic correctly.
 * Money columns are BHD with 3 decimals; "unknown" for older periods without a recorded price.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/subscription_billing.php';

require_capability_page('admin');
require_billing_schema(false);
$plans = array_column(list_plans(), 'code');
$pick = fn (string $name, array $allowed) => in_array($_GET[$name] ?? '', $allowed, true) ? $_GET[$name] : '';
$filters = [
    'search' => mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 60), 'plan' => $pick('plan', $plans),
    'status' => $pick('status', ['active', 'valid', 'expiring', 'upcoming', 'expired', 'none', 'suspended', 'scheduled']),
    'payment' => $pick('payment', array_merge(PAYMENT_STATUSES, ['outstanding'])), 'expiry' => $pick('expiry', ['7', '30', '90', 'expired']),
    'sort' => (string) ($_GET['sort'] ?? 'covered_until'), 'direction' => ($_GET['direction'] ?? 'asc') === 'desc' ? 'desc' : 'asc', 'page' => 1,
];
$overview = subscription_overview($filters, get_today(), PHP_INT_MAX);

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="subscriptions-' . get_today() . '.csv"');
header('Cache-Control: no-store');
$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");
fputcsv($out, ['Shop (Arabic)', 'Shop (English)', 'CR number', 'Plan', 'Billing cycle', 'Agreed price (BHD)', 'Current period start',
    'Current period end', 'Covered until', 'Remaining days', 'Subscription status', 'Payment status', 'Balance (BHD)', 'Access']);
/** Cells starting with = + - @ are prefixed so spreadsheet programs never run them as formulas. */
$safe = fn ($value) => is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
foreach ($overview['rows'] as $row) {
    fputcsv($out, array_map($safe, [$row['name_ar'], $row['name_en'], $row['cr_number'], $row['plan_name_en'] ?? $row['plan'] ?? '',
        $row['billing_cycle'] ?? ($row['plan'] === null ? '' : 'unknown'),
        $row['agreed_price_fils'] === null ? ($row['plan'] === null ? '' : 'unknown') : format_fils_as_bhd($row['agreed_price_fils']),
        $row['period_start'] ?? '', $row['period_end'] ?? '', $row['covered_until'] ?? '', $row['remaining_days'] ?? '',
        $row['status'], $row['payment_status'], format_fils_as_bhd($row['balance_fils']), $row['access']['state']]));
}
fclose($out);
