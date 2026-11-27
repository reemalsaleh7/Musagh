<?php
/*
 * Server-side permissions (NFR02).
 *
 * Every page and API endpoint must check permissions here. Hiding a button in the browser
 * is only a convenience; the server is what actually blocks the action.
 *
 * Capabilities:
 *   sell, register_inventory, transfer, print_invoices, use_support   (branch permissions)
 *     "sell" (scanning, cart, checkout, returns at the counter, customer display) belongs to BRANCH accounts only:
 *     a manager who wants to sell signs in to the branch account; managers keep inventory, prices, invoices,
 *     reports and approvals. Platform administrators never sell.
 *   view_inventory, view_invoices, view_gold_prices                  (all shop accounts)
 *   approve, manage_branches, settings, insights, activity, subscription,
 *   view_cost, overview, reports                                     (manager only)
 *   admin                                                            (platform administrator)
 */

require_once __DIR__ . '/session.php';
require_once __DIR__ . '/json_response.php';

const MANAGER_ONLY_CAPABILITIES = [
    'approve', 'manage_branches', 'settings', 'insights', 'activity',
    'subscription', 'view_cost', 'overview', 'reports', 'register_review',
];

/** Capabilities a plan can switch off (see PLAN_MODULE_CAPABILITIES in subscription_billing.php). */
const PLAN_CONTROLLED_CAPABILITIES = ['reports', 'insights', 'transfer'];

const BRANCH_PERMISSION_COLUMNS = [
    'sell'               => 'can_sell',
    'register_inventory' => 'can_register_inventory',
    'transfer'           => 'can_transfer',
    'print_invoices'     => 'can_print_invoices',
    'use_support'        => 'can_use_support',
];

function account_can(?array $account, string $capability): bool
{
    if ($account === null || $account['status'] !== 'active') {
        return false;
    }

    if ($account['role'] === 'admin') {
        return $capability === 'admin' || $capability === 'use_support';
    }

    if ($account['role'] === 'manager') {
        $allowed = $capability !== 'admin' && $capability !== 'sell';   // Selling is done from a branch account
    } elseif ($capability === 'view_inventory' || $capability === 'view_invoices' || $capability === 'view_gold_prices') {
        $allowed = true;   // Branch account
    } else {
        $column = BRANCH_PERMISSION_COLUMNS[$capability] ?? null;
        $allowed = $column !== null && (bool) $account[$column];
    }
    // A module switched off by the shop's current plan (subscription_billing.php, PLAN_MODULES) is refused on the server
    if ($allowed && in_array($capability, PLAN_CONTROLLED_CAPABILITIES, true)) {
        require_once __DIR__ . '/subscription_billing.php';
        return plan_module_enabled((int) $account['shop_id'], PLAN_MODULE_CAPABILITIES[$capability]);
    }
    return $allowed;
}

/** IDs of the branches this account may act on. */
function get_allowed_branch_ids(array $account): array
{
    if ($account['role'] === 'branch') {
        return [(int) $account['branch_id']];
    }

    if ($account['role'] === 'manager') {
        $statement = get_database_connection()->prepare('SELECT id FROM branches WHERE shop_id = :shop_id');
        $statement->execute(['shop_id' => $account['shop_id']]);
        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    return [];   // Platform administrators do not act on branch records
}

function account_can_act_on_branch(array $account, int $branch_id): bool
{
    return in_array($branch_id, get_allowed_branch_ids($account), true);
}

/* ---------- Guards for API endpoints (respond with JSON) ---------- */

function require_signed_in_api(): array
{
    start_secure_session();
    $account = get_signed_in_account();
    if ($account === null) {
        send_json(['error' => 'SESSION_EXPIRED'], 401);
    }
    // Subscription inactive (policy "restrict"): only the subscription pages and sign-out work (subscription_access.php)
    require_once __DIR__ . '/subscription_access.php';
    enforce_subscription_access($account, true);
    return $account;
}

function require_capability_api(string $capability): array
{
    $account = require_signed_in_api();
    if (!account_can($account, $capability)) {
        send_json(['error' => 'FORBIDDEN'], 403);
    }
    return $account;
}

/* ---------- Guards for pages (redirect) ---------- */

function require_signed_in_page(): array
{
    start_secure_session();
    $account = get_signed_in_account();
    if ($account === null) {
        header('Location: /index.php');
        exit;
    }
    require_once __DIR__ . '/subscription_access.php';
    enforce_subscription_access($account, false);
    return $account;
}

function require_capability_page(string $capability): array
{
    $account = require_signed_in_page();
    if (!account_can($account, $capability)) {
        http_response_code(403);
        require __DIR__ . '/../public/no-access.php';
        exit;
    }
    if ($account['role'] === 'manager') {
        // The top bar's branch choice applies to the manager pages with branch data (src/branch_scope.php)
        require_once __DIR__ . '/branch_scope.php';
        apply_manager_branch_scope($account);
    }
    return $account;
}

/** First page after sign-in for each role (same as the original app). */
function get_home_path(array $account): string
{
    if ($account['role'] === 'admin') {
        return '/admin.php';
    }
    if ($account['role'] === 'manager') {
        return '/overview.php';
    }
    return account_can($account, 'sell') ? '/sales.php' : '/inventory.php';
}

/** Account details that are safe to send to the browser (never the password hash). */
function get_public_account_details(array $account): array
{
    $capabilities = [
        'sell', 'register_inventory', 'transfer', 'print_invoices', 'use_support',
        'view_inventory', 'view_invoices', 'view_gold_prices', 'approve', 'manage_branches', 'settings',
        'insights', 'activity', 'subscription', 'view_cost', 'overview', 'admin',
        'reports',
    ];

    return [
        'id'              => (int) $account['id'],
        'role'            => $account['role'],
        'shop_id'         => $account['shop_id'] === null ? null : (int) $account['shop_id'],
        'branch_id'       => $account['branch_id'] === null ? null : (int) $account['branch_id'],
        'display_name_ar' => $account['display_name_ar'],
        'display_name_en' => $account['display_name_en'],
        'email'           => $account['email'],
        'capabilities'    => array_values(array_filter($capabilities, fn ($c) => account_can($account, $c))),
        'home_path'       => get_home_path($account),
    ];
}
