<?php
/*
 * The manager's branch scope: ONE choice in the top bar ("All branches" or one branch of the shop) that every manager page
 * with branch data follows. Stored in the session ($_SESSION['manager_branch_scope']: 0 = all branches).
 *
 * Before this, the top bar only saved the branch used for registering stock, while each page read its own ?branch= filter
 * (default: all branches) - so choosing "Riffa" at the top changed nothing on the page. Now, on the pages listed in
 * BRANCH_SCOPED_PAGES:
 *   - a ?branch= in the address (a link from a chart, an old bookmark) becomes the scope ('' / 'all' = all branches);
 *     a branch that is not this shop's is ignored;
 *   - otherwise the saved scope is given to the page as ?branch=, so its existing queries, filters and links follow it.
 * The manager stays signed in as the manager: nothing here changes the account, its role or its permissions.
 */

require_once __DIR__ . '/permissions.php';

/** Pages that show branch data and follow the scope (exports included, so a download matches the page). */
const BRANCH_SCOPED_PAGES = ['/overview.php', '/inventory.php', '/reports.php', '/reports-export.php', '/sales-reports.php',
    '/sales-reports-export.php', '/reports-movements.php', '/reports-movements-export.php', '/activity.php', '/approvals.php', '/transfers.php', '/report-pdf.php', '/register-review.php',
    '/register-reports.php', '/register-reports-export.php'];

/** The scope: null = all branches, else a branch id of the manager's shop. */
function manager_branch_scope(array $account): ?int
{
    if ($account['role'] !== 'manager') {
        return null;
    }
    $id = (int) ($_SESSION['manager_branch_scope'] ?? 0);
    return $id > 0 && in_array($id, get_allowed_branch_ids($account), true) ? $id : null;
}

/** Saves the scope (null = all). A branch also becomes the branch used for registering stock. */
function set_manager_branch_scope(array $account, ?int $branch_id): bool
{
    if ($account['role'] !== 'manager' || ($branch_id !== null && !in_array($branch_id, get_allowed_branch_ids($account), true))) {
        return false;
    }
    $_SESSION['manager_branch_scope'] = $branch_id ?? 0;
    if ($branch_id !== null) {
        $_SESSION['active_branch_id'] = $branch_id;
    }
    return true;
}

function is_branch_scoped_page(?string $path = null): bool
{
    $path ??= (string) parse_url($_SERVER['SCRIPT_NAME'] ?? ($_SERVER['PHP_SELF'] ?? ''), PHP_URL_PATH);
    return in_array($path, BRANCH_SCOPED_PAGES, true);
}

/** Called for every manager page: syncs ?branch= and the saved scope (see the top of this file). */
function apply_manager_branch_scope(array $account): void
{
    if ($account['role'] !== 'manager' || !is_branch_scoped_page()) {
        return;
    }
    if (array_key_exists('branch', $_GET) && is_string($_GET['branch'])) {
        $value = trim($_GET['branch']);
        if ($value === '' || $value === 'all') {
            set_manager_branch_scope($account, null);
        } elseif (ctype_digit($value)) {
            set_manager_branch_scope($account, (int) $value);   // ignored when it is not this shop's branch
        }
    }
    $scope = manager_branch_scope($account);
    if ($scope === null) {
        unset($_GET['branch']);
    } else {
        $_GET['branch'] = (string) $scope;
    }
}

/**
 * Where a page's branch filter used to be: a small read-only chip with the current scope (the top bar is the one
 * place to change it). $branches: the shop's branches; $branch_id: the scope (null = all).
 */
function branch_scope_chip(array $branches, ?int $branch_id): string
{
    $name = bilingual('جميع الفروع', 'All branches');
    foreach ($branches as $branch) {
        if ((int) $branch['id'] === $branch_id) {
            $name = bilingual_field($branch, 'name');
        }
    }
    return '<span class="scope-chip" data-scope-chip>' . bilingual('الفرع: ', 'Branch: ') . '<strong>' . $name . '</strong>'
        . '<span class="scope-chip-hint">' . bilingual('يتغير من الأعلى', 'change it at the top') . '</span></span>';
}
