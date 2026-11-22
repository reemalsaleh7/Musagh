<?php
/*
 * Self-service password reset by email.
 *
 * - Only platform admins and shop managers whose account (and shop) may sign in can reset by email.
 *   Branch accounts are shared per branch and recover through their shop manager.
 * - Reset links are single-use, expire after PASSWORD_RESET_LINK_MINUTES, and only a SHA-256 hash
 *   of the token is stored (account_tokens, purpose 'password_reset'). A new link cancels older ones.
 * - Requests are limited per email and per IP. The answer never reveals whether an email exists.
 * - A successful reset ends every existing session of the account (see session.php: the session
 *   remembers a fingerprint of the password hash, so a new password signs the old sessions out).
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/mailer.php';

const PASSWORD_RESET_LINK_MINUTES = 60;
const RESET_REQUEST_WINDOW_MINUTES = 60;
const MAX_RESET_REQUESTS_PER_EMAIL = 3;    // reset emails per account within the window
const MAX_RESET_REQUESTS_PER_IP = 10;      // reset requests per IP within the window

/** SQL condition on accounts "a": the account may reset its password by email. */
const ACCOUNT_MAY_RESET_PASSWORD_SQL =
    "a.status = 'active'
     AND a.password_hash IS NOT NULL
     AND (a.role = 'admin'
          OR (a.role = 'manager' AND EXISTS (SELECT 1 FROM shops s WHERE s.id = a.shop_id AND s.status = 'active')))";

/** Admins and managers of an active shop, with an active account. Branch accounts never qualify. */
function account_may_reset_password_by_email(array $account): bool
{
    return in_array($account['role'], ['admin', 'manager'], true)
        && ($account['password_hash'] ?? null) !== null
        && account_may_sign_in($account);
}

/** Advisory lock namespace for reset requests (first key of pg_advisory_xact_lock). */
const RESET_REQUEST_LOCK_NAMESPACE = 7311;

function is_reset_request_ip_limited(PDO $database, string $ip_address): bool
{
    $statement = $database->prepare(
        "SELECT COUNT(*) FROM activity_log
          WHERE action = 'password_reset_requested'
            AND ip_address = :ip
            AND created_at > now() - make_interval(mins => :window_minutes)"
    );
    $statement->execute(['ip' => $ip_address, 'window_minutes' => RESET_REQUEST_WINDOW_MINUTES]);
    return (int) $statement->fetchColumn() >= MAX_RESET_REQUESTS_PER_IP;
}

/**
 * Handles "send me a reset link".
 * Returns ['error' => 'RESET_TOO_MANY_REQUESTS'] when this IP sent too many requests, otherwise
 * ['email' => null | [address, names, plain token]]: the email to send, if any.
 * The caller answers the same way whether or not an email is sent.
 *
 * Everything runs in one transaction. Locks are always taken in the same order (this IP, then the
 * account row), so parallel requests are handled one after another: they cannot pass a limit
 * together or leave more than one valid link.
 */
function request_password_reset(string $email, string $ip_address): array
{
    $database = get_database_connection();
    $database->beginTransaction();

    try {
        $database->prepare('SELECT pg_advisory_xact_lock(:namespace, hashtext(:ip))')
            ->execute(['namespace' => RESET_REQUEST_LOCK_NAMESPACE, 'ip' => $ip_address]);

        if (is_reset_request_ip_limited($database, $ip_address)) {
            $database->rollBack();
            return ['error' => 'RESET_TOO_MANY_REQUESTS'];
        }

        $account = find_account_by_email($email);
        $result = ['email' => null];

        if ($account === null) {
            log_activity(null, 'password_reset_requested', '', '', 'unknown_email');   // the email itself is not logged
        } elseif (!account_may_reset_password_by_email($account)) {
            log_activity($account, 'password_reset_requested', 'account', (string) $account['id'], 'not_eligible');
        } else {
            $plain_token = create_password_reset_token($database, (int) $account['id']);
            $outcome = $plain_token === null ? 'email_rate_limited' : 'link_sent';
            log_activity($account, 'password_reset_requested', 'account', (string) $account['id'], $outcome);
            if ($plain_token !== null) {
                $result['email'] = [
                    'address' => $account['email'],
                    'name_ar' => $account['display_name_ar'],
                    'name_en' => $account['display_name_en'],
                    'token'   => $plain_token,
                ];
            }
        }

        $database->commit();
        return $result;
    } catch (Throwable $error) {
        $database->rollBack();
        throw $error;
    }
}

/**
 * Inside the caller's transaction: cancels the account's unused reset links and creates a new one.
 * Returns the plain token (only its hash is saved), or null when the account reached its email limit.
 */
function create_password_reset_token(PDO $database, int $account_id): ?string
{
    // Lock the account row: parallel requests for one account wait here, one at a time.
    $database->prepare('SELECT id FROM accounts WHERE id = :id FOR UPDATE')->execute(['id' => $account_id]);

    $statement = $database->prepare(
        "SELECT COUNT(*) FROM account_tokens
          WHERE account_id = :account_id AND purpose = 'password_reset'
            AND created_at > now() - make_interval(mins => :window_minutes)"
    );
    $statement->execute(['account_id' => $account_id, 'window_minutes' => RESET_REQUEST_WINDOW_MINUTES]);
    if ((int) $statement->fetchColumn() >= MAX_RESET_REQUESTS_PER_EMAIL) {
        return null;
    }

    invalidate_password_reset_tokens($database, $account_id);

    $plain_token = bin2hex(random_bytes(32));
    $database->prepare(
        "INSERT INTO account_tokens (account_id, purpose, token_hash, expires_at)
         VALUES (:account_id, 'password_reset', :token_hash, now() + make_interval(mins => :minutes))"
    )->execute([
        'account_id' => $account_id,
        'token_hash' => hash('sha256', $plain_token),
        'minutes'    => PASSWORD_RESET_LINK_MINUTES,
    ]);
    return $plain_token;
}

function invalidate_password_reset_tokens(PDO $database, int $account_id): void
{
    $database->prepare(
        "UPDATE account_tokens SET expires_at = now()
          WHERE account_id = :account_id AND purpose = 'password_reset' AND used_at IS NULL AND expires_at > now()"
    )->execute(['account_id' => $account_id]);
}

/** Returns the account for a valid, unused, unexpired reset token of an eligible account, or null. */
function find_account_for_reset_token(string $plain_token): ?array
{
    $statement = get_database_connection()->prepare(
        "SELECT a.id, a.email
           FROM account_tokens t
           JOIN accounts a ON a.id = t.account_id
          WHERE t.token_hash = :token_hash
            AND t.purpose = 'password_reset'
            AND t.used_at IS NULL
            AND t.expires_at > now()
            AND " . ACCOUNT_MAY_RESET_PASSWORD_SQL
    );
    $statement->execute(['token_hash' => hash('sha256', $plain_token)]);
    $row = $statement->fetch();
    return $row === false ? null : $row;
}

/**
 * Sets a new password with a reset link. The link is used up, the account's other reset links
 * are cancelled and its failed sign-ins are cleared, all in one transaction.
 * Returns ['account' => array] or ['error' => code].
 */
function reset_password(string $plain_token, string $password): array
{
    $password_error = check_new_password($password);
    if ($password_error !== null) {
        return ['error' => $password_error];
    }

    $database = get_database_connection();
    $database->beginTransaction();

    try {
        // Lock order matches request_password_reset (account row, then tokens) to avoid deadlocks.
        $statement = $database->prepare(
            "SELECT account_id FROM account_tokens WHERE token_hash = :token_hash AND purpose = 'password_reset'"
        );
        $statement->execute(['token_hash' => hash('sha256', $plain_token)]);
        $account_id = $statement->fetchColumn();
        if ($account_id === false) {
            $database->rollBack();
            return ['error' => 'RESET_TOKEN_INVALID'];
        }
        $database->prepare('SELECT id FROM accounts WHERE id = :id FOR UPDATE')->execute(['id' => $account_id]);

        // FOR UPDATE locks the token row so the same link cannot be used twice at the same time.
        $statement = $database->prepare(
            "SELECT t.id AS token_id, a.id, a.role, a.shop_id, a.branch_id, a.email, a.display_name_ar, a.display_name_en
               FROM account_tokens t
               JOIN accounts a ON a.id = t.account_id
              WHERE t.token_hash = :token_hash
                AND t.purpose = 'password_reset'
                AND t.used_at IS NULL
                AND t.expires_at > now()
                AND " . ACCOUNT_MAY_RESET_PASSWORD_SQL . "
              FOR UPDATE OF t"
        );
        $statement->execute(['token_hash' => hash('sha256', $plain_token)]);
        $account = $statement->fetch();

        if ($account === false) {
            $database->rollBack();
            return ['error' => 'RESET_TOKEN_INVALID'];
        }

        // A new hash (new salt) also changes the session fingerprint: every old session is signed out.
        $database->prepare('UPDATE accounts SET password_hash = :hash WHERE id = :id')
            ->execute(['hash' => password_hash($password, PASSWORD_DEFAULT), 'id' => $account['id']]);

        $database->prepare('UPDATE account_tokens SET used_at = now() WHERE id = :id')
            ->execute(['id' => $account['token_id']]);
        invalidate_password_reset_tokens($database, (int) $account['id']);

        clear_failed_logins($account['email']);
        log_activity($account, 'password_reset_completed', 'account', (string) $account['id']);

        $database->commit();
        return ['account' => $account];
    } catch (Throwable $error) {
        $database->rollBack();
        throw $error;
    }
}
