<?php
/*
 * Sidebar navigation for each role (same items and order as the original app),
 * plus the "active branch" a manager is working on.
 */

require_once __DIR__ . '/permissions.php';

/** Returns the menu items this account may see: [path, translation key, icon name]. */
function get_navigation_items(array $account): array
{
    if ($account['role'] === 'admin') {
        return [
            ['/admin.php',          'nav.overview', 'layout-dashboard'],
            ['/admin-shops.php',    'nav.shops',    'store'],
            ['/admin-renewals.php', 'nav.renewals', 'refresh-ccw'],
            ['/admin-plans.php',    'nav.plans',    'credit-card'],
            ['/admin-billing-settings.php', 'nav.billingSettings', 'settings'],
            ['/admin-support.php',  'nav.support',  'life-buoy'],   // The administrator's view of all shops' tickets
            ['/account.php',        'nav.account',  'circle-user'],
        ];
    }

    if ($account['role'] === 'manager') {
        // Pages of a module the shop's plan switches off are not offered (the server refuses them anyway)
        $plan_controlled = ['/reports.php' => 'reports', '/sales-reports.php' => 'reports', '/insights.php' => 'insights', '/transfers.php' => 'transfer'];
        return array_values(array_filter([
            ['/overview.php',     'nav.overview',         'layout-dashboard'],
            // No "Sales & Pricing": a manager sells by signing in to a branch account (permissions.php)
            ['/inventory.php',    'nav.inventory',        'package'],
            ['/gold-prices.php',  'nav.goldPrices',       'trending-up'],
            ['/transfers.php',    'nav.transfers',        'arrow-left-right'],
            ['/sales-reports.php', 'nav.invoices',        'receipt-text'],   // Sales & invoices: filters, totals, every invoice
            ['/approvals.php',    'nav.returnsApprovals', 'undo-2'],   // returns.php stays the branch page
            ['/register-review.php', 'nav.registerReview', 'wallet'],  // Branch registers (src/cash_register_review.php)
            ['/branches.php',     'nav.branches',         'building-2'],
            ['/insights.php',     'nav.insights',         'sparkles'],
            ['/reports.php',      'nav.reports',          'chart-column'],
            ['/activity.php',     'nav.activity',         'history'],
            ['/support.php',      'nav.support',          'life-buoy'],
            ['/subscription.php', 'nav.subscription',     'credit-card'],
            ['/settings.php',     'nav.settings',         'settings'],
            ['/account.php',      'nav.account',          'circle-user'],
        ], fn ($item) => (!isset($plan_controlled[$item[0]]) || account_can($account, $plan_controlled[$item[0]]))
            && ($item[0] !== '/register-review.php' || (register_navigation_ready() && account_can($account, 'register_review')))));
    }

    // Branch account: items depend on its permissions
    $items = [];
    if (account_can($account, 'sell')) {
        $items[] = ['/sales.php', 'nav.sales', 'scan-barcode'];
    }
    // Cash register of the branch (src/cash_register.php): only once migration 015 is applied
    require_once __DIR__ . '/cash_register.php';
    if (account_can($account, 'sell') && register_schema_ready()) {
        $items[] = ['/register.php', 'nav.register', 'wallet'];
    }
    $items[] = ['/inventory.php', 'nav.inventory', 'package'];
    if (account_can($account, 'view_gold_prices')) {
        $items[] = ['/gold-prices.php', 'nav.goldPrices', 'trending-up'];
    }
    if (account_can($account, 'transfer')) {
        $items[] = ['/transfers.php', 'nav.transfers', 'arrow-left-right'];
    }
    $items[] = ['/invoices.php', 'nav.invoices', 'receipt-text'];
    if (account_can($account, 'sell')) {
        $items[] = ['/returns.php', 'nav.returns', 'undo-2'];
    }
    if (account_can($account, 'use_support')) {
        $items[] = ['/support.php', 'nav.support', 'life-buoy'];
    }
    return $items;
}

/** The branches an account works with (all shop branches for a manager, its own for a branch). */
function list_account_branches(array $account): array
{
    $branch_ids = get_allowed_branch_ids($account);
    if ($branch_ids === []) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($branch_ids), '?'));
    $statement = get_database_connection()->prepare(
        "SELECT id, name_ar, name_en, is_active FROM branches WHERE id IN ({$placeholders}) ORDER BY created_at, id"
    );
    $statement->execute($branch_ids);
    return $statement->fetchAll();
}

/**
 * The branch the account is acting on: fixed for a branch account; for a manager, the one
 * chosen in the top bar (stored in the session), or the first branch.
 */
function get_active_branch(array $account, array $branches): ?array
{
    if ($branches === []) {
        return null;
    }
    $chosen_id = (int) ($_SESSION['active_branch_id'] ?? 0);
    foreach ($branches as $branch) {
        if ((int) $branch['id'] === $chosen_id) {
            return $branch;
        }
    }
    return $branches[0];
}

/** Shop name for the top bar (null for the platform administrator). */
function get_account_shop(array $account): ?array
{
    if ($account['shop_id'] === null) {
        return null;
    }
    $statement = get_database_connection()->prepare('SELECT id, name_ar, name_en FROM shops WHERE id = :id');
    $statement->execute(['id' => $account['shop_id']]);
    $row = $statement->fetch();
    return $row === false ? null : $row;
}

/** The register pages exist once migration 015 is applied (src/cash_register.php). */
function register_navigation_ready(): bool
{
    require_once __DIR__ . '/cash_register.php';
    return register_schema_ready();
}
