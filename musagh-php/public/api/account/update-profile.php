<?php
/*
 * POST /api/account/update-profile.php   (shop manager, own account only)
 * Updates the signed-in manager's name (Arabic / English), phone and sign-in email.
 *
 * body: { "name_ar": "...", "name_en": "...", "phone": "...", "email": "...", "current_password": "..." }
 *
 * - The account is ALWAYS the signed-in one (the session); no account id is read from the request.
 * - A new email needs the current password (5 wrong attempts in 15 minutes block it for this session), a valid
 *   address and one that no other account uses (case-insensitive, like sign-in). The app has no email-verification
 *   flow for an email change, so the new address is NOT reported as verified: the response says it changed, and a
 *   notice is sent to the OLD address so its owner learns about the change.
 * - Role, shop, permissions and account status are never changed here.
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/validation.php';
require_once __DIR__ . '/../../../src/mailer.php';

const PROFILE_PASSWORD_ATTEMPTS = 5;
const PROFILE_PASSWORD_WINDOW_SECONDS = 900;

require_post_method();
$account = require_signed_in_api();
require_valid_csrf_token();
if ($account['role'] !== 'manager') {
    send_json(['error' => 'FORBIDDEN'], 403);
}

$data = read_json_body();
$errors = [];
$names = read_bilingual_text($data, 'name_ar', 'name_en', $errors, true);
$phone = read_phone($data, 'phone', $errors, false);
$email = read_email($data, 'email', $errors, true);
send_validation_errors_if_any($errors);

$account_id = (int) $account['id'];
$old_email = (string) $account['email'];
$email_changed = $email !== strtolower($old_email);
$database = get_database_connection();

if ($email_changed) {
    $now = time();
    $failures = array_values(array_filter($_SESSION['profile_password_failures'] ?? [], fn ($at) => $at > $now - PROFILE_PASSWORD_WINDOW_SECONDS));
    if (count($failures) >= PROFILE_PASSWORD_ATTEMPTS) {
        send_json(['error' => 'TOO_MANY_ATTEMPTS'], 429);
    }
    $password = is_string($data['current_password'] ?? null) ? $data['current_password'] : '';
    if ($password === '') {
        send_json(['error' => 'VALIDATION', 'fields' => ['current_password' => 'required']], 422);
    }
    $hash = get_stored_password_hash($account_id);
    if ($hash === null || !password_verify($password, $hash)) {
        $failures[] = $now;
        $_SESSION['profile_password_failures'] = $failures;
        log_activity($account, 'profile_email_change_refused', 'account', (string) $account_id);
        send_json(['error' => 'WRONG_PASSWORD', 'fields' => ['current_password' => 'wrong_password']], 403);
    }
    unset($_SESSION['profile_password_failures']);
    $taken = $database->prepare('SELECT 1 FROM accounts WHERE lower(email) = lower(:email) AND id <> :id');
    $taken->execute(['email' => $email, 'id' => $account_id]);
    if ($taken->fetchColumn() !== false) {
        send_json(['error' => 'EMAIL_TAKEN', 'fields' => ['email' => 'duplicate']], 409);
    }
}

$changed = array_keys(array_filter([
    'name' => $names['ar'] !== (string) $account['display_name_ar'] || $names['en'] !== (string) $account['display_name_en'],
    'phone' => $phone !== (string) ($account['phone'] ?? ''),
    'email' => $email_changed,
]));
if ($changed === []) {
    send_json(['changed' => [], 'account' => ['name_ar' => $names['ar'], 'name_en' => $names['en'], 'phone' => $phone, 'email' => $old_email]]);
}

try {
    // WHERE id = the session's account AND role = manager: nothing else can be touched by this request
    $update = $database->prepare(
        "UPDATE accounts SET display_name_ar = :ar, display_name_en = :en, phone = :phone, email = :email
          WHERE id = :id AND role = 'manager'"
    );
    $update->execute(['ar' => $names['ar'], 'en' => $names['en'], 'phone' => $phone,
        'email' => $email_changed ? $email : $old_email, 'id' => $account_id]);
} catch (PDOException $error) {
    if (is_unique_violation($error, 'accounts_email_unique')) {
        send_json(['error' => 'EMAIL_TAKEN', 'fields' => ['email' => 'duplicate']], 409);
    }
    throw $error;
}

log_activity($account, 'profile_updated', 'account', (string) $account_id);

$notice_sent = false;
if ($email_changed) {
    try {
        send_email($old_email, 'Musagh: sign-in email changed / تم تغيير بريد الدخول',
            "تم تغيير بريد الدخول لحسابك في مُصاغ إلى: {$email}\nإذا لم تقم بهذا التغيير، تواصل مع إدارة المنصة فورًا.\n\n"
            . "The sign-in email of your Musagh account was changed to: {$email}\nIf you did not make this change, contact the platform administration at once.\n");
        $notice_sent = true;
    } catch (Throwable $error) {
        error_log('profile email notice failed: ' . $error->getMessage());
    }
}

send_json([
    'changed' => $changed,
    'old_email_notified' => $notice_sent,
    'account' => ['name_ar' => $names['ar'], 'name_en' => $names['en'], 'phone' => $phone, 'email' => $email_changed ? $email : $old_email],
]);
