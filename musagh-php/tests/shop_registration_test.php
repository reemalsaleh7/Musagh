<?php
/*
 * Registering a shop (src/shops.php register_shop, public/api/admin/register-shop.php):
 *   - the registration and the invitation email are separate results: a mail failure AFTER the shop was saved returns
 *     the registration with invitation_sent = false (no error, nothing rolled back, the activation link stays valid);
 *   - the same request again (same request_key: double click, timeout, retry after an error) returns the FIRST
 *     registration (duplicate = true): no second shop, subscription, invoice, document number or email;
 *   - a really different registration with a used CR number or manager email is still refused, and saves nothing;
 *   - unfinished billing settings refuse a paid registration with BILLING_NOT_CONFIGURED (nothing saved);
 *   - "Resend activation" reports a mail failure as INVITE_EMAIL_FAILED (the new link is saved).
 *
 * ISOLATED TEST DATABASE ONLY (name contains "test", billing migration 009 applied). Runs the app's functions directly.
 *   C:\xampp\php\php.exe musagh-php/tests/shop_registration_test.php
 * Mail: a temporary config file (MUSAGH_CONFIG_FILE) switches between the outbox and an SMTP setup without a host, like a
 * server whose email is not finished. Creates TEST-REG2-* shops, @musagh-test.invalid accounts, a temporary priced plan;
 * removes all of it and puts the billing settings and document counters back exactly as they were.
 */

require_once __DIR__ . '/test_helpers.php';
require_once __DIR__ . '/../src/database.php';
require_once __DIR__ . '/../src/shops.php';
require_once __DIR__ . '/../src/accounts.php';
require_once __DIR__ . '/../src/subscription_billing.php';

date_default_timezone_set('Asia/Bahrain');
$database = get_database_connection();
$name = (string) $database->query('SELECT current_database()')->fetchColumn();
if (!str_contains($name, 'test') || !billing_schema_ready()) {
    fwrite(STDERR, "Refusing to run: '{$name}' is not a test database with the billing migration.\n");
    exit(2);
}

$suffix = bin2hex(random_bytes(4));
$base_config = getenv('MUSAGH_CONFIG_FILE') ?: __DIR__ . '/../config/config.local.php';
$folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'musagh-reg-test-' . $suffix;
mkdir($folder, 0700);

/** Uses a config whose mail is 'outbox' (works) or 'smtp' without a host (fails like an unfinished server). */
function use_mail(string $folder, string $base_config, string $mode): void
{
    $file = $folder . DIRECTORY_SEPARATOR . $mode . '.php';
    $mail = $mode === 'broken' ? "['mode' => 'smtp', 'from_address' => '', 'smtp' => ['host' => '']]" : "['mode' => 'outbox']";
    file_put_contents($file, '<?php $c = require ' . var_export($base_config, true) . "; \$c['mail'] = {$mail}; return \$c;");
    putenv('MUSAGH_CONFIG_FILE=' . $file);
}

function counts(PDO $db, string $cr): array
{
    $shop = "SELECT id FROM shops WHERE cr_number = " . $db->quote($cr);
    return [
        'shops'    => (int) $db->query("SELECT COUNT(*) FROM shops WHERE cr_number = " . $db->quote($cr))->fetchColumn(),
        'subs'     => (int) $db->query("SELECT COUNT(*) FROM subscriptions WHERE shop_id IN ({$shop})")->fetchColumn(),
        'invoices' => (int) $db->query("SELECT COUNT(*) FROM subscription_invoices i JOIN subscriptions x ON x.id = i.subscription_id WHERE x.shop_id IN ({$shop})")->fetchColumn(),
        'managers' => (int) $db->query("SELECT COUNT(*) FROM accounts WHERE role = 'manager' AND shop_id IN ({$shop})")->fetchColumn(),
    ];
}

function attempt(callable $operation): array
{
    try {
        return ['result' => $operation()];
    } catch (BillingError $error) {
        return ['error' => $error->getMessage(), 'fields' => $error->fields];
    } catch (PDOException $error) {
        return ['error' => is_unique_violation($error, 'shops_cr_number_key') ? 'CR_TAKEN'
            : (is_unique_violation($error, 'accounts_email_unique') ? 'EMAIL_TAKEN' : 'PDO ' . $error->getCode())];
    } catch (Throwable $error) {
        return ['error' => get_class($error) . ': ' . $error->getMessage()];
    }
}

function registration(string $suffix, string $label, int $version_id, string $key): array
{
    return [
        'name' => ['ar' => 'محل اختبار ' . $label, 'en' => 'Test shop ' . $label], 'cr_number' => 'TEST-REG2-' . $label . '-' . $suffix,
        'address' => ['ar' => '', 'en' => ''], 'phone' => '+973 1700 0000', 'shop_email' => '',
        'manager_name' => ['ar' => 'مدير', 'en' => 'Manager'], 'manager_email' => 'reg2-' . strtolower($label) . '-' . $suffix . TEST_EMAIL_DOMAIN,
        'manager_phone' => '', 'request_key' => $key,
        'period' => ['complimentary' => false, 'complimentary_reason' => '', 'plan_version_id' => $version_id, 'billing_cycle' => 'monthly',
                     'cycles' => 1, 'start_date' => '', 'discount_fils' => 0, 'discount_reason' => ''],
    ];
}

$settings_before = $database->query('SELECT * FROM subscription_billing_settings WHERE id = 1')->fetch();
$counters_before = $database->query('SELECT series, last_number FROM subscription_document_counters')->fetchAll(PDO::FETCH_KEY_PAIR);
$plan_code = 'treg_' . $suffix;
$saved_env = getenv('MUSAGH_CONFIG_FILE');
try {
    // A temporary priced plan and finished billing settings (only what is missing is filled)
    $statement = $database->prepare('INSERT INTO subscription_plans (code) VALUES (:code) RETURNING id');
    $statement->execute(['code' => $plan_code]);
    $plan_id = (int) $statement->fetchColumn();
    $statement = $database->prepare("INSERT INTO subscription_plan_versions (plan_id, version, name_ar, name_en, monthly_price_fils, annual_price_fils,
            max_branches, max_users, modules) VALUES (:plan, 1, 'باقة اختبار', 'Test plan', 25000, 250000, 10, 100, CAST(:modules AS jsonb)) RETURNING id");
    $statement->execute(['plan' => $plan_id, 'modules' => json_encode(['reports' => true, 'insights' => true, 'transfers' => true, 'customer_display' => true])]);
    $version_id = (int) $statement->fetchColumn();
    $database->exec("UPDATE subscription_billing_settings SET company_name_ar = CASE WHEN btrim(company_name_ar) = '' THEN 'اختبار' ELSE company_name_ar END,
        company_name_en = CASE WHEN btrim(company_name_en) = '' THEN 'Test' ELSE company_name_en END, tax_mode = COALESCE(tax_mode, 'none'),
        access_enforcement = CASE WHEN access_enforcement = 'not_configured' THEN 'warn_only' ELSE access_enforcement END WHERE id = 1");
    $statement = $database->prepare("INSERT INTO accounts (role, display_name_ar, display_name_en, email, password_hash, status)
        VALUES ('admin', 'مدير اختبار', 'Test admin', :email, 'x', 'active') RETURNING *");
    $statement->execute(['email' => 'reg2-admin-' . $suffix . TEST_EMAIL_DOMAIN]);
    $admin = $statement->fetch();

    echo "Email fails after the shop is saved (SMTP not finished)\n";
    use_mail($folder, $base_config, 'broken');
    $key = 'reg-' . bin2hex(random_bytes(16));
    $a = registration($suffix, 'A', $version_id, $key);
    $first = attempt(fn () => register_shop($admin, $a));
    $r = $first['result'] ?? [];
    $after_first = counts($database, $a['cr_number']);
    check('the registration succeeds (no error) even though the email failed', isset($first['result']));
    check('... and says so: invitation_sent = false, duplicate = false', ($r['invitation_sent'] ?? null) === false && ($r['duplicate'] ?? null) === false);
    check('the shop is saved once, pending activation, with one paid period, one invoice and one invited manager',
        $after_first === ['shops' => 1, 'subs' => 1, 'invoices' => 1, 'managers' => 1]
        && $database->query('SELECT status FROM shops WHERE id = ' . (int) ($r['shop_id'] ?? 0))->fetchColumn() === 'pending_activation'
        && $database->query("SELECT status FROM accounts WHERE role = 'manager' AND shop_id = " . (int) ($r['shop_id'] ?? 0))->fetchColumn() === 'invited');
    check('the activation link was saved (valid, unused): it can be resent later',
        (int) $database->query("SELECT COUNT(*) FROM account_tokens WHERE account_id = " . (int) ($r['manager_id'] ?? 0)
            . " AND purpose = 'activation' AND used_at IS NULL AND expires_at > now()")->fetchColumn() === 1);
    $counters_mid = $database->query('SELECT series, last_number FROM subscription_document_counters')->fetchAll(PDO::FETCH_KEY_PAIR);

    echo "The same request again (retry after the error, double click)\n";
    $again = attempt(fn () => register_shop($admin, $a));
    $g = $again['result'] ?? [];
    check('no error: the first registration is returned (duplicate = true, same shop and invoice)',
        ($g['duplicate'] ?? null) === true && ($g['shop_id'] ?? 0) === ($r['shop_id'] ?? -1)
        && ($g['subscription']['invoice_id'] ?? 0) === ($r['subscription']['invoice_id'] ?? -1));
    check('no email is attempted again (invitation_sent = null)', array_key_exists('invitation_sent', $g) && $g['invitation_sent'] === null);
    check('nothing new: still one shop, one period, one invoice, one manager', counts($database, $a['cr_number']) === $after_first);
    check('no invoice or document number was used up by the retry',
        $database->query('SELECT series, last_number FROM subscription_document_counters')->fetchAll(PDO::FETCH_KEY_PAIR) == $counters_mid);

    echo "A really different registration with used values\n";
    $b = registration($suffix, 'B', $version_id, 'reg-' . bin2hex(random_bytes(16)));
    $taken_cr = attempt(fn () => register_shop($admin, ['cr_number' => $a['cr_number']] + $b));
    check('the same CR number on a new request: CR_TAKEN', ($taken_cr['error'] ?? '') === 'CR_TAKEN');
    $taken_email = attempt(fn () => register_shop($admin, ['manager_email' => $a['manager_email'], 'request_key' => 'reg-' . bin2hex(random_bytes(16))] + $b));
    check('the same manager email on a new request: EMAIL_TAKEN', ($taken_email['error'] ?? '') === 'EMAIL_TAKEN');
    check('... and nothing of them was saved (no shop, account or invoice)',
        counts($database, $b['cr_number'])['shops'] === 0 && counts($database, $a['cr_number']) === $after_first
        && (int) $database->query("SELECT COUNT(*) FROM accounts WHERE lower(email) = " . $database->quote($b['manager_email']))->fetchColumn() === 0);

    echo "Email works\n";
    use_mail($folder, $base_config, 'outbox');
    $ok = attempt(fn () => register_shop($admin, $b));
    check('registered and the invitation sent: invitation_sent = true', ($ok['result']['invitation_sent'] ?? null) === true
        && counts($database, $b['cr_number']) === ['shops' => 1, 'subs' => 1, 'invoices' => 1, 'managers' => 1]);

    echo "Billing settings not finished\n";
    $database->exec("UPDATE subscription_billing_settings SET access_enforcement = 'not_configured' WHERE id = 1");
    $c = registration($suffix, 'C', $version_id, 'reg-' . bin2hex(random_bytes(16)));
    $refused = attempt(fn () => register_shop($admin, $c));
    check('a paid registration is refused with BILLING_NOT_CONFIGURED and the missing setting named',
        ($refused['error'] ?? '') === 'BILLING_NOT_CONFIGURED' && str_contains((string) ($refused['fields']['settings'] ?? ''), 'access_policy_not_decided'));
    check('... and nothing was saved (the shop is not half registered)', counts($database, $c['cr_number'])['shops'] === 0
        && (int) $database->query("SELECT COUNT(*) FROM accounts WHERE lower(email) = " . $database->quote($c['manager_email']))->fetchColumn() === 0);
    $database->exec("UPDATE subscription_billing_settings SET access_enforcement = 'warn_only' WHERE id = 1");

    echo "Resend activation when the email fails\n";
    use_mail($folder, $base_config, 'broken');
    $manager = find_account_by_id((int) $r['manager_id']);
    $resent = attempt(fn () => resend_activation($admin, $manager));
    check('reported as INVITE_EMAIL_FAILED (not a generic server error)', str_starts_with($resent['error'] ?? '', 'ActivationEmailError: INVITE_EMAIL_FAILED'));
    check('... the account stays invited with one new valid link',
        find_account_by_id((int) $r['manager_id'])['status'] === 'invited'
        && (int) $database->query("SELECT COUNT(*) FROM account_tokens WHERE account_id = " . (int) $r['manager_id']
            . " AND purpose = 'activation' AND used_at IS NULL AND expires_at > now()")->fetchColumn() === 1);
} finally {
    putenv($saved_env === false ? 'MUSAGH_CONFIG_FILE' : 'MUSAGH_CONFIG_FILE=' . $saved_env);
    $shops = "SELECT id FROM shops WHERE cr_number LIKE 'TEST-REG2-%-{$suffix}'";
    $accounts = "SELECT id FROM accounts WHERE shop_id IN ({$shops}) OR email LIKE 'reg2-%-{$suffix}" . TEST_EMAIL_DOMAIN . "'";
    foreach (["DELETE FROM subscription_events WHERE subscription_id IN (SELECT id FROM subscriptions WHERE shop_id IN ({$shops}))",
              "DELETE FROM subscription_notices WHERE shop_id IN ({$shops})",
              "DELETE FROM subscription_invoices WHERE subscription_id IN (SELECT id FROM subscriptions WHERE shop_id IN ({$shops}))",
              "DELETE FROM subscriptions WHERE shop_id IN ({$shops})", "DELETE FROM account_tokens WHERE account_id IN ({$accounts})",
              "DELETE FROM notifications WHERE account_id IN ({$accounts}) OR shop_id IN ({$shops})",
              "DELETE FROM activity_log WHERE account_id IN ({$accounts}) OR shop_id IN ({$shops})",
              "DELETE FROM invoice_counters WHERE shop_id IN ({$shops})", "DELETE FROM shop_settings WHERE shop_id IN ({$shops})",
              "DELETE FROM accounts WHERE id IN ({$accounts})", "DELETE FROM shops WHERE id IN ({$shops})",
              "DELETE FROM subscription_plan_versions WHERE plan_id IN (SELECT id FROM subscription_plans WHERE code = " . $database->quote($plan_code) . ")",
              "DELETE FROM subscription_plans WHERE code = " . $database->quote($plan_code)] as $sql) {
        $database->exec($sql);
    }
    $columns = array_keys($settings_before);
    $database->prepare('UPDATE subscription_billing_settings SET ' . implode(', ', array_map(fn ($c) => "$c = :$c", $columns)) . ' WHERE id = 1')
        ->execute($settings_before);
    foreach ($database->query('SELECT series FROM subscription_document_counters')->fetchAll(PDO::FETCH_COLUMN) as $series) {
        if (array_key_exists($series, $counters_before)) {
            $database->prepare('UPDATE subscription_document_counters SET last_number = :n WHERE series = :s')->execute(['n' => $counters_before[$series], 's' => $series]);
        } else {
            $database->prepare('DELETE FROM subscription_document_counters WHERE series = :s')->execute(['s' => $series]);
        }
    }
    array_map('unlink', glob($folder . DIRECTORY_SEPARATOR . '*.php'));
    @rmdir($folder);
}

echo "Cleanup\n";
check('test shops, accounts and the test plan were removed',
    (int) $database->query("SELECT COUNT(*) FROM shops WHERE cr_number LIKE 'TEST-REG2-%-{$suffix}'")->fetchColumn() === 0
    && (int) $database->query("SELECT COUNT(*) FROM accounts WHERE email LIKE 'reg2-%-{$suffix}" . TEST_EMAIL_DOMAIN . "'")->fetchColumn() === 0
    && (int) $database->query("SELECT COUNT(*) FROM subscription_plans WHERE code = " . $database->quote($plan_code))->fetchColumn() === 0);
check('billing settings and document counters are back as they were',
    $database->query('SELECT * FROM subscription_billing_settings WHERE id = 1')->fetch() == $settings_before
    && $database->query('SELECT series, last_number FROM subscription_document_counters')->fetchAll(PDO::FETCH_KEY_PAIR) == $counters_before);
print_summary_and_exit();
