<?php
/*
 * One rule for every page and API of a shop account (called from require_signed_in_page / require_signed_in_api).
 *
 *   suspended / cancelled shop   accounts cannot sign in at all (unchanged, see account_may_sign_in()).
 *   access state "restricted"    (only when the administrator set the policy to "restrict", see shop_access_state())
 *       manager   may open ONLY: the subscription page, its invoices/receipts, the account page and sign out.
 *                 Every other page goes to the subscription page; every other API answers 403 SUBSCRIPTION_INACTIVE.
 *       branch    every page shows the "subscription inactive" page; every API answers 403 SUBSCRIPTION_INACTIVE.
 *   "grace" or policy not enforced: everything works; the pages show a warning.
 *
 * Nothing is deleted: renewing (and paying) gives the shop its full access back with all its data.
 */

require_once __DIR__ . '/subscription_billing.php';

const RESTRICTED_MANAGER_PATHS = ['/subscription.php', '/subscription-document.php', '/account.php', '/api/logout.php', '/api/me.php',
                                  '/api/subscription/notices-read.php', '/api/set-language.php'];
const RESTRICTED_ALL_PATHS = ['/api/logout.php', '/api/me.php', '/api/set-language.php', '/subscription-inactive.php'];

/** The access state of the signed-in account's shop for this request (null for the platform administrator). */
function current_shop_access(array $account): ?array
{
    static $cache = [];
    if ($account['role'] === 'admin' || empty($account['shop_id']) || !billing_schema_ready()) {
        return null;   // Admin, or the billing migration not applied yet: no subscription rule (earlier behaviour)
    }
    $shop_id = (int) $account['shop_id'];
    if (!isset($cache[$shop_id])) {
        $database = get_database_connection();
        $statement = $database->prepare('SELECT * FROM shops WHERE id = :id');
        $statement->execute(['id' => $shop_id]);
        $shop = $statement->fetch();
        $cache[$shop_id] = $shop === false ? null : shop_access_state($database, $shop, get_today());
    }
    return $cache[$shop_id];
}

function enforce_subscription_access(array $account, bool $is_api): void
{
    $access = current_shop_access($account);
    if ($access === null || $access['state'] !== 'restricted' || !$access['enforced']) {
        return;
    }
    $path = (string) parse_url($_SERVER['REQUEST_URI'] ?? $_SERVER['SCRIPT_NAME'] ?? '', PHP_URL_PATH);
    $allowed = $account['role'] === 'manager' ? RESTRICTED_MANAGER_PATHS : RESTRICTED_ALL_PATHS;
    if (in_array($path, $allowed, true)) {
        return;
    }
    if ($is_api) {
        send_json(['error' => $access['kind'] === 'administrative' ? 'SHOP_SUSPENDED' : 'SUBSCRIPTION_INACTIVE', 'reason' => $access['reason'], 'kind' => $access['kind']], 403);
    }
    header('Location: ' . ($account['role'] === 'manager' ? '/subscription.php?restricted=1' : '/subscription-inactive.php'));
    exit;
}
