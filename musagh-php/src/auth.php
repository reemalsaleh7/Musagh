<?php
/*
 * Sign-in and account activation (FR01, FR04, NFR02).
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/activity.php';

const MAX_FAILED_LOGINS_PER_EMAIL = 5;     // within the window below
const MAX_FAILED_LOGINS_PER_IP = 20;
const FAILED_LOGIN_WINDOW_MINUTES = 15;
const MIN_PASSWORD_LENGTH = 8;
const MAX_PASSWORD_BYTES = 72;             // bcrypt uses only the first 72 bytes
const ACTIVATION_LINK_HOURS = 72;

/** SQL condition: activation links do not work for accounts of a suspended or cancelled shop. */
const SHOP_ALLOWS_ACTIVATION_SQL =
    "NOT EXISTS (SELECT 1 FROM shops s WHERE s.id = a.shop_id AND s.status IN ('suspended', 'cancelled'))";

/* ---------- Sign-in ---------- */

/**
 * Checks an email and password.
 * Returns ['account' => array] on success or ['error' => code] on failure.
 * The same error is used for "unknown email" and "wrong password" so attackers
 * cannot find out which emails exist.
 */
function attempt_login(string $email, string $password, string $ip_address): array
{
    if (is_login_rate_limited($email, $ip_address)) {
        return ['error' => 'TOO_MANY_ATTEMPTS'];
    }

    $account = find_account_by_email($email);
    $stored_hash = $account['password_hash'] ?? null;

    // Always run password_verify, even for unknown emails, so both cases take the same time.
    // bcrypt only reads the first 72 bytes, so a longer password would match a stored password
    // that is just its first 72 bytes. No stored password is longer than 72 bytes
    // (check_new_password), so a longer one can never be right: it is refused.
    $password_is_correct = password_verify($password, $stored_hash ?? get_dummy_password_hash())
        && strlen($password) <= MAX_PASSWORD_BYTES;

    if ($account === null || $stored_hash === null || !$password_is_correct) {
        record_failed_login($email, $ip_address);
        return ['error' => 'INVALID_CREDENTIALS'];
    }

    if (!account_may_sign_in($account)) {
        return ['error' => 'ACCOUNT_INACTIVE'];
    }

    upgrade_password_hash_if_needed($account, $password);
    clear_failed_logins($email);
    mark_last_login($account['id']);

    return ['account' => $account];
}

function find_account_by_email(string $email): ?array
{
    $statement = get_database_connection()->prepare(
        'SELECT a.*, s.status AS shop_status, b.is_active AS branch_is_active
           FROM accounts a
           LEFT JOIN shops s ON s.id = a.shop_id
           LEFT JOIN branches b ON b.id = a.branch_id
          WHERE lower(a.email) = lower(:email)'
    );
    $statement->execute(['email' => $email]);
    $row = $statement->fetch();
    return $row === false ? null : $row;
}

function get_dummy_password_hash(): string
{
    static $hash = null;
    if ($hash === null) {
        $hash = password_hash('dummy-password-for-timing', PASSWORD_DEFAULT);
    }
    return $hash;
}

function is_login_rate_limited(string $email, string $ip_address): bool
{
    $statement = get_database_connection()->prepare(
        "SELECT
            COUNT(*) FILTER (WHERE lower(email) = lower(:email)) AS email_failures,
            COUNT(*) FILTER (WHERE ip_address = :ip)             AS ip_failures
           FROM login_attempts
          WHERE attempted_at > now() - make_interval(mins => :window_minutes)"
    );
    $statement->execute([
        'email'          => $email,
        'ip'             => $ip_address,
        'window_minutes' => FAILED_LOGIN_WINDOW_MINUTES,
    ]);
    $counts = $statement->fetch();

    return $counts['email_failures'] >= MAX_FAILED_LOGINS_PER_EMAIL
        || $counts['ip_failures'] >= MAX_FAILED_LOGINS_PER_IP;
}

function record_failed_login(string $email, string $ip_address): void
{
    $statement = get_database_connection()->prepare(
        'INSERT INTO login_attempts (email, ip_address) VALUES (:email, :ip)'
    );
    $statement->execute(['email' => $email, 'ip' => $ip_address]);
}

function clear_failed_logins(string $email): void
{
    $statement = get_database_connection()->prepare(
        'DELETE FROM login_attempts WHERE lower(email) = lower(:email)'
    );
    $statement->execute(['email' => $email]);
}

function upgrade_password_hash_if_needed(array $account, string $password): void
{
    if (!password_needs_rehash($account['password_hash'], PASSWORD_DEFAULT)) {
        return;
    }
    $statement = get_database_connection()->prepare('UPDATE accounts SET password_hash = :hash WHERE id = :id');
    $statement->execute(['hash' => password_hash($password, PASSWORD_DEFAULT), 'id' => $account['id']]);
}

function mark_last_login(int $account_id): void
{
    $statement = get_database_connection()->prepare('UPDATE accounts SET last_login_at = now() WHERE id = :id');
    $statement->execute(['id' => $account_id]);
}

/* ---------- Password rules ---------- */

/** Returns an error code, or null when the password is acceptable. */
function check_new_password(string $password): ?string
{
    if (strlen($password) < MIN_PASSWORD_LENGTH) {
        return 'PASSWORD_TOO_SHORT';
    }
    if (strlen($password) > MAX_PASSWORD_BYTES) {   // bcrypt only uses the first 72 bytes
        return 'PASSWORD_TOO_LONG';
    }
    return null;
}

/* ---------- Activation links (FR04) ---------- */

/**
 * Creates a one-time activation link token for an account.
 * Only the SHA-256 hash is saved; the plain token is returned once, to be put in the email.
 */
function create_activation_token(int $account_id): string
{
    $plain_token = bin2hex(random_bytes(32));

    $statement = get_database_connection()->prepare(
        "INSERT INTO account_tokens (account_id, purpose, token_hash, expires_at)
         VALUES (:account_id, 'activation', :token_hash, now() + make_interval(hours => :hours))"
    );
    $statement->execute([
        'account_id' => $account_id,
        'token_hash' => hash('sha256', $plain_token),
        'hours'      => ACTIVATION_LINK_HOURS,
    ]);

    return $plain_token;
}

/** Returns the invited account for a valid, unused, unexpired activation token, or null. */
function find_account_for_activation_token(string $plain_token): ?array
{
    $statement = get_database_connection()->prepare(
        "SELECT a.id, a.email, a.role, a.shop_id, a.display_name_ar, a.display_name_en
           FROM account_tokens t
           JOIN accounts a ON a.id = t.account_id
          WHERE t.token_hash = :token_hash
            AND t.purpose = 'activation'
            AND t.used_at IS NULL
            AND t.expires_at > now()
            AND a.status = 'invited'
            AND " . SHOP_ALLOWS_ACTIVATION_SQL
    );
    $statement->execute(['token_hash' => hash('sha256', $plain_token)]);
    $row = $statement->fetch();
    return $row === false ? null : $row;
}

/**
 * Sets the password, activates the account (and its shop, for a manager) and uses up the token.
 * Everything happens in one transaction: either all of it is saved or none of it.
 */
function activate_account(string $plain_token, string $password): array
{
    $password_error = check_new_password($password);
    if ($password_error !== null) {
        return ['error' => $password_error];
    }

    $database = get_database_connection();
    $database->beginTransaction();

    try {
        // FOR UPDATE locks the token row so the same link cannot be used twice at the same time.
        $statement = $database->prepare(
            "SELECT t.id AS token_id, a.id AS account_id, a.role, a.shop_id
               FROM account_tokens t
               JOIN accounts a ON a.id = t.account_id
              WHERE t.token_hash = :token_hash
                AND t.purpose = 'activation'
                AND t.used_at IS NULL
                AND t.expires_at > now()
                AND a.status = 'invited'
                AND " . SHOP_ALLOWS_ACTIVATION_SQL . "
              FOR UPDATE OF t"
        );
        $statement->execute(['token_hash' => hash('sha256', $plain_token)]);
        $row = $statement->fetch();

        if ($row === false) {
            $database->rollBack();
            return ['error' => 'TOKEN_INVALID'];
        }

        $database->prepare("UPDATE accounts SET password_hash = :hash, status = 'active' WHERE id = :id")
            ->execute(['hash' => password_hash($password, PASSWORD_DEFAULT), 'id' => $row['account_id']]);

        $database->prepare('UPDATE account_tokens SET used_at = now() WHERE id = :id')
            ->execute(['id' => $row['token_id']]);

        if ($row['role'] === 'manager') {
            $database->prepare("UPDATE shops SET status = 'active' WHERE id = :id AND status = 'pending_activation'")
                ->execute(['id' => $row['shop_id']]);
        }

        log_activity(
            ['id' => $row['account_id'], 'shop_id' => $row['shop_id'], 'branch_id' => null],
            'account_activated', 'account', (string) $row['account_id']
        );

        $database->commit();
        return ['account_id' => (int) $row['account_id']];
    } catch (Throwable $error) {
        $database->rollBack();
        throw $error;
    }
}
