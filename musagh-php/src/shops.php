<?php
/*
 * Shops and their subscriptions, managed by the platform administrator (FR02, FR03).
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/activity.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/mailer.php';

const SUBSCRIPTION_PLANS = ['basic', 'professional', 'enterprise'];

/** All shops with their latest subscription and manager account (admin overview). */
function list_shops_for_admin(): array
{
    $sql = "SELECT s.id, s.name_ar, s.name_en, s.cr_number, s.phone, s.status, s.created_at,
                   sub.plan, sub.start_date, sub.end_date,
                   m.id AS manager_id, m.email AS manager_email, m.status AS manager_status,
                   m.display_name_ar AS manager_name_ar, m.display_name_en AS manager_name_en,
                   (SELECT COUNT(*) FROM branches b WHERE b.shop_id = s.id) AS branch_count
              FROM shops s
              LEFT JOIN LATERAL (
                    SELECT plan, start_date, end_date FROM subscriptions
                     WHERE shop_id = s.id ORDER BY end_date DESC LIMIT 1
              ) sub ON TRUE
              LEFT JOIN accounts m ON m.shop_id = s.id AND m.role = 'manager'
             ORDER BY s.created_at DESC";
    return get_database_connection()->query($sql)->fetchAll();
}

/** Numbers for the administrator's overview page. */
function get_admin_overview_counts(): array
{
    $sql = "SELECT
              (SELECT COUNT(*) FROM shops)                                     AS shops_total,
              (SELECT COUNT(*) FROM shops WHERE status = 'active')             AS shops_active,
              (SELECT COUNT(*) FROM shops WHERE status = 'pending_activation') AS shops_pending,
              (SELECT COUNT(DISTINCT shop_id) FROM subscriptions
                WHERE end_date BETWEEN CURRENT_DATE AND CURRENT_DATE + 30)     AS subscriptions_expiring,
              (SELECT COUNT(*) FROM renewal_requests
                WHERE status IN ('pending', 'in_review'))                      AS renewals_open,
              (SELECT COUNT(*) FROM support_tickets
                WHERE status IN ('open', 'in_progress'))                       AS tickets_open";
    return get_database_connection()->query($sql)->fetch();
}

/**
 * Registers a shop with its subscription, default settings and an invited manager.
 * All rows are saved in one transaction. Returns the new IDs and the activation token.
 * $input has already been validated by the API endpoint.
 */
function register_shop(array $admin, array $input): array
{
    $database = get_database_connection();
    $database->beginTransaction();

    try {
        $shop_id = insert_shop($database, $input);
        insert_subscription($database, $shop_id, $input['plan'], $input['start_date'], $input['end_date']);

        // Default pricing settings and invoice numbering for the new shop
        $database->prepare('INSERT INTO shop_settings (shop_id) VALUES (:shop_id)')->execute(['shop_id' => $shop_id]);
        $database->prepare('INSERT INTO invoice_counters (shop_id) VALUES (:shop_id)')->execute(['shop_id' => $shop_id]);

        $manager_id = insert_invited_manager($database, $shop_id, $input);
        $token = create_activation_token($manager_id);

        log_activity($admin, 'shop_registered', 'shop', (string) $shop_id, $input['name']['en']);
        $database->commit();
    } catch (Throwable $error) {
        $database->rollBack();
        throw $error;
    }

    send_activation_email($input['manager_email'], $input['manager_name']['ar'], $token);

    return ['shop_id' => $shop_id, 'manager_id' => $manager_id, 'activation_token' => $token];
}

function insert_shop(PDO $database, array $input): int
{
    $statement = $database->prepare(
        "INSERT INTO shops (name_ar, name_en, cr_number, address_ar, address_en, phone, email, status)
         VALUES (:name_ar, :name_en, :cr_number, :address_ar, :address_en, :phone, :email, 'pending_activation')
         RETURNING id"
    );
    $statement->execute([
        'name_ar'    => $input['name']['ar'],
        'name_en'    => $input['name']['en'],
        'cr_number'  => $input['cr_number'],
        'address_ar' => $input['address']['ar'],
        'address_en' => $input['address']['en'],
        'phone'      => $input['phone'],
        'email'      => $input['shop_email'],
    ]);
    return (int) $statement->fetchColumn();
}

function insert_subscription(PDO $database, int $shop_id, string $plan, string $start_date, string $end_date): void
{
    $database->prepare(
        'INSERT INTO subscriptions (shop_id, plan, start_date, end_date) VALUES (:shop_id, :plan, :start_date, :end_date)'
    )->execute(['shop_id' => $shop_id, 'plan' => $plan, 'start_date' => $start_date, 'end_date' => $end_date]);
}

function insert_invited_manager(PDO $database, int $shop_id, array $input): int
{
    $statement = $database->prepare(
        "INSERT INTO accounts (role, shop_id, display_name_ar, display_name_en, email, phone, status)
         VALUES ('manager', :shop_id, :name_ar, :name_en, :email, :phone, 'invited')
         RETURNING id"
    );
    $statement->execute([
        'shop_id' => $shop_id,
        'name_ar' => $input['manager_name']['ar'],
        'name_en' => $input['manager_name']['en'],
        'email'   => $input['manager_email'],
        'phone'   => $input['manager_phone'],
    ]);
    return (int) $statement->fetchColumn();
}
