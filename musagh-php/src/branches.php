<?php
/*
 * Branches and their shared employee accounts, managed by the shop manager (FR05, FR06, FR08).
 *
 * Every function receives the signed-in manager and only touches rows of the manager's own shop.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/activity.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/accounts.php';

/** Branch permissions shown as switches, mapped to their database columns. */
const BRANCH_PERMISSIONS = [
    'inventory'     => 'can_register_inventory',
    'transfers'     => 'can_transfer',
    'sales'         => 'can_sell',
    'invoice_print' => 'can_print_invoices',
    'support'       => 'can_use_support',
];

/** Same starting permissions as the original app for a new branch account. */
const DEFAULT_BRANCH_PERMISSIONS = [
    'inventory' => true, 'transfers' => false, 'sales' => true, 'invoice_print' => true, 'support' => false,
];

/** The shop's branches, each with its shared account (or null). */
function list_branches_with_accounts(int $shop_id): array
{
    $statement = get_database_connection()->prepare(
        "SELECT b.*,
                a.id AS account_id, a.email AS account_email, a.status AS account_status,
                a.can_register_inventory, a.can_transfer, a.can_sell, a.can_print_invoices, a.can_use_support
           FROM branches b
           LEFT JOIN accounts a ON a.branch_id = b.id AND a.role = 'branch'
          WHERE b.shop_id = :shop_id
          ORDER BY b.created_at, b.id"
    );
    $statement->execute(['shop_id' => $shop_id]);
    return $statement->fetchAll();
}

/** Loads one branch, but only if it belongs to the given shop (null otherwise). */
function find_branch_in_shop(int $branch_id, int $shop_id): ?array
{
    $statement = get_database_connection()->prepare('SELECT * FROM branches WHERE id = :id AND shop_id = :shop_id');
    $statement->execute(['id' => $branch_id, 'shop_id' => $shop_id]);
    $row = $statement->fetch();
    return $row === false ? null : $row;
}

/** Creates a branch (when $branch_id is null) or updates one. Returns the branch ID. */
function save_branch(array $manager, ?int $branch_id, array $input): int
{
    $shop_id = (int) $manager['shop_id'];
    $values = [
        'name_ar'           => $input['name']['ar'],
        'name_en'           => $input['name']['en'],
        'address_ar'        => $input['address']['ar'],
        'address_en'        => $input['address']['en'],
        'phone'             => $input['phone'],
        'discount_limit_bp' => $input['discount_limit_bp'],
        'is_active'         => $input['is_active'] ? 't' : 'f',
        'shop_id'           => $shop_id,
    ];

    if ($branch_id === null) {
        $statement = get_database_connection()->prepare(
            'INSERT INTO branches (shop_id, name_ar, name_en, address_ar, address_en, phone, discount_limit_bp, is_active)
             VALUES (:shop_id, :name_ar, :name_en, :address_ar, :address_en, :phone, :discount_limit_bp, :is_active)
             RETURNING id'
        );
        $statement->execute($values);
        $branch_id = (int) $statement->fetchColumn();
        log_activity($manager, 'branch_created', 'branch', (string) $branch_id, $input['name']['en']);
        return $branch_id;
    }

    // "AND shop_id = :shop_id" makes sure a manager can never edit another shop's branch.
    $statement = get_database_connection()->prepare(
        'UPDATE branches
            SET name_ar = :name_ar, name_en = :name_en, address_ar = :address_ar, address_en = :address_en,
                phone = :phone, discount_limit_bp = :discount_limit_bp, is_active = :is_active
          WHERE id = :id AND shop_id = :shop_id'
    );
    $statement->execute($values + ['id' => $branch_id]);
    if ($statement->rowCount() === 0) {
        return 0;   // Not found in this shop
    }
    log_activity($manager, 'branch_updated', 'branch', (string) $branch_id, $input['name']['en']);
    return $branch_id;
}

function find_branch_account(int $branch_id): ?array
{
    $statement = get_database_connection()->prepare("SELECT * FROM accounts WHERE branch_id = :branch_id AND role = 'branch'");
    $statement->execute(['branch_id' => $branch_id]);
    $row = $statement->fetch();
    return $row === false ? null : $row;
}

/**
 * Creates the branch's shared account (invited, with an activation email) or updates its
 * permissions and status. Returns ['account_id' => ..., 'activation_token' => ...|null] or ['error' => code].
 */
function save_branch_account(array $manager, array $branch, string $email, array $permissions, ?string $requested_status): array
{
    $existing = find_branch_account((int) $branch['id']);

    if ($existing === null) {
        return create_branch_account($manager, $branch, $email, $permissions);
    }
    return update_branch_account($manager, $existing, $email, $permissions, $requested_status);
}

function create_branch_account(array $manager, array $branch, string $email, array $permissions): array
{
    $database = get_database_connection();
    $database->beginTransaction();

    try {
        $statement = $database->prepare(
            "INSERT INTO accounts (role, shop_id, branch_id, display_name_ar, display_name_en, email, status,
                                   can_register_inventory, can_transfer, can_sell, can_print_invoices, can_use_support)
             VALUES ('branch', :shop_id, :branch_id, :name_ar, :name_en, :email, 'invited',
                     :inventory, :transfers, :sales, :invoice_print, :support)
             RETURNING id"
        );
        $statement->execute([
            'shop_id'   => $manager['shop_id'],
            'branch_id' => $branch['id'],
            'name_ar'   => 'حساب ' . $branch['name_ar'],
            'name_en'   => $branch['name_en'] . ' account',
            'email'     => $email,
        ] + permission_values($permissions));
        $account_id = (int) $statement->fetchColumn();

        $token = create_activation_token($account_id);
        log_activity($manager, 'branch_account_created', 'account', (string) $account_id, $email);
        $database->commit();
    } catch (Throwable $error) {
        $database->rollBack();
        throw $error;
    }

    send_activation_email($email, 'حساب ' . $branch['name_ar'], $token);
    return ['account_id' => $account_id, 'activation_token' => $token];
}

function update_branch_account(array $manager, array $account, string $email, array $permissions, ?string $requested_status): array
{
    // The email can only change before the account is activated (then a new link is needed anyway).
    if ($email !== strtolower($account['email']) && $account['status'] !== 'invited') {
        return ['error' => 'EMAIL_LOCKED'];
    }

    $new_status = $account['status'];
    if ($requested_status === 'disabled') {
        $new_status = 'disabled';
    } elseif ($requested_status === 'enabled') {
        $new_status = $account['password_hash'] === null ? 'invited' : 'active';
    }

    $statement = get_database_connection()->prepare(
        'UPDATE accounts
            SET email = :email, status = :status,
                can_register_inventory = :inventory, can_transfer = :transfers, can_sell = :sales,
                can_print_invoices = :invoice_print, can_use_support = :support
          WHERE id = :id AND shop_id = :shop_id AND role = \'branch\''
    );
    $statement->execute([
        'email'   => $email,
        'status'  => $new_status,
        'id'      => $account['id'],
        'shop_id' => $manager['shop_id'],
    ] + permission_values($permissions));

    log_activity($manager, 'branch_account_updated', 'account', (string) $account['id'], describe_permissions($permissions) . ' · ' . $new_status);

    // New email for an invited account: cancel the old link and send a new one to the new address.
    $token = null;
    if ($email !== strtolower($account['email']) && $new_status === 'invited') {
        $token = resend_activation($manager, find_account_by_id((int) $account['id']));
    }
    return ['account_id' => (int) $account['id'], 'activation_token' => $token];
}

/** Turns ['sales' => true, ...] into PDO values (all five permissions, missing ones = false). */
function permission_values(array $permissions): array
{
    $values = [];
    foreach (array_keys(BRANCH_PERMISSIONS) as $name) {
        $values[$name] = ($permissions[$name] ?? false) === true ? 't' : 'f';
    }
    return $values;
}

function describe_permissions(array $permissions): string
{
    return implode(', ', array_keys(array_filter($permissions, fn ($allowed) => $allowed === true)));
}
