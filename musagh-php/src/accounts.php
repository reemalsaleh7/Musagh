<?php
/*
 * Who may manage which account, and re-sending activation links.
 *
 *   Platform administrator -> manager accounts (of any shop)
 *   Shop manager           -> branch accounts of their own shop
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/activity.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/mailer.php';

function find_account_by_id(int $account_id): ?array
{
    $statement = get_database_connection()->prepare('SELECT * FROM accounts WHERE id = :id');
    $statement->execute(['id' => $account_id]);
    $row = $statement->fetch();
    return $row === false ? null : $row;
}

function can_manage_account(array $actor, array $target): bool
{
    if ($actor['role'] === 'admin') {
        return $target['role'] === 'manager';
    }
    if ($actor['role'] === 'manager') {
        return $target['role'] === 'branch' && (int) $target['shop_id'] === (int) $actor['shop_id'];
    }
    return false;
}

/**
 * Cancels earlier unused activation links and sends a new one.
 * Returns the new plain token, or null when the account is not waiting for activation.
 */
function resend_activation(array $actor, array $target): ?string
{
    if ($target['status'] !== 'invited' || shop_is_closed($target['shop_id'])) {
        return null;
    }

    $database = get_database_connection();
    $database->beginTransaction();
    try {
        $database->prepare(
            "UPDATE account_tokens SET expires_at = now()
              WHERE account_id = :account_id AND purpose = 'activation' AND used_at IS NULL AND expires_at > now()"
        )->execute(['account_id' => $target['id']]);

        $token = create_activation_token((int) $target['id']);
        log_activity($actor, 'activation_resent', 'account', (string) $target['id'], $target['email']);
        $database->commit();
    } catch (Throwable $error) {
        $database->rollBack();
        throw $error;
    }

    try {
        send_activation_email($target['email'], $target['display_name_ar'], $token);
    } catch (Throwable $error) {
        // The new link is saved; only the email failed. Logged on the server (no password), reported clearly.
        error_log('Musagh: activation email to account ' . (int) $target['id'] . ' failed: ' . $error->getMessage());
        throw new ActivationEmailError('INVITE_EMAIL_FAILED', 0, $error);
    }
    return $token;
}

/** The activation email could not be sent (the account and its new link are saved). */
class ActivationEmailError extends RuntimeException
{
}

/** True when the account's shop is suspended or its registration was cancelled (no new activation links). */
function shop_is_closed($shop_id): bool
{
    if ($shop_id === null) {
        return false;
    }
    $statement = get_database_connection()->prepare("SELECT status IN ('suspended', 'cancelled') FROM shops WHERE id = :id");
    $statement->execute(['id' => $shop_id]);
    return $statement->fetchColumn() === true;
}

/**
 * Local development only: when emails go to the outbox (no real mail server),
 * the API also returns the activation link so it can be opened directly.
 * With a real mail mode this returns null and the link is only in the email.
 */
function get_development_activation_link(?string $token): ?string
{
    $config = load_config();
    if ($token === null || ($config['mail']['mode'] ?? 'outbox') !== 'outbox') {
        return null;
    }
    return get_app_base_url() . '/activate.php?token=' . $token;
}
