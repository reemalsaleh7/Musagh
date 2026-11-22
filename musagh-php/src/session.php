<?php
/*
 * Secure PHP sessions and CSRF protection.
 *
 * The session stores only the account ID. The account is re-loaded from the database
 * on every request, so disabling an account or changing its permissions takes effect at once.
 */

require_once __DIR__ . '/database.php';

const SESSION_IDLE_TIMEOUT_SECONDS = 2 * 60 * 60;       // Sign out after 2 hours without activity
const SESSION_ABSOLUTE_TIMEOUT_SECONDS = 12 * 60 * 60;  // Sign out 12 hours after sign-in

function start_secure_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $is_https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

    ini_set('session.use_strict_mode', '1');   // Reject session IDs the server did not create
    ini_set('session.use_only_cookies', '1');
    session_name('musagh_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $is_https,
        'httponly' => true,                    // JavaScript cannot read the session cookie
        'samesite' => 'Lax',
    ]);
    session_start();

    end_session_if_expired();
}

function end_session_if_expired(): void
{
    if (!isset($_SESSION['account_id'])) {
        return;
    }

    $now = time();
    $idle_too_long = $now - ($_SESSION['last_activity_at'] ?? 0) > SESSION_IDLE_TIMEOUT_SECONDS;
    $signed_in_too_long = $now - ($_SESSION['signed_in_at'] ?? 0) > SESSION_ABSOLUTE_TIMEOUT_SECONDS;

    if ($idle_too_long || $signed_in_too_long) {
        sign_out_current_session();
        return;
    }

    $_SESSION['last_activity_at'] = $now;
}

function sign_in_session(int $account_id): void
{
    session_regenerate_id(true);               // New session ID after sign-in (prevents session fixation)
    $_SESSION['account_id'] = $account_id;
    $_SESSION['password_fingerprint'] = get_password_fingerprint(get_stored_password_hash($account_id));
    $_SESSION['signed_in_at'] = time();
    $_SESSION['last_activity_at'] = time();
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/** A one-way fingerprint of the stored password hash, kept in the session (never the hash itself). */
function get_password_fingerprint(?string $password_hash): string
{
    return hash('sha256', 'musagh-session|' . (string) $password_hash);
}

function get_stored_password_hash(int $account_id): ?string
{
    $statement = get_database_connection()->prepare('SELECT password_hash FROM accounts WHERE id = :id');
    $statement->execute(['id' => $account_id]);
    $hash = $statement->fetchColumn();
    return is_string($hash) ? $hash : null;
}

function sign_out_current_session(): void
{
    // A customer display paired with this session stops working at once (logout, expiry or lost access)
    if (!empty($_SESSION['customer_display_key'])) {
        get_database_connection()->prepare(
            'UPDATE customer_display_sessions SET revoked_at = now() WHERE cashier_key_hash = :key AND revoked_at IS NULL'
        )->execute(['key' => hash('sha256', $_SESSION['customer_display_key'])]);
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $cookie = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 3600,
            'path'     => $cookie['path'],
            'secure'   => $cookie['secure'],
            'httponly' => $cookie['httponly'],
            'samesite' => $cookie['samesite'],
        ]);
    }
    session_destroy();
}

/* ---------- CSRF protection ---------- */

/** Returns this session's CSRF token, creating one if needed. Pages put it in a <meta> tag. */
function get_csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/** Every state-changing API request must send the token in the X-CSRF-Token header. */
function require_valid_csrf_token(): void
{
    $sent_token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $expected_token = $_SESSION['csrf_token'] ?? '';

    if ($expected_token === '' || !hash_equals($expected_token, $sent_token)) {
        send_json(['error' => 'CSRF_INVALID'], 403);
    }
}

/* ---------- Current account ---------- */

/**
 * Loads the signed-in account with its shop and branch status.
 * Returns null when nobody is signed in or the account may no longer use the system.
 */
function get_signed_in_account(): ?array
{
    static $account = false;   // false = not loaded yet

    if ($account !== false) {
        return $account;
    }

    $account = null;
    $account_id = $_SESSION['account_id'] ?? null;
    if ($account_id === null) {
        return null;
    }

    $statement = get_database_connection()->prepare(
        'SELECT a.*, s.status AS shop_status, b.is_active AS branch_is_active
           FROM accounts a
           LEFT JOIN shops s ON s.id = a.shop_id
           LEFT JOIN branches b ON b.id = a.branch_id
          WHERE a.id = :id'
    );
    $statement->execute(['id' => $account_id]);
    $row = $statement->fetch();

    // A changed password (e.g. a password reset) signs out every session created before the change.
    $fingerprint_matches = $row !== false && hash_equals(
        get_password_fingerprint($row['password_hash']),
        (string) ($_SESSION['password_fingerprint'] ?? '')
    );

    if ($row === false || !$fingerprint_matches || !account_may_sign_in($row)) {
        sign_out_current_session();
        return null;
    }

    $account = $row;
    return $account;
}

/** Account, shop and branch must all be active. */
function account_may_sign_in(array $account): bool
{
    if ($account['status'] !== 'active') {
        return false;
    }
    if ($account['role'] === 'admin') {
        return true;
    }
    if ($account['shop_status'] !== 'active') {
        return false;
    }
    if ($account['role'] === 'branch' && !$account['branch_is_active']) {
        return false;
    }
    return true;
}
