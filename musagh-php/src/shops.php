<?php
/*
 * Shops and their subscriptions, managed by the platform administrator (FR02, FR03).
 *
 * Shop statuses:
 *   pending_activation  registered, waiting for the manager to activate the account
 *   active              in use
 *   suspended           blocked by the administrator: the manager and all branch accounts are signed out
 *                       on their next request and cannot sign in. Nothing is deleted.
 *   cancelled           a pending registration cancelled before activation (the row is kept for the audit trail)
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/activity.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/mailer.php';

const SUBSCRIPTION_PLANS = ['basic', 'professional', 'enterprise'];

/** All shops with their latest subscription and manager account (admin overview). */
function list_shops_for_admin(): array
{
    require_once __DIR__ . '/subscriptions.php';
    $database = get_database_connection();
    $sql = "SELECT s.id, s.name_ar, s.name_en, s.cr_number, s.phone, s.status, s.created_at,
                   s.address_ar, s.address_en, s.email, s.status_reason, s.status_changed_at,
                   m.id AS manager_id, m.email AS manager_email, m.status AS manager_status,
                   m.display_name_ar AS manager_name_ar, m.display_name_en AS manager_name_en,
                   (SELECT COUNT(*) FROM branches b WHERE b.shop_id = s.id) AS branch_count
              FROM shops s
              LEFT JOIN accounts m ON m.shop_id = s.id AND m.role = 'manager'
             ORDER BY s.created_at DESC";
    $shops = $database->query($sql)->fetchAll();
    // The subscription shown is worked out exactly like the billing details page: voided (cancelled) periods are left
    // out, the period covering today comes first (else the next one, else the last ended one), and "covered until"
    // follows the periods that continue without a gap.
    $today = get_today();
    foreach ($shops as $index => $shop) {
        $summary = summarise_subscription(list_shop_subscriptions($database, (int) $shop['id']), $today);
        $shops[$index]['subscription'] = $summary;
        $shops[$index]['plan'] = $summary['period']['plan'] ?? null;
        $shops[$index]['start_date'] = $summary['period']['start_date'] ?? null;
        $shops[$index]['end_date'] = $summary['period']['end_date'] ?? null;
    }
    return $shops;
}

/**
 * Shop, renewal and support numbers for the administrator's overview page.
 * Cancelled registrations are not counted as registered shops.
 * Subscription numbers come from count_subscription_statuses() in subscriptions.php,
 * open support tickets from count_open_tickets() in support.php.
 */
function get_admin_overview_counts(): array
{
    $sql = "SELECT
              (SELECT COUNT(*) FROM shops WHERE status <> 'cancelled')         AS shops_total,
              (SELECT COUNT(*) FROM shops WHERE status = 'active')             AS shops_active,
              (SELECT COUNT(*) FROM shops WHERE status = 'pending_activation') AS shops_pending,
              (SELECT COUNT(*) FROM shops WHERE status = 'suspended')          AS shops_suspended,
              (SELECT COUNT(*) FROM shops WHERE status = 'cancelled')          AS shops_cancelled,
              (SELECT COUNT(*) FROM renewal_requests
                WHERE status IN ('pending', 'in_review'))                      AS renewals_open";
    return get_database_connection()->query($sql)->fetch();
}

/**
 * Registers a shop with its subscription, default settings and an invited manager.
 * All rows are saved in one transaction. Returns the new IDs and the activation token.
 * $input has already been validated by the API endpoint.
 *
 * The registration and the invitation email are two separate results:
 *   - the shop is registered once its transaction is committed, whatever happens to the email afterwards;
 *   - 'invitation_sent' says whether the activation email went out (false: the administrator resends it later
 *     with "Resend activation"; the activation link stays valid and the account stays invited).
 * The same request sent again (same request_key: a double click, a timeout, a retry after an error) returns the first
 * registration with 'duplicate' => true: no second shop, subscription, invoice or email.
 */
function register_shop(array $admin, array $input): array
{
    $database = get_database_connection();
    $request_key = isset($input['period']) ? (string) ($input['request_key'] ?? '') : '';
    $earlier = registration_by_request_key($database, $request_key);
    if ($earlier !== null) {
        return $earlier;
    }
    $database->beginTransaction();

    $subscription = null;
    try {
        $shop_id = insert_shop($database, $input);
        if (isset($input['period'])) {
            // Billing service (migration 009): a priced period + invoice, or an explicit free period with its reason.
            // Same transaction: if the period is refused, the shop is not registered either.
            require_once __DIR__ . '/subscription_billing.php';
            $created = insert_subscription_period($database, $admin, lock_shop($database, $shop_id), $input['period'],
                $input['request_key'], get_today());
            $subscription = ['subscription_id' => $created['subscription_id'], 'invoice_id' => $created['invoice_id'],
                             'invoice_number' => $created['invoice_number'], 'complimentary' => $created['quote']['complimentary'],
                             'start_date' => $created['quote']['start_date'], 'end_date' => $created['quote']['end_date']];
        } else {
            // Before migration 009 only (no billing tables yet): the earlier period without a price
            insert_subscription($database, $shop_id, $input['plan'], $input['start_date'], $input['end_date'], (int) $admin['id']);
        }

        // Default pricing settings and invoice numbering for the new shop
        $database->prepare('INSERT INTO shop_settings (shop_id) VALUES (:shop_id)')->execute(['shop_id' => $shop_id]);
        $database->prepare('INSERT INTO invoice_counters (shop_id) VALUES (:shop_id)')->execute(['shop_id' => $shop_id]);

        $manager_id = insert_invited_manager($database, $shop_id, $input);
        $token = create_activation_token($manager_id);

        log_activity($admin, 'shop_registered', 'shop', (string) $shop_id, $input['name']['en']);
        $database->commit();
    } catch (Throwable $error) {
        $database->rollBack();
        // Two presses at the same moment: the other request saved this registration first (its CR number, email or
        // key now exist). Answer with that registration instead of an error.
        $earlier = $error instanceof PDOException ? registration_by_request_key($database, $request_key) : null;
        if ($earlier !== null) {
            return $earlier;
        }
        throw $error;
    }

    $sent = send_registration_invitation($shop_id, $input['manager_email'], $input['manager_name']['ar'], $token);

    return ['shop_id' => $shop_id, 'manager_id' => $manager_id, 'activation_token' => $token, 'subscription' => $subscription,
            'invitation_sent' => $sent, 'duplicate' => false];
}

/**
 * Sends the manager's activation email AFTER the registration was saved. A mail failure (SMTP not configured,
 * PHPMailer missing, the mail server refusing) never undoes or hides the registration: it is written to the server's
 * error log (no password: PHPMailer's messages do not contain it) and reported as false.
 */
function send_registration_invitation(int $shop_id, string $email, string $name, string $token): bool
{
    try {
        send_activation_email($email, $name, $token);
        return true;
    } catch (Throwable $error) {
        error_log('Musagh: shop ' . $shop_id . ' was registered, but the activation email failed: ' . $error->getMessage());
        return false;
    }
}

/**
 * The registration already saved for this request key (billing mode: the key is stored on the first subscription
 * period), or null. Nothing is sent again: 'invitation_sent' is null ("not attempted by this request").
 */
function registration_by_request_key(PDO $database, string $request_key): ?array
{
    if ($request_key === '') {
        return null;
    }
    $statement = $database->prepare(
        "SELECT x.id AS subscription_id, x.shop_id, x.start_date, x.end_date, x.is_complimentary,
                i.id AS invoice_id, i.invoice_number,
                (SELECT a.id FROM accounts a WHERE a.shop_id = x.shop_id AND a.role = 'manager' ORDER BY a.id LIMIT 1) AS manager_id
           FROM subscriptions x LEFT JOIN subscription_invoices i ON i.subscription_id = x.id
          WHERE x.renewal_key = :key AND x.source = 'new'"
    );
    $statement->execute(['key' => $request_key]);
    $row = $statement->fetch();
    if ($row === false) {
        return null;
    }
    return ['shop_id' => (int) $row['shop_id'], 'manager_id' => $row['manager_id'] === null ? null : (int) $row['manager_id'],
            'activation_token' => null, 'invitation_sent' => null, 'duplicate' => true,
            'subscription' => ['subscription_id' => (int) $row['subscription_id'],
                               'invoice_id' => $row['invoice_id'] === null ? null : (int) $row['invoice_id'],
                               'invoice_number' => $row['invoice_number'], 'complimentary' => (bool) $row['is_complimentary'],
                               'start_date' => $row['start_date'], 'end_date' => $row['end_date']]];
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

function insert_subscription(PDO $database, int $shop_id, string $plan, string $start_date, string $end_date, int $created_by): void
{
    $database->prepare(
        "INSERT INTO subscriptions (shop_id, plan, start_date, end_date, source, created_by)
         VALUES (:shop_id, :plan, :start_date, :end_date, 'registration', :created_by)"
    )->execute(['shop_id' => $shop_id, 'plan' => $plan, 'start_date' => $start_date, 'end_date' => $end_date, 'created_by' => $created_by]);
}

function insert_invited_manager(PDO $database, int $shop_id, array $input): int
{
    // Account model: exactly ONE manager account per shop (existing accounts are never disabled or deleted here)
    $statement = $database->prepare("SELECT COUNT(*) FROM accounts WHERE shop_id = :shop_id AND role = 'manager'");
    $statement->execute(['shop_id' => $shop_id]);
    if ((int) $statement->fetchColumn() > 0) {
        throw new RuntimeException('SHOP_HAS_MANAGER');
    }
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

/* ---------- Administrator actions on an existing shop ---------- */

/**
 * Every action below runs in one transaction and first locks the shop row (FOR UPDATE),
 * so two administrators cannot change the same shop at the same moment.
 * Each one returns ['error' => CODE] when the action is not allowed, so the endpoint can explain why.
 */

/** Locks and returns the shop, or null when it does not exist. */
function lock_shop(PDO $database, int $shop_id): ?array
{
    $statement = $database->prepare('SELECT * FROM shops WHERE id = :id FOR UPDATE');
    $statement->execute(['id' => $shop_id]);
    $row = $statement->fetch();
    return $row === false ? null : $row;
}

/** The audit log entry for an action on a shop (the shop ID is stored so the shop's own log shows it too). */
function log_shop_action(array $admin, int $shop_id, string $action, string $details): void
{
    log_activity(['shop_id' => $shop_id, 'branch_id' => null] + $admin, $action, 'shop', (string) $shop_id, $details);
}

/** Runs $work inside a transaction with the shop locked. $work receives ($database, $shop) and returns the result. */
function with_locked_shop(int $shop_id, callable $work): array
{
    $database = get_database_connection();
    $database->beginTransaction();
    try {
        $shop = lock_shop($database, $shop_id);
        $result = $shop === null ? ['error' => 'NOT_FOUND'] : $work($database, $shop);
        if (isset($result['error'])) {
            $database->rollBack();
        } else {
            $database->commit();
        }
        return $result;
    } catch (Throwable $error) {
        $database->rollBack();
        throw $error;
    }
}

/** True when another shop already uses this CR number (compared without spaces or letter case). */
function is_cr_number_taken(PDO $database, string $cr_number, int $except_shop_id): bool
{
    $statement = $database->prepare(
        "SELECT 1 FROM shops WHERE lower(replace(cr_number, ' ', '')) = lower(replace(:cr, ' ', '')) AND id <> :id"
    );
    $statement->execute(['cr' => $cr_number, 'id' => $except_shop_id]);
    return $statement->fetchColumn() !== false;
}

/**
 * Edits a shop's details (name, CR number, phone, address, email). Cancelled registrations cannot be edited.
 * $input has already been validated by the API endpoint.
 * Returns ['changed' => [field names]] or ['error' => code].
 */
function update_shop_details(array $admin, int $shop_id, array $input): array
{
    return with_locked_shop($shop_id, function (PDO $database, array $shop) use ($admin, $input): array {
        if ($shop['status'] === 'cancelled') {
            return ['error' => 'SHOP_STATUS_CHANGED'];
        }
        if (is_cr_number_taken($database, $input['cr_number'], (int) $shop['id'])) {
            return ['error' => 'CR_TAKEN'];
        }
        $new = [
            'name_ar' => $input['name']['ar'], 'name_en' => $input['name']['en'], 'cr_number' => $input['cr_number'],
            'phone' => $input['phone'], 'address_ar' => $input['address']['ar'], 'address_en' => $input['address']['en'],
            'email' => $input['shop_email'],
        ];
        $changes = [];
        foreach ($new as $column => $value) {
            if ((string) $shop[$column] !== $value) {
                $changes[] = $column . ': ' . ($shop[$column] === '' ? '—' : $shop[$column]) . ' → ' . ($value === '' ? '—' : $value);
            }
        }
        if ($changes === []) {
            return ['changed' => []];
        }
        $database->prepare(
            'UPDATE shops SET name_ar = :name_ar, name_en = :name_en, cr_number = :cr_number, phone = :phone,
                              address_ar = :address_ar, address_en = :address_en, email = :email
              WHERE id = :id'
        )->execute($new + ['id' => $shop['id']]);
        log_shop_action($admin, (int) $shop['id'], 'shop_updated', implode('; ', $changes));
        return ['changed' => $changes];
    });
}

/**
 * Suspends an active shop. The manager and every branch account lose access straight away:
 * the session code checks the shop status on every request (see account_may_sign_in()).
 * Accounts, items, sales and settings are NOT changed, so reactivating restores everything.
 */
function suspend_shop(array $admin, int $shop_id, string $reason): array
{
    return with_locked_shop($shop_id, function (PDO $database, array $shop) use ($admin, $reason): array {
        if ($shop['status'] !== 'active') {
            return ['error' => 'SHOP_STATUS_CHANGED'];
        }
        set_shop_status($database, (int) $shop['id'], 'suspended', $reason, $admin);
        log_shop_action($admin, (int) $shop['id'], 'shop_suspended', $reason);
        return ['status' => 'suspended'];
    });
}

/**
 * Reactivates a suspended shop. It does not bypass the other rules:
 *  - the subscription must still be valid (otherwise renew it first);
 *  - if the manager has not activated their account yet, the shop goes back to "pending activation";
 *  - each account keeps its own status (invited or disabled accounts still cannot sign in).
 */
function reactivate_shop(array $admin, int $shop_id): array
{
    return with_locked_shop($shop_id, function (PDO $database, array $shop) use ($admin): array {
        if ($shop['status'] !== 'suspended') {
            return ['error' => 'SHOP_STATUS_CHANGED'];
        }
        if (!shop_subscription_is_valid($database, (int) $shop['id'])) {
            return ['error' => 'SUBSCRIPTION_EXPIRED'];
        }
        $new_status = shop_manager_is_active($database, (int) $shop['id']) ? 'active' : 'pending_activation';
        set_shop_status($database, (int) $shop['id'], $new_status, '', $admin);
        log_shop_action($admin, (int) $shop['id'], 'shop_reactivated', 'status: ' . $new_status);
        return ['status' => $new_status];
    });
}

/**
 * Cancels a registration that was never activated: the shop becomes "cancelled", the manager
 * invitation is disabled and every unused activation link stops working. Nothing is deleted.
 * Only possible while the shop is pending activation and no account of it has been activated.
 */
function cancel_shop_registration(array $admin, int $shop_id, string $reason): array
{
    return with_locked_shop($shop_id, function (PDO $database, array $shop) use ($admin, $reason): array {
        if ($shop['status'] !== 'pending_activation') {
            return ['error' => 'SHOP_STATUS_CHANGED'];
        }
        $statement = $database->prepare("SELECT COUNT(*) FROM accounts WHERE shop_id = :id AND status = 'active'");
        $statement->execute(['id' => $shop['id']]);
        if ((int) $statement->fetchColumn() > 0) {
            return ['error' => 'SHOP_ALREADY_ACTIVATED'];
        }

        set_shop_status($database, (int) $shop['id'], 'cancelled', $reason, $admin);
        $database->prepare("UPDATE accounts SET status = 'disabled' WHERE shop_id = :id AND status = 'invited'")
            ->execute(['id' => $shop['id']]);
        $database->prepare(
            "UPDATE account_tokens SET expires_at = now()
              WHERE used_at IS NULL AND expires_at > now()
                AND account_id IN (SELECT id FROM accounts WHERE shop_id = :id)"
        )->execute(['id' => $shop['id']]);
        log_shop_action($admin, (int) $shop['id'], 'shop_registration_cancelled', $reason === '' ? '—' : $reason);
        return ['status' => 'cancelled'];
    });
}

function set_shop_status(PDO $database, int $shop_id, string $status, string $reason, array $admin): void
{
    $database->prepare(
        'UPDATE shops SET status = :status, status_reason = :reason, status_changed_at = now(), status_changed_by = :admin_id
          WHERE id = :id'
    )->execute(['status' => $status, 'reason' => $reason, 'admin_id' => $admin['id'], 'id' => $shop_id]);
}

/** True when a subscription period covers today (a period that only starts in the future does not count). */
function shop_subscription_is_valid(PDO $database, int $shop_id): bool
{
    require_once __DIR__ . '/subscriptions.php';
    return subscription_covers_today(summarise_subscription(list_shop_subscriptions($database, $shop_id), get_today()));
}

function shop_manager_is_active(PDO $database, int $shop_id): bool
{
    $statement = $database->prepare("SELECT 1 FROM accounts WHERE shop_id = :id AND role = 'manager' AND status = 'active'");
    $statement->execute(['id' => $shop_id]);
    return $statement->fetchColumn() !== false;
}
