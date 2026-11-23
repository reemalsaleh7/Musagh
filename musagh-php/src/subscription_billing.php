<?php
/*
 * Platform subscription billing (separate from the shops' jewellery sales).
 *
 *   Plans       subscription_plans + subscription_plan_versions. Editing a plan adds a version; a subscription keeps
 *               the version it was agreed with. Prices and limits may be NULL = not configured (never treated as 0).
 *   Periods     subscriptions rows (see subscriptions.php for coverage). A new or renewed period stores its plan
 *               version, billing cycle, list price, discount (with reason) and agreed price.
 *   Invoices    one per priced period: subscription_invoices, numbered SINV-YYYY-000001, with company / shop snapshots.
 *   Payments    subscription_payments: manual payments (receipt SRCT-...), and linked reversals / refunds (credit note
 *               SCRN-...). Nothing posted is ever edited or deleted. Overpayments are refused (no credit balance).
 *   Status      payment status of an invoice is DERIVED from its total and its payment rows:
 *               paid, partial, unpaid, overdue (unpaid after the due date), void.
 *   Access      access_state(): full / grace / restricted, from coverage, overdue invoices and the configured policy.
 *   History     subscription_events (actor, time, reason, effective date) plus the general activity log.
 *
 * All money is whole fils (3 decimals). Dates are Bahrain dates (get_today()).
 * Older periods (before this module) have no price: their money fields are NULL and they are shown as "unknown".
 * No payment gateway: every payment is recorded by an administrator after it was received outside the app.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/money.php';
require_once __DIR__ . '/activity.php';
require_once __DIR__ . '/shops.php';
require_once __DIR__ . '/subscriptions.php';

const BILLING_CYCLES = ['monthly', 'annual'];
const BILLING_MAX_CYCLES = ['monthly' => 36, 'annual' => 5];
const PAYMENT_METHODS = ['cash', 'bank_transfer', 'card_terminal', 'cheque', 'other'];
const ACCESS_ENFORCEMENT = ['not_configured', 'warn_only', 'restrict'];
const PAYMENT_STATUSES = ['paid', 'partial', 'unpaid', 'overdue', 'complimentary', 'no_invoice', 'unknown'];
/*
 * Modules a plan version can switch on or off. These are ENFORCED on the server (account_can() and the customer
 * display endpoints). A version with modules = NULL ("not configured") switches nothing off. A module missing from a
 * configured version is ON (so a module added later never breaks older agreements). The plan "features" list is
 * descriptive text only and is never enforced.
 *   module            capability / endpoints it controls
 *   reports           'reports'   (stock and sales reports, exports)
 *   insights          'insights'  (insights page)
 *   transfers         'transfer'  (transfers between branches)
 *   customer_display  customer display open / claim / cashier APIs
 *   branch_comparison the "by branch" sections of the inventory and sales reports, and their CSV exports
 *
 * Account model (no per-user pricing): one manager account per shop (created with the shop) and at most one shared
 * account per branch (unique index accounts_one_per_branch). A plan limits ACTIVE BRANCHES; the number of accounts follows
 * from it. Plan versions saved from now on have no user limit (max_users NULL); an older version that has one keeps it.
 */
const PLAN_MODULES = ['reports', 'insights', 'transfers', 'customer_display', 'branch_comparison'];
const PLAN_MODULE_CAPABILITIES = ['reports' => 'reports', 'insights' => 'insights', 'transfer' => 'transfers'];
const COMPLIMENTARY_REASON_MIN = 5;

class BillingError extends RuntimeException
{
    public array $fields;

    public function __construct(string $code, array $fields = [], public int $http_status = 409)
    {
        parent::__construct($code);
        $this->fields = $fields;
    }
}

/**
 * Billing pages and APIs call this first: before migration 009 they answer "database update required" (503)
 * with the command to run, instead of an error.
 */
function require_billing_schema(bool $is_api): void
{
    if (billing_schema_ready()) {
        return;
    }
    if ($is_api) {
        send_json(['error' => 'SCHEMA_UPDATE_REQUIRED'], 503);
    }
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><title>Musagh</title><body style="font-family:sans-serif;max-width:40rem;margin:3rem auto;line-height:1.6">'
        . '<h1>تحديث قاعدة البيانات مطلوب · Database update required</h1>'
        . '<p dir="rtl">ميزة فوترة الاشتراكات تحتاج تطبيق التحديث 009 على قاعدة البيانات. خذ نسخة احتياطية ثم شغّل database/migrate.php (راجع docs/subscription-billing.md).</p>'
        . '<p>Subscription billing needs migration 009. Take a backup, then run database/migrate.php (see docs/subscription-billing.md).</p></body>';
    exit;
}

/* ---------- Settings ---------- */

function get_billing_settings(?PDO $database = null): array
{
    $database ??= get_database_connection();
    $row = $database->query('SELECT * FROM subscription_billing_settings WHERE id = 1')->fetch();
    if ($row === false) {
        throw new RuntimeException('subscription_billing_settings is missing: run database/migrate.php');
    }
    $row['reminder_days'] = parse_int_array((string) $row['reminder_days']);
    return $row;
}

/** "{30,7,1}" (PostgreSQL array) -> [30, 7, 1] */
function parse_int_array(string $text): array
{
    $values = array_filter(explode(',', trim($text, '{}')), 'strlen');
    return array_values(array_map('intval', $values));
}

/** What is still missing before invoices can be issued: [] when ready. */
function billing_configuration_gaps(array $settings): array
{
    $gaps = [];
    if ($settings['tax_mode'] === null) {
        $gaps[] = 'tax_not_configured';
    } elseif ($settings['tax_mode'] === 'vat' && $settings['tax_rate_bp'] === null) {
        $gaps[] = 'tax_rate_missing';
    }
    if (trim($settings['company_name_en']) === '' || trim($settings['company_name_ar']) === '') {
        $gaps[] = 'company_name_missing';
    }
    // A paid period sold while the access policy is undecided would never be restricted for non-payment:
    // the owner must choose (warn only or restrict) before any invoice. Existing access is not affected.
    if ($settings['access_enforcement'] === 'not_configured') {
        $gaps[] = 'access_policy_not_decided';
    }
    return $gaps;
}

function save_billing_settings(array $admin, array $input): array
{
    $database = get_database_connection();
    $database->beginTransaction();
    try {
        $before = $database->query('SELECT * FROM subscription_billing_settings WHERE id = 1 FOR UPDATE')->fetch();
        $database->prepare(
            'UPDATE subscription_billing_settings SET company_name_ar = :company_name_ar, company_name_en = :company_name_en,
                    company_cr_number = :company_cr_number, company_vat_number = :company_vat_number,
                    company_address_ar = :company_address_ar, company_address_en = :company_address_en,
                    company_phone = :company_phone, company_email = :company_email, tax_mode = :tax_mode, tax_rate_bp = :tax_rate_bp,
                    payment_terms_days = :payment_terms_days, grace_days = :grace_days, access_enforcement = :access_enforcement,
                    reminder_days = CAST(:reminder_days AS integer[]), updated_at = now(), updated_by = :admin
              WHERE id = 1'
        )->execute([
            'company_name_ar' => $input['company_name_ar'], 'company_name_en' => $input['company_name_en'],
            'company_cr_number' => $input['company_cr_number'], 'company_vat_number' => $input['company_vat_number'],
            'company_address_ar' => $input['company_address_ar'], 'company_address_en' => $input['company_address_en'],
            'company_phone' => $input['company_phone'], 'company_email' => $input['company_email'],
            'tax_mode' => $input['tax_mode'], 'tax_rate_bp' => $input['tax_mode'] === 'vat' ? $input['tax_rate_bp'] : null,
            'payment_terms_days' => $input['payment_terms_days'], 'grace_days' => $input['grace_days'],
            'access_enforcement' => $input['access_enforcement'],
            'reminder_days' => '{' . implode(',', $input['reminder_days']) . '}', 'admin' => $admin['id'],
        ]);
        $changes = [];
        foreach (['tax_mode', 'tax_rate_bp', 'payment_terms_days', 'grace_days', 'access_enforcement'] as $field) {
            $new = $field === 'tax_rate_bp' && $input['tax_mode'] !== 'vat' ? null : $input[$field];
            if ((string) $before[$field] !== (string) $new) {
                $changes[] = $field . ': ' . ($before[$field] ?? '—') . ' → ' . ($new ?? '—');
            }
        }
        log_activity($admin, 'billing_settings_updated', 'billing_settings', '1', $changes === [] ? 'company details' : implode('; ', $changes));
        $database->commit();
    } catch (Throwable $error) {
        $database->rollBack();
        throw $error;
    }
    return get_billing_settings();
}

/* ---------- Plans ---------- */

/** Every plan with its newest version and how many periods use it. */
function list_plans(bool $include_archived = true): array
{
    $rows = get_database_connection()->query(
        "SELECT p.id, p.code, p.status, p.created_at, p.archived_at, v.id AS version_id, v.version, v.name_ar, v.name_en, v.features,
                v.max_branches, v.max_users, v.monthly_price_fils, v.annual_price_fils, v.modules, v.note, v.created_at AS version_created_at,
                (SELECT COUNT(*) FROM subscriptions s WHERE s.plan = p.code) AS period_count,
                (SELECT COUNT(*) FROM subscription_plan_versions x WHERE x.plan_id = p.id) AS version_count
           FROM subscription_plans p
           JOIN subscription_plan_versions v ON v.plan_id = p.id
                AND v.version = (SELECT MAX(version) FROM subscription_plan_versions WHERE plan_id = p.id)
          ORDER BY p.status, p.id"
    )->fetchAll();
    $plans = [];
    foreach ($rows as $row) {
        if (!$include_archived && $row['status'] !== 'active') {
            continue;
        }
        $row['features'] = json_decode($row['features'], true) ?: [];
        $plans[] = normalize_plan_row($row);
    }
    return $plans;
}

function normalize_plan_row(array $row): array
{
    foreach (['max_branches', 'max_users', 'monthly_price_fils', 'annual_price_fils'] as $field) {
        $row[$field] = $row[$field] === null ? null : (int) $row[$field];
    }
    $row['modules'] = normalize_plan_modules($row['modules'] ?? null);
    return $row;
}

/** modules: NULL = not configured (nothing switched off); otherwise every known module as true / false */
function normalize_plan_modules(mixed $value): ?array
{
    $modules = $value === null ? null : (is_array($value) ? $value : json_decode((string) $value, true));
    return is_array($modules) ? array_combine(PLAN_MODULES, array_map(fn ($m) => ($modules[$m] ?? true) !== false, PLAN_MODULES)) : null;
}

function list_plan_versions(int $plan_id): array
{
    $statement = get_database_connection()->prepare(
        'SELECT v.*, a.display_name_en AS created_by_name FROM subscription_plan_versions v LEFT JOIN accounts a ON a.id = v.created_by
          WHERE v.plan_id = :id ORDER BY v.version DESC'
    );
    $statement->execute(['id' => $plan_id]);
    return array_map(function ($row) {
        $row['features'] = json_decode($row['features'], true) ?: [];
        return normalize_plan_row($row);
    }, $statement->fetchAll());
}

function get_plan_version(PDO $database, int $version_id): ?array
{
    $statement = $database->prepare(
        'SELECT v.*, p.code, p.status AS plan_status FROM subscription_plan_versions v JOIN subscription_plans p ON p.id = v.plan_id WHERE v.id = :id'
    );
    $statement->execute(['id' => $version_id]);
    $row = $statement->fetch();
    if ($row === false) {
        return null;
    }
    $row['features'] = json_decode($row['features'], true) ?: [];
    return normalize_plan_row($row);
}

/**
 * Creates a plan ($plan_id null) or saves a NEW version of it. Existing versions are never changed.
 * $input: code (new plans), name_ar, name_en, features [[ar, en]], max_branches|null, max_users|null,
 *         monthly_price_fils|null, annual_price_fils|null, note.
 */
function save_plan(array $admin, ?int $plan_id, array $input): array
{
    $database = get_database_connection();
    $database->beginTransaction();
    try {
        if ($plan_id === null) {
            $exists = $database->prepare('SELECT 1 FROM subscription_plans WHERE code = :code');
            $exists->execute(['code' => $input['code']]);
            if ($exists->fetchColumn() !== false) {
                throw new BillingError('PLAN_CODE_TAKEN', ['code' => 'taken'], 409);
            }
            $statement = $database->prepare('INSERT INTO subscription_plans (code, created_by) VALUES (:code, :admin) RETURNING id');
            $statement->execute(['code' => $input['code'], 'admin' => $admin['id']]);
            $plan_id = (int) $statement->fetchColumn();
            $version = 1;
        } else {
            $statement = $database->prepare('SELECT * FROM subscription_plans WHERE id = :id FOR UPDATE');
            $statement->execute(['id' => $plan_id]);
            $plan = $statement->fetch();
            if ($plan === false) {
                throw new BillingError('NOT_FOUND', [], 404);
            }
            if ($plan['status'] === 'archived') {
                throw new BillingError('PLAN_ARCHIVED');
            }
            $statement = $database->prepare('SELECT COALESCE(MAX(version), 0) + 1 FROM subscription_plan_versions WHERE plan_id = :id');
            $statement->execute(['id' => $plan_id]);
            $version = (int) $statement->fetchColumn();
        }
        $statement = $database->prepare(
            'INSERT INTO subscription_plan_versions (plan_id, version, name_ar, name_en, features, max_branches, max_users,
                    monthly_price_fils, annual_price_fils, modules, note, created_by)
             VALUES (:plan_id, :version, :name_ar, :name_en, CAST(:features AS jsonb), :max_branches, :max_users, :monthly, :annual,
                     CAST(:modules AS jsonb), :note, :admin)
             RETURNING id'
        );
        $statement->execute([
            'plan_id' => $plan_id, 'version' => $version, 'name_ar' => $input['name_ar'], 'name_en' => $input['name_en'],
            'features' => json_encode($input['features'], JSON_UNESCAPED_UNICODE), 'max_branches' => $input['max_branches'],
            'max_users' => $input['max_users'], 'monthly' => $input['monthly_price_fils'], 'annual' => $input['annual_price_fils'],
            'modules' => ($input['modules'] ?? null) === null ? null : json_encode($input['modules']),
            'note' => $input['note'], 'admin' => $admin['id'],
        ]);
        $version_id = (int) $statement->fetchColumn();
        log_activity($admin, $version === 1 ? 'plan_created' : 'plan_version_created', 'subscription_plan', (string) $plan_id,
            sprintf('%s v%d · monthly %s · annual %s · modules %s', $input['name_en'], $version, money_or_unset($input['monthly_price_fils']),
                money_or_unset($input['annual_price_fils']), ($input['modules'] ?? null) === null ? 'not configured' : json_encode($input['modules'])));
        $database->commit();
    } catch (Throwable $error) {
        $database->rollBack();
        throw $error;
    }
    return ['plan_id' => $plan_id, 'version_id' => $version_id, 'version' => $version];
}

function money_or_unset(?int $fils): string
{
    return $fils === null ? 'not configured' : format_fils_as_bhd($fils) . ' BHD';
}

/** Archives (no new subscriptions) or restores a plan. Plans are never deleted: periods and invoices refer to them. */
function set_plan_status(array $admin, int $plan_id, bool $archive): array
{
    $database = get_database_connection();
    $statement = $database->prepare(
        $archive
            ? "UPDATE subscription_plans SET status = 'archived', archived_at = now(), archived_by = :admin WHERE id = :id AND status = 'active'"
            : "UPDATE subscription_plans SET status = 'active', archived_at = NULL, archived_by = NULL WHERE id = :id AND status = 'archived' AND :admin > 0"
    );
    $statement->execute(['id' => $plan_id, 'admin' => $admin['id']]);
    if ($statement->rowCount() !== 1) {
        throw new BillingError('PLAN_STATUS_CHANGED');
    }
    log_activity($admin, $archive ? 'plan_archived' : 'plan_restored', 'subscription_plan', (string) $plan_id);
    return ['status' => $archive ? 'archived' : 'active'];
}

/* ---------- Usage and limits ---------- */

/** Active branches and accounts that can be used (active or invited) of a shop. */
function shop_usage(PDO $database, int $shop_id): array
{
    $statement = $database->prepare(
        "SELECT (SELECT COUNT(*) FROM branches WHERE shop_id = :a AND is_active) AS branches,
                (SELECT COUNT(*) FROM accounts WHERE shop_id = :b AND status IN ('active', 'invited')) AS users"
    );
    $statement->execute(['a' => $shop_id, 'b' => $shop_id]);
    $row = $statement->fetch();
    return ['branches' => (int) $row['branches'], 'users' => (int) $row['users']];
}

/** The plan version of the period covering today (or null: no coverage / legacy without version). */
function current_plan_version(PDO $database, int $shop_id, string $today): ?array
{
    $statement = $database->prepare(
        'SELECT plan_version_id FROM subscriptions WHERE shop_id = :id AND NOT voided AND start_date <= :today AND end_date >= :today2 LIMIT 1'
    );
    $statement->execute(['id' => $shop_id, 'today' => $today, 'today2' => $today]);
    $version_id = $statement->fetchColumn();
    return $version_id ? get_plan_version($database, (int) $version_id) : null;
}

/**
 * Refuses one more branch or account when the current plan's limit is reached. A limit that is not configured
 * (NULL) does not block. Call inside the transaction that adds the branch / account, after locking the shop.
 * $kind: 'branches' | 'users'.
 */
function assert_plan_allows(PDO $database, int $shop_id, string $kind, int $adding = 1): void
{
    if (!billing_schema_ready()) {
        return;   // No plan limits before migration 009
    }
    $version = current_plan_version($database, $shop_id, get_today());
    $limit = $version === null ? null : $version[$kind === 'branches' ? 'max_branches' : 'max_users'];
    if ($limit === null) {
        return;
    }
    $usage = shop_usage($database, $shop_id)[$kind];
    if ($usage + $adding > $limit) {
        throw new BillingError($kind === 'branches' ? 'PLAN_LIMIT_BRANCHES' : 'PLAN_LIMIT_USERS',
            ['limit' => $limit, 'usage' => $usage], 409);
    }
}

/**
 * Is a plan module ON for this shop today? True when: the billing migration is not applied, the shop has no current
 * period (access is then handled by shop_access_state), the period's version has modules "not configured", or the
 * module is on. Cached per request and shop.
 */
function plan_module_enabled(int $shop_id, string $module): bool
{
    static $cache = [];
    if (!billing_schema_ready()) {
        return true;
    }
    if (!array_key_exists($shop_id, $cache)) {
        $version = current_plan_version(get_database_connection(), $shop_id, get_today());
        $cache[$shop_id] = $version['modules'] ?? null;
    }
    return $cache[$shop_id] === null || ($cache[$shop_id][$module] ?? true);
}

/** Why a plan version cannot be used for this shop now (its usage is above the version's limits): [] when fine. */
function downgrade_problems(array $version, array $usage): array
{
    $problems = [];
    if ($version['max_branches'] !== null && $usage['branches'] > $version['max_branches']) {
        $problems[] = ['kind' => 'branches', 'limit' => $version['max_branches'], 'usage' => $usage['branches']];
    }
    if ($version['max_users'] !== null && $usage['users'] > $version['max_users']) {
        $problems[] = ['kind' => 'users', 'limit' => $version['max_users'], 'usage' => $usage['users']];
    }
    return $problems;
}

/* ---------- Invoices, payments and payment status ---------- */

/** Paid (net of reversals and refunds), balance and DERIVED status of one invoice on $today. */
function invoice_money(array $invoice, array $payments, string $today): array
{
    $paid = 0;
    $returned_by_payment = [];
    foreach ($payments as $payment) {
        if ((int) $payment['invoice_id'] !== (int) $invoice['id']) {
            continue;
        }
        if ($payment['kind'] === 'payment') {
            $paid += (int) $payment['amount_fils'];
        } else {
            $paid -= (int) $payment['amount_fils'];
            $returned_by_payment[(int) $payment['related_payment_id']] = ($returned_by_payment[(int) $payment['related_payment_id']] ?? 0) + (int) $payment['amount_fils'];
        }
    }
    $total = (int) $invoice['total_fils'];
    $balance = $invoice['status'] === 'void' ? 0 : $total - $paid;
    if ($invoice['status'] === 'void') {
        $status = 'void';
    } elseif ($balance <= 0) {
        $status = 'paid';
    } elseif ($today > $invoice['due_date']) {
        $status = 'overdue';
    } elseif ($paid > 0) {
        $status = 'partial';
    } else {
        $status = 'unpaid';
    }
    return ['total_fils' => $total, 'paid_fils' => $paid, 'balance_fils' => max(0, $balance), 'status' => $status,
            'days_overdue' => $status === 'overdue' ? days_between($invoice['due_date'], $today) : 0,
            'returned_by_payment' => $returned_by_payment];
}

/** Everything about one shop's billing: invoices (with money), payments, events. */
function shop_billing(PDO $database, int $shop_id, string $today): array
{
    $statement = $database->prepare('SELECT * FROM subscription_invoices WHERE shop_id = :id ORDER BY issue_date, id');
    $statement->execute(['id' => $shop_id]);
    $invoices = $statement->fetchAll();
    $statement = $database->prepare(
        'SELECT p.*, a.display_name_en AS recorded_by_name_en, a.display_name_ar AS recorded_by_name_ar
           FROM subscription_payments p LEFT JOIN accounts a ON a.id = p.recorded_by WHERE p.shop_id = :id ORDER BY p.recorded_at, p.id'
    );
    $statement->execute(['id' => $shop_id]);
    $payments = $statement->fetchAll();
    foreach ($invoices as $index => $invoice) {
        // The stored status (issued | void) is kept as document_status; 'status' becomes the DERIVED payment status
        $invoices[$index] = array_merge($invoice, ['document_status' => $invoice['status']], invoice_money($invoice, $payments, $today));
        $invoices[$index]['description'] = json_decode($invoice['description'], true);
        $invoices[$index]['company'] = json_decode($invoice['company'], true);
        $invoices[$index]['customer'] = json_decode($invoice['customer'], true);
    }
    return ['invoices' => $invoices, 'payments' => $payments];
}

/**
 * Payment status of a shop: the worst state of its invoices for current and future periods
 * (overdue > partial > unpaid > paid). 'unknown' when the current period is an older one without a recorded price;
 * 'no_invoice' when there is nothing to pay.
 */
function shop_payment_status(array $invoices, ?array $current_period): string
{
    $open = array_filter($invoices, fn ($invoice) => $invoice['status'] !== 'void' && $invoice['balance_fils'] > 0);
    foreach (['overdue', 'partial', 'unpaid'] as $status) {
        foreach ($open as $invoice) {
            if ($invoice['status'] === $status) {
                return $status;
            }
        }
    }
    if ($current_period !== null && !empty($current_period['is_complimentary'])) {
        return 'complimentary';   // Free period granted explicitly by an administrator (no invoice)
    }
    if ($current_period !== null && ($current_period['agreed_price_fils'] ?? null) === null) {
        return 'unknown';
    }
    $paid = array_filter($invoices, fn ($invoice) => $invoice['status'] === 'paid');
    return $paid === [] ? 'no_invoice' : 'paid';
}

/** Next number of a document series, e.g. SINV-2026-000001. Locks the counter row until the transaction ends. */
function next_document_number(PDO $database, string $prefix, string $series_name, string $date): string
{
    $series = $series_name . '-' . substr($date, 0, 4);
    $database->prepare('INSERT INTO subscription_document_counters (series) VALUES (:s) ON CONFLICT (series) DO NOTHING')->execute(['s' => $series]);
    $statement = $database->prepare('UPDATE subscription_document_counters SET last_number = last_number + 1 WHERE series = :s RETURNING last_number');
    $statement->execute(['s' => $series]);
    return sprintf('%s-%s-%06d', $prefix, substr($date, 0, 4), (int) $statement->fetchColumn());
}

function add_subscription_event(PDO $database, array $actor, int $shop_id, string $type, array $values = []): void
{
    $database->prepare(
        'INSERT INTO subscription_events (shop_id, subscription_id, invoice_id, payment_id, event_type, effective_date, reason, details, actor_id)
         VALUES (:shop, :subscription, :invoice, :payment, :type, :effective, :reason, CAST(:details AS jsonb), :actor)'
    )->execute([
        'shop' => $shop_id, 'subscription' => $values['subscription_id'] ?? null, 'invoice' => $values['invoice_id'] ?? null,
        'payment' => $values['payment_id'] ?? null, 'type' => $type, 'effective' => $values['effective_date'] ?? null,
        'reason' => $values['reason'] ?? '', 'details' => json_encode($values['details'] ?? new stdClass(), JSON_UNESCAPED_UNICODE),
        'actor' => $actor['id'] ?? null,
    ]);
}

/* ---------- Quote and creation of a new or renewed period ---------- */

/**
 * Works out a new period for a shop, WITHOUT saving: dates, price breakdown, tax, total, due date, warnings.
 * $input: plan_version_id, billing_cycle, cycles, start_date ('' = default), discount_fils, discount_reason,
 *         complimentary (bool, optional) + complimentary_reason: an explicit FREE period (no invoice, price 0).
 *         A free period never happens by default: it must be asked for, by a platform administrator, with a reason.
 * Default start: the day after the shop's consecutive coverage ends (early renewal keeps the remaining days),
 * or today when the shop has no current or future coverage.
 */
function build_period_quote(PDO $database, array $shop, array $input, string $today): array
{
    $periods = list_shop_subscriptions($database, (int) $shop['id']);
    $summary = summarise_subscription($periods, $today);
    $version = get_plan_version($database, (int) $input['plan_version_id']);
    if ($version === null) {
        throw new BillingError('VALIDATION', ['plan_version_id' => 'invalid_choice'], 422);
    }
    if ($version['plan_status'] !== 'active') {
        throw new BillingError('PLAN_ARCHIVED', ['plan_version_id' => 'plan_archived']);
    }
    // Only the newest version of a plan can be agreed for a new period
    $statement = $database->prepare('SELECT MAX(version) FROM subscription_plan_versions WHERE plan_id = :id');
    $statement->execute(['id' => $version['plan_id']]);
    if ((int) $statement->fetchColumn() !== (int) $version['version']) {
        throw new BillingError('PLAN_VERSION_OUTDATED', ['plan_version_id' => 'outdated']);
    }
    $cycle = $input['billing_cycle'];
    $unit_price = $version[$cycle === 'monthly' ? 'monthly_price_fils' : 'annual_price_fils'];
    $complimentary = !empty($input['complimentary']);
    $complimentary_reason = trim((string) ($input['complimentary_reason'] ?? ''));
    $settings = get_billing_settings($database);
    if ($complimentary) {
        // Free: no price and no invoice are needed, but the reason is (it is kept on the period and in the history)
        if (mb_strlen($complimentary_reason) < COMPLIMENTARY_REASON_MIN) {
            throw new BillingError('VALIDATION', ['complimentary_reason' => 'required'], 422);
        }
        if ((int) ($input['discount_fils'] ?? 0) !== 0) {
            throw new BillingError('VALIDATION', ['discount' => 'not_with_complimentary'], 422);
        }
    } else {
        if ($unit_price === null) {
            throw new BillingError('PRICE_NOT_CONFIGURED', ['billing_cycle' => 'price_not_configured']);
        }
        // A paid period needs a plan whose limits and modules are set: "not configured" would mean no limit and
        // every module on, i.e. an unrestricted subscription sold by accident. (Older periods keep their access.)
        $missing = plan_configuration_gaps($version);
        if ($missing !== []) {
            throw new BillingError('PLAN_NOT_CONFIGURED', ['plan_version_id' => 'plan_not_configured', 'missing' => $missing]);
        }
        $gaps = billing_configuration_gaps($settings);
        if ($gaps !== []) {
            throw new BillingError('BILLING_NOT_CONFIGURED', ['settings' => implode(',', $gaps)]);
        }
    }

    // Coverage that continues without a gap from today (or the future block when nothing covers today)
    $coverage_end = $summary['covered_until'] ?? null;
    if ($coverage_end === null && $summary['status'] === 'upcoming') {
        $coverage_end = consecutive_end_from($periods, $summary['period']);
    }
    $default_start = $coverage_end !== null ? add_days($coverage_end, 1) : $today;
    $start = $input['start_date'] !== '' ? $input['start_date'] : $default_start;
    $months = $cycle === 'monthly' ? (int) $input['cycles'] : 12 * (int) $input['cycles'];
    $end = period_end_for_months($start, $months);

    $errors = check_renewal_period($periods, $start, $end, $today);
    if ($errors !== []) {
        throw new BillingError('VALIDATION', $errors, 422);
    }
    if ($complimentary) {
        $list = $unit_price === null ? null : $unit_price * (int) $input['cycles'];   // For information only (may be not configured)
        $usage = shop_usage($database, (int) $shop['id']);
        $problems = downgrade_problems($version, $usage);
        if ($problems !== []) {
            throw new BillingError('PLAN_BELOW_USAGE', ['plan_version_id' => 'below_usage', 'problems' => $problems]);
        }
        $current = $summary['period'] !== null && subscription_covers_today($summary) ? $summary['period'] : null;
        return [
            'plan' => ['version_id' => (int) $version['id'], 'code' => $version['code'], 'version' => (int) $version['version'],
                       'name_ar' => $version['name_ar'], 'name_en' => $version['name_en'], 'features' => $version['features'],
                       'max_branches' => $version['max_branches'], 'max_users' => $version['max_users'], 'modules' => $version['modules']],
            'billing_cycle' => $cycle, 'cycles' => (int) $input['cycles'], 'months' => $months,
            'start_date' => $start, 'end_date' => $end, 'days' => days_between($start, $end) + 1,
            'default_start' => $default_start, 'starts_after_coverage' => $coverage_end !== null && $start === $default_start,
            'current_coverage_end' => $coverage_end, 'remaining_days_kept' => $coverage_end !== null ? max(0, days_between($today, $coverage_end) + 1) : 0,
            'is_renewal' => $periods !== [], 'plan_change' => $current !== null && $current['plan'] !== $version['code'],
            'complimentary' => true, 'complimentary_reason' => $complimentary_reason,
            'unit_price_fils' => $unit_price, 'list_price_fils' => $list, 'discount_fils' => 0, 'discount_reason' => '',
            'subtotal_fils' => 0, 'tax_mode' => null, 'tax_rate_bp' => 0, 'tax_fils' => 0, 'total_fils' => 0,
            'issue_date' => $today, 'due_date' => null, 'usage' => $usage, 'access_note' => 'complimentary_no_invoice',
        ];
    }
    $list = $unit_price * (int) $input['cycles'];
    $discount = (int) $input['discount_fils'];
    if ($discount > $list) {
        throw new BillingError('VALIDATION', ['discount' => 'discount_exceeds_price'], 422);
    }
    if ($discount > 0 && trim($input['discount_reason']) === '') {
        throw new BillingError('VALIDATION', ['discount_reason' => 'required'], 422);
    }
    $subtotal = $list - $discount;
    $tax_rate = $settings['tax_mode'] === 'vat' ? (int) $settings['tax_rate_bp'] : 0;
    $tax = round_div($subtotal * $tax_rate, 10000);
    $issue_date = $today;
    $due_date = add_days($issue_date, (int) $settings['payment_terms_days']);

    // A different plan than the period running now, starting later: a plan change at renewal (nothing changes now)
    $current = $summary['period'] !== null && subscription_covers_today($summary) ? $summary['period'] : null;
    $plan_change = $current !== null && $current['plan'] !== $version['code'];
    $usage = shop_usage($database, (int) $shop['id']);
    $problems = downgrade_problems($version, $usage);
    if ($problems !== []) {
        throw new BillingError('PLAN_BELOW_USAGE', ['plan_version_id' => 'below_usage', 'problems' => $problems]);
    }
    return [
        'plan' => ['version_id' => (int) $version['id'], 'code' => $version['code'], 'version' => (int) $version['version'],
                   'name_ar' => $version['name_ar'], 'name_en' => $version['name_en'], 'features' => $version['features'],
                   'max_branches' => $version['max_branches'], 'max_users' => $version['max_users'], 'modules' => $version['modules']],
        'billing_cycle' => $cycle, 'cycles' => (int) $input['cycles'], 'months' => $months,
        'start_date' => $start, 'end_date' => $end, 'days' => days_between($start, $end) + 1,
        'default_start' => $default_start, 'starts_after_coverage' => $coverage_end !== null && $start === $default_start,
        'current_coverage_end' => $coverage_end, 'remaining_days_kept' => $coverage_end !== null ? max(0, days_between($today, $coverage_end) + 1) : 0,
        'is_renewal' => $periods !== [], 'plan_change' => $plan_change, 'complimentary' => false, 'complimentary_reason' => '',
        'unit_price_fils' => $unit_price, 'list_price_fils' => $list, 'discount_fils' => $discount,
        'discount_reason' => trim($input['discount_reason']), 'subtotal_fils' => $subtotal,
        'tax_mode' => $settings['tax_mode'], 'tax_rate_bp' => $tax_rate, 'tax_fils' => $tax, 'total_fils' => $subtotal + $tax,
        'issue_date' => $issue_date, 'due_date' => $due_date, 'usage' => $usage,
        'access_note' => access_note_for_new_period($settings, $start, $today, $subtotal + $tax),
    ];
}

/** The end of the consecutive block of periods that starts with $first. */
function consecutive_end_from(array $periods, array $first): string
{
    $end = $first['end_date'];
    foreach ($periods as $period) {
        if ($period['start_date'] > $first['start_date'] && $period['start_date'] <= add_days($end, 1)) {
            $end = max($end, $period['end_date']);
        }
    }
    return $end;
}

/** What the shop's access will be with the new period (for the preview). */
function access_note_for_new_period(array $settings, string $start, string $today, int $total): string
{
    if ($total === 0) {
        return 'nothing_to_pay';
    }
    if ($settings['access_enforcement'] !== 'restrict') {
        return 'payment_not_enforced';   // Policy not configured or warn-only: unpaid does not restrict access
    }
    return 'access_requires_payment_by_due_date';
}

/**
 * Creates the subscription (first period, or a renewal) and its invoice, in one transaction with the shop locked.
 * $request_key: the same key twice returns the first result (double click, slow network).
 */
function create_subscription_period(array $admin, int $shop_id, array $input, string $request_key): array
{
    $today = get_today();
    $database = get_database_connection();
    $database->beginTransaction();
    try {
        $shop = lock_shop($database, $shop_id);
        if ($shop === null) {
            throw new BillingError('NOT_FOUND', [], 404);
        }
        $existing = find_subscription_by_renewal_key($database, $request_key);
        if ($existing !== null) {
            $database->rollBack();
            if ((int) $existing['shop_id'] !== $shop_id) {
                throw new BillingError('VALIDATION', [], 422);
            }
            return ['subscription_id' => (int) $existing['id'], 'duplicate' => true];
        }
        if ($shop['status'] === 'cancelled') {
            throw new BillingError('SHOP_STATUS_CHANGED');
        }
        $result = insert_subscription_period($database, $admin, $shop, $input, $request_key, $today);
        $database->commit();
        return $result;
    } catch (PDOException $error) {
        $database->rollBack();
        if ($error->getCode() === '23P01') {   // Overlap rule of the database: another change won the race
            throw new BillingError('VALIDATION', ['start_date' => 'overlaps'], 422);
        }
        if (is_unique_violation($error, 'subscriptions_renewal_key_key')) {
            $existing = find_subscription_by_renewal_key($database, $request_key);
            return ['subscription_id' => (int) $existing['id'], 'duplicate' => true];
        }
        throw $error;
    } catch (Throwable $error) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $error;
    }
}

/**
 * The work of create_subscription_period() INSIDE a transaction the caller opened, with the shop row already locked
 * (also used by shop registration, so the shop, its first period and its invoice are saved together or not at all).
 * Priced period: period + invoice. Complimentary: period with price 0, no invoice, reason kept. Both: history event
 * and activity log. Never changes the shop status (an administrative suspension stays as it is).
 */
function insert_subscription_period(PDO $database, array $admin, array $shop, array $input, string $request_key, string $today): array
{
    if (($admin['role'] ?? '') !== 'admin') {
        throw new BillingError('FORBIDDEN', [], 403);   // Only a platform administrator creates periods (free ones above all)
    }
    $shop_id = (int) $shop['id'];
    $quote = build_period_quote($database, $shop, $input, $today);
    $free = $quote['complimentary'];
    $source = $quote['is_renewal'] ? 'renewal' : 'new';
    $statement = $database->prepare(
        "INSERT INTO subscriptions (shop_id, plan, start_date, end_date, source, created_by, renewal_key, plan_version_id,
                billing_cycle, cycles, list_price_fils, discount_fils, discount_reason, agreed_price_fils, is_complimentary, complimentary_reason)
         VALUES (:shop, :plan, :start, :end, :source, :admin, :key, :version, :cycle, :cycles, :list, :discount, :reason, :agreed,
                 :free, :free_reason)
         RETURNING id"
    );
    $statement->execute([
        'shop' => $shop_id, 'plan' => $quote['plan']['code'], 'start' => $quote['start_date'], 'end' => $quote['end_date'],
        'source' => $source, 'admin' => $admin['id'], 'key' => $request_key, 'version' => $quote['plan']['version_id'],
        'cycle' => $quote['billing_cycle'], 'cycles' => $quote['cycles'], 'list' => $quote['list_price_fils'],
        'discount' => $quote['discount_fils'], 'reason' => $quote['discount_reason'], 'agreed' => $quote['subtotal_fils'],
        'free' => $free ? 'true' : 'false', 'free_reason' => $free ? $quote['complimentary_reason'] : null,
    ]);
    $subscription_id = (int) $statement->fetchColumn();

    $invoice_id = null;
    $number = null;
    if (!$free) {
        $settings = get_billing_settings($database);
        $number = next_document_number($database, 'SINV', 'invoice', $today);
        $statement = $database->prepare(
            'INSERT INTO subscription_invoices (invoice_number, shop_id, subscription_id, issue_date, due_date, list_price_fils, discount_fils,
                    discount_reason, subtotal_fils, tax_mode, tax_rate_bp, tax_fils, total_fils, company, customer, description, created_by)
             VALUES (:number, :shop, :subscription, :issue, :due, :list, :discount, :reason, :subtotal, :tax_mode, :tax_rate, :tax, :total,
                     CAST(:company AS jsonb), CAST(:customer AS jsonb), CAST(:description AS jsonb), :admin)
             RETURNING id'
        );
        $statement->execute([
            'number' => $number, 'shop' => $shop_id, 'subscription' => $subscription_id, 'issue' => $quote['issue_date'],
            'due' => $quote['due_date'], 'list' => $quote['list_price_fils'], 'discount' => $quote['discount_fils'],
            'reason' => $quote['discount_reason'], 'subtotal' => $quote['subtotal_fils'], 'tax_mode' => $quote['tax_mode'],
            'tax_rate' => $quote['tax_rate_bp'], 'tax' => $quote['tax_fils'], 'total' => $quote['total_fils'],
            'company' => json_encode(company_snapshot($settings), JSON_UNESCAPED_UNICODE),
            'customer' => json_encode(['name_ar' => $shop['name_ar'], 'name_en' => $shop['name_en'], 'cr_number' => $shop['cr_number'],
                'address_ar' => $shop['address_ar'], 'address_en' => $shop['address_en'], 'email' => $shop['email'], 'phone' => $shop['phone']], JSON_UNESCAPED_UNICODE),
            'description' => json_encode(['plan_code' => $quote['plan']['code'], 'plan_version' => $quote['plan']['version'],
                'name_ar' => $quote['plan']['name_ar'], 'name_en' => $quote['plan']['name_en'], 'billing_cycle' => $quote['billing_cycle'],
                'cycles' => $quote['cycles'], 'unit_price_fils' => $quote['unit_price_fils'],
                'start_date' => $quote['start_date'], 'end_date' => $quote['end_date']], JSON_UNESCAPED_UNICODE),
            'admin' => $admin['id'],
        ]);
        $invoice_id = (int) $statement->fetchColumn();
    }

    $type = $free ? 'complimentary_period_granted'
        : (!$quote['is_renewal'] ? 'subscription_created' : ($quote['plan_change'] ? 'plan_change_scheduled' : 'subscription_renewed'));
    add_subscription_event($database, $admin, $shop_id, $type, ['subscription_id' => $subscription_id, 'invoice_id' => $invoice_id,
        'effective_date' => $quote['start_date'], 'reason' => $free ? $quote['complimentary_reason'] : $quote['discount_reason'],
        'details' => ['plan' => $quote['plan']['code'], 'version' => $quote['plan']['version'], 'cycle' => $quote['billing_cycle'],
            'cycles' => $quote['cycles'], 'start' => $quote['start_date'], 'end' => $quote['end_date'], 'total_fils' => $quote['total_fils'],
            'invoice' => $number, 'complimentary' => $free, 'first_period' => !$quote['is_renewal']]]);
    log_shop_action($admin, $shop_id, $type, $free
        ? sprintf('%s v%d · %s → %s · FREE · reason: %s', $quote['plan']['code'], $quote['plan']['version'], $quote['start_date'],
            $quote['end_date'], $quote['complimentary_reason'])
        : sprintf('%s v%d · %s → %s · %s BHD · %s', $quote['plan']['code'], $quote['plan']['version'],
            $quote['start_date'], $quote['end_date'], format_fils_as_bhd($quote['total_fils']), $number));
    return ['subscription_id' => $subscription_id, 'invoice_id' => $invoice_id, 'invoice_number' => $number, 'duplicate' => false, 'quote' => $quote];
}

/**
 * Turns a period given as dates (the older renew endpoint) into cycles of the billing service: N years or N months
 * starting on start_date. Anything else is refused: the service never creates a period whose price cannot be worked
 * out from the plan.
 */
function dates_to_billing_cycles(string $start, string $end): ?array
{
    for ($years = 1; $years <= BILLING_MAX_CYCLES['annual']; $years++) {
        if (period_end_for_months($start, 12 * $years) === $end) {
            return ['billing_cycle' => 'annual', 'cycles' => $years];
        }
    }
    for ($months = 1; $months <= BILLING_MAX_CYCLES['monthly']; $months++) {
        if (period_end_for_months($start, $months) === $end) {
            return ['billing_cycle' => 'monthly', 'cycles' => $months];
        }
    }
    return null;
}

/** What a plan version still lacks before it can be SOLD (paid): branch limit and modules (accounts follow branches). */
function plan_configuration_gaps(array $version): array
{
    $missing = [];
    foreach (['max_branches' => 'branch_limit', 'modules' => 'modules'] as $field => $name) {
        if ($version[$field] === null) {
            $missing[] = $name;
        }
    }
    return $missing;
}

/** Codes of the plans that can be chosen for a new period. */
function active_plan_codes(): array
{
    return get_database_connection()->query("SELECT code FROM subscription_plans WHERE status = 'active' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
}

/** The newest version of an ACTIVE plan, by its code (or null). */
function newest_plan_version_id(PDO $database, string $code): ?int
{
    $statement = $database->prepare(
        "SELECT v.id FROM subscription_plan_versions v JOIN subscription_plans p ON p.id = v.plan_id
          WHERE p.code = :code AND p.status = 'active' ORDER BY v.version DESC LIMIT 1"
    );
    $statement->execute(['code' => $code]);
    $id = $statement->fetchColumn();
    return $id === false ? null : (int) $id;
}

function company_snapshot(array $settings): array
{
    $fields = ['company_name_ar', 'company_name_en', 'company_cr_number', 'company_vat_number', 'company_address_ar',
               'company_address_en', 'company_phone', 'company_email'];
    return array_intersect_key($settings, array_flip($fields));
}

/* ---------- Payments, reversals, refunds ---------- */

/** Locks the invoice (and its shop) and returns [invoice, money]. */
function lock_invoice(PDO $database, int $invoice_id, string $today): array
{
    $statement = $database->prepare('SELECT shop_id FROM subscription_invoices WHERE id = :id');
    $statement->execute(['id' => $invoice_id]);
    $shop_id = $statement->fetchColumn();
    if ($shop_id === false) {
        throw new BillingError('NOT_FOUND', [], 404);
    }
    lock_shop($database, (int) $shop_id);   // Same lock as renewals: one change of a shop's billing at a time
    $statement = $database->prepare('SELECT * FROM subscription_invoices WHERE id = :id FOR UPDATE');
    $statement->execute(['id' => $invoice_id]);
    $invoice = $statement->fetch();
    $statement = $database->prepare('SELECT * FROM subscription_payments WHERE invoice_id = :id');
    $statement->execute(['id' => $invoice_id]);
    $payments = $statement->fetchAll();
    return [$invoice, invoice_money($invoice, $payments, $today), $payments];
}

/**
 * Records a manual payment (cash, transfer...) received outside the app. Partial payments are allowed;
 * more than the balance is refused (there is no credit balance).
 * $input: amount_fils, entry_date, method, reference, note.
 */
function record_subscription_payment(array $admin, int $invoice_id, array $input, string $request_key): array
{
    $today = get_today();
    $database = get_database_connection();
    $database->beginTransaction();
    try {
        $duplicate = find_payment_by_key($database, $request_key);
        if ($duplicate !== null) {
            $database->rollBack();
            return ['payment_id' => (int) $duplicate['id'], 'document_number' => $duplicate['document_number'], 'duplicate' => true];
        }
        [$invoice, $money] = lock_invoice($database, $invoice_id, $today);
        if ($invoice['status'] === 'void') {
            throw new BillingError('INVOICE_VOID');
        }
        if ($input['amount_fils'] <= 0) {
            throw new BillingError('VALIDATION', ['amount' => 'required'], 422);
        }
        if ($input['amount_fils'] > $money['balance_fils']) {
            throw new BillingError('OVERPAYMENT', ['amount' => 'more_than_balance', 'balance_fils' => $money['balance_fils']]);
        }
        if ($input['entry_date'] > $today) {
            throw new BillingError('VALIDATION', ['entry_date' => 'date_in_future'], 422);
        }
        $number = next_document_number($database, 'SRCT', 'receipt', $today);
        $payment_id = insert_payment_row($database, $admin, $invoice, 'payment', $input + ['reason' => $input['note'] ?? ''], null, $number, $request_key);
        add_subscription_event($database, $admin, (int) $invoice['shop_id'], 'payment_recorded', ['invoice_id' => $invoice_id, 'payment_id' => $payment_id,
            'subscription_id' => (int) $invoice['subscription_id'], 'effective_date' => $input['entry_date'], 'reason' => $input['note'] ?? '',
            'details' => ['amount_fils' => $input['amount_fils'], 'method' => $input['method'], 'reference' => $input['reference'], 'receipt' => $number]]);
        log_shop_action($admin, (int) $invoice['shop_id'], 'subscription_payment_recorded',
            sprintf('%s · %s BHD · %s · %s', $invoice['invoice_number'], format_fils_as_bhd($input['amount_fils']), $input['method'], $number));
        $database->commit();
        return ['payment_id' => $payment_id, 'document_number' => $number, 'duplicate' => false];
    } catch (Throwable $error) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        if ($error instanceof PDOException && is_unique_violation($error, 'subscription_payments_request_key_key')) {
            $duplicate = find_payment_by_key($database, $request_key);
            return ['payment_id' => (int) $duplicate['id'], 'document_number' => $duplicate['document_number'], 'duplicate' => true];
        }
        throw $error;
    }
}

/**
 * A correction ('reversal': the payment was recorded by mistake) or money given back ('refund'), linked to a
 * payment and at most what is left of it. The original payment row is never changed. A reason is required.
 */
function reverse_subscription_payment(array $admin, int $payment_id, string $kind, array $input, string $request_key): array
{
    if (!in_array($kind, ['reversal', 'refund'], true)) {
        throw new BillingError('VALIDATION', ['kind' => 'invalid_choice'], 422);
    }
    $today = get_today();
    $database = get_database_connection();
    $database->beginTransaction();
    try {
        $duplicate = find_payment_by_key($database, $request_key);
        if ($duplicate !== null) {
            $database->rollBack();
            return ['payment_id' => (int) $duplicate['id'], 'document_number' => $duplicate['document_number'], 'duplicate' => true];
        }
        $statement = $database->prepare('SELECT * FROM subscription_payments WHERE id = :id');
        $statement->execute(['id' => $payment_id]);
        $original = $statement->fetch();
        if ($original === false || $original['kind'] !== 'payment') {
            throw new BillingError('NOT_FOUND', [], 404);
        }
        [$invoice, $money] = lock_invoice($database, (int) $original['invoice_id'], $today);
        $left = (int) $original['amount_fils'] - ($money['returned_by_payment'][$payment_id] ?? 0);
        if (trim($input['reason']) === '') {
            throw new BillingError('VALIDATION', ['reason' => 'required'], 422);
        }
        if ($input['amount_fils'] <= 0 || $input['amount_fils'] > $left) {
            throw new BillingError('VALIDATION', ['amount' => 'more_than_payment', 'left_fils' => $left], 422);
        }
        $number = next_document_number($database, 'SCRN', 'credit', $today);
        $row_id = insert_payment_row($database, $admin, $invoice, $kind, $input + ['entry_date' => $today, 'method' => $original['method'],
            'reference' => $input['reference'] ?? ''], $payment_id, $number, $request_key);
        add_subscription_event($database, $admin, (int) $invoice['shop_id'], $kind === 'refund' ? 'payment_refunded' : 'payment_reversed',
            ['invoice_id' => (int) $invoice['id'], 'payment_id' => $row_id, 'subscription_id' => (int) $invoice['subscription_id'],
             'effective_date' => $today, 'reason' => $input['reason'],
             'details' => ['amount_fils' => $input['amount_fils'], 'of_payment' => $original['document_number'], 'document' => $number]]);
        log_shop_action($admin, (int) $invoice['shop_id'], 'subscription_payment_' . $kind,
            sprintf('%s · %s BHD of %s · %s', $number, format_fils_as_bhd($input['amount_fils']), $original['document_number'], $input['reason']));
        $database->commit();
        return ['payment_id' => $row_id, 'document_number' => $number, 'duplicate' => false];
    } catch (Throwable $error) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $error;
    }
}

function insert_payment_row(PDO $database, array $admin, array $invoice, string $kind, array $input, ?int $related, string $number, string $key): int
{
    $statement = $database->prepare(
        'INSERT INTO subscription_payments (document_number, invoice_id, shop_id, kind, amount_fils, entry_date, method, reference, reason,
                related_payment_id, request_key, recorded_by)
         VALUES (:number, :invoice, :shop, :kind, :amount, :date, :method, :reference, :reason, :related, :key, :admin) RETURNING id'
    );
    $statement->execute([
        'number' => $number, 'invoice' => $invoice['id'], 'shop' => $invoice['shop_id'], 'kind' => $kind, 'amount' => $input['amount_fils'],
        'date' => $input['entry_date'], 'method' => $input['method'], 'reference' => $input['reference'] ?? '', 'reason' => $input['reason'] ?? '',
        'related' => $related, 'key' => $key, 'admin' => $admin['id'],
    ]);
    return (int) $statement->fetchColumn();
}

function find_payment_by_key(PDO $database, string $key): ?array
{
    $statement = $database->prepare('SELECT id, document_number FROM subscription_payments WHERE request_key = :key');
    $statement->execute(['key' => $key]);
    $row = $statement->fetch();
    return $row === false ? null : $row;
}

/** Voids an invoice that has no money on it (net paid 0), with a reason. Used after a cancellation or a mistake. */
function void_subscription_invoice(array $admin, int $invoice_id, string $reason): array
{
    $today = get_today();
    $database = get_database_connection();
    $database->beginTransaction();
    try {
        [$invoice, $money] = lock_invoice($database, $invoice_id, $today);
        if ($invoice['status'] === 'void') {
            throw new BillingError('INVOICE_VOID');
        }
        if ($money['paid_fils'] !== 0) {
            throw new BillingError('INVOICE_HAS_PAYMENTS', ['paid_fils' => $money['paid_fils']]);
        }
        if (trim($reason) === '') {
            throw new BillingError('VALIDATION', ['reason' => 'required'], 422);
        }
        $database->prepare("UPDATE subscription_invoices SET status = 'void', void_reason = :reason, voided_at = now(), voided_by = :admin WHERE id = :id")
            ->execute(['reason' => $reason, 'admin' => $admin['id'], 'id' => $invoice_id]);
        add_subscription_event($database, $admin, (int) $invoice['shop_id'], 'invoice_voided', ['invoice_id' => $invoice_id,
            'subscription_id' => (int) $invoice['subscription_id'], 'effective_date' => $today, 'reason' => $reason,
            'details' => ['invoice' => $invoice['invoice_number']]]);
        log_shop_action($admin, (int) $invoice['shop_id'], 'subscription_invoice_voided', $invoice['invoice_number'] . ' · ' . $reason);
        $database->commit();
        return ['status' => 'void'];
    } catch (Throwable $error) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $error;
    }
}

/* ---------- Cancellation, suspension, reactivation ---------- */

/**
 * Cancels the subscription from $effective_date (the LAST covered day, today or later). Periods starting after it
 * are voided (kept, no coverage); the period running on it ends on it (its original end is kept). Invoices and
 * payments are not touched: a refund, if any, is a separate decision (reverse_subscription_payment 'refund').
 */
function cancel_subscription(array $admin, int $shop_id, string $effective_date, string $reason): array
{
    $today = get_today();
    if (trim($reason) === '') {
        throw new BillingError('VALIDATION', ['reason' => 'required'], 422);
    }
    if ($effective_date < $today) {
        throw new BillingError('VALIDATION', ['effective_date' => 'date_in_past'], 422);
    }
    $database = get_database_connection();
    $database->beginTransaction();
    try {
        if (lock_shop($database, $shop_id) === null) {
            throw new BillingError('NOT_FOUND', [], 404);
        }
        $statement = $database->prepare('SELECT * FROM subscriptions WHERE shop_id = :id AND NOT voided AND end_date > :date ORDER BY start_date');
        $statement->execute(['id' => $shop_id, 'date' => $effective_date]);
        $affected = $statement->fetchAll();
        if ($affected === []) {
            throw new BillingError('NOTHING_TO_CANCEL');
        }
        foreach ($affected as $period) {
            if ($period['start_date'] > $effective_date) {
                $database->prepare('UPDATE subscriptions SET voided = TRUE, cancelled_at = now(), cancelled_by = :admin, cancel_reason = :reason WHERE id = :id')
                    ->execute(['admin' => $admin['id'], 'reason' => $reason, 'id' => $period['id']]);
            } else {
                $database->prepare('UPDATE subscriptions SET original_end_date = COALESCE(original_end_date, end_date), end_date = :date,
                        cancelled_at = now(), cancelled_by = :admin, cancel_reason = :reason WHERE id = :id')
                    ->execute(['date' => $effective_date, 'admin' => $admin['id'], 'reason' => $reason, 'id' => $period['id']]);
            }
        }
        add_subscription_event($database, $admin, $shop_id, 'subscription_cancelled', ['effective_date' => $effective_date, 'reason' => $reason,
            'details' => ['periods' => array_map(fn ($p) => (int) $p['id'], $affected), 'refund' => 'not automatic']]);
        log_shop_action($admin, $shop_id, 'subscription_cancelled', 'last day ' . $effective_date . ' · ' . $reason);
        $database->commit();
        return ['effective_date' => $effective_date, 'periods' => count($affected)];
    } catch (Throwable $error) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $error;
    }
}

/** Suspension / reactivation of a shop (shops.php) plus the subscription history entry with its reason and date. */
function record_status_event(array $admin, int $shop_id, string $type, string $reason): void
{
    if (!billing_schema_ready()) {
        return;   // The activity log still records it
    }
    add_subscription_event(get_database_connection(), $admin, $shop_id, $type, ['effective_date' => get_today(), 'reason' => $reason]);
}

/* ---------- Access ---------- */

/**
 * What a shop may do today, from its coverage, overdue invoices and the configured policy.
 *   state  full        everything works
 *          grace       coverage ended / invoice overdue, but within the grace days (a warning is shown)
 *          restricted  only the subscription pages work (manager); branch accounts are stopped
 *   reason ok | suspended | cancelled | no_subscription | expired | not_started | overdue
 *   kind   administrative (suspended / cancelled: an administrator's decision on the shop status, never lifted by billing)
 *          | billing (coverage or payment) | null (full access). 'billing' always holds the billing part on its own.
 *   enforced  false when the policy is not configured or warn-only: nothing is ever restricted, warnings only
 */
function shop_access_state(PDO $database, array $shop, string $today, ?array $settings = null): array
{
    $settings ??= get_billing_settings($database);
    $billing = billing_access_state($database, $shop, $today, $settings);
    // An ADMINISTRATIVE decision (suspension / cancellation of the shop) is separate from billing: it is only changed
    // by an administrator through the shop status. Renewing or paying never lifts it (billing never writes shops.status).
    if ($shop['status'] === 'cancelled' || $shop['status'] === 'suspended') {
        return ['state' => 'restricted', 'reason' => $shop['status'], 'kind' => 'administrative', 'enforced' => true, 'until' => null,
                'billing' => $billing];
    }
    return $billing + ['billing' => $billing];
}

/** The BILLING part of the access state only (coverage, overdue invoices, grace days, policy). kind = 'billing'. */
function billing_access_state(PDO $database, array $shop, string $today, array $settings): array
{
    $enforced = $settings['access_enforcement'] === 'restrict';
    $grace = (int) $settings['grace_days'];
    $periods = list_shop_subscriptions($database, (int) $shop['id']);
    $summary = summarise_subscription($periods, $today);
    $problem = null;
    $since = null;
    if (!subscription_covers_today($summary)) {
        $problem = $summary['status'] === 'none' ? 'no_subscription' : ($summary['status'] === 'upcoming' ? 'not_started' : 'expired');
        $since = $summary['status'] === 'expired' ? add_days($summary['period']['end_date'], 1) : null;
    } else {
        // An invoice of the period running now (or an earlier one) that is overdue
        $billing = shop_billing($database, (int) $shop['id'], $today);
        foreach ($billing['invoices'] as $invoice) {
            if ($invoice['status'] === 'overdue' && $invoice['description']['start_date'] <= $today) {
                $problem = 'overdue';
                $since = add_days($invoice['due_date'], 1);
                break;
            }
        }
    }
    if ($problem === null) {
        return ['state' => 'full', 'reason' => 'ok', 'kind' => null, 'enforced' => $enforced, 'until' => null];
    }
    $grace_until = $since !== null ? add_days($since, $grace - 1) : null;
    if ($since !== null && $grace > 0 && $today <= $grace_until) {
        return ['state' => 'grace', 'reason' => $problem, 'kind' => 'billing', 'enforced' => $enforced, 'until' => $grace_until];
    }
    return ['state' => $enforced ? 'restricted' : 'grace', 'reason' => $problem, 'kind' => 'billing', 'enforced' => $enforced, 'until' => null];
}

/* ---------- Reminders (in-app only) ---------- */

/**
 * Creates the reminders that are due for one shop and returns nothing. Each reminder exists once (dedupe_key):
 *   expiry_reminder  at each configured number of days before the coverage end (only the nearest step is created)
 *   expired          once the coverage has ended
 *   overdue          once per overdue invoice
 * No email or SMS is sent by this function.
 */
function refresh_subscription_notices(PDO $database, int $shop_id, string $today, ?array $settings = null): void
{
    $settings ??= get_billing_settings($database);
    $periods = list_shop_subscriptions($database, $shop_id);
    $summary = summarise_subscription($periods, $today);
    $insert = $database->prepare(
        'INSERT INTO subscription_notices (shop_id, kind, dedupe_key, days, ref_date) VALUES (:shop, :kind, :key, :days, :ref)
         ON CONFLICT (dedupe_key) DO NOTHING'
    );
    if (subscription_covers_today($summary)) {
        $left = days_between($today, $summary['covered_until']);
        $steps = array_values(array_filter($settings['reminder_days'], fn ($d) => $d >= $left));
        if ($steps !== []) {
            $step = min($steps);
            $insert->execute(['shop' => $shop_id, 'kind' => 'expiry_reminder', 'key' => "expiry:$shop_id:{$summary['covered_until']}:$step",
                'days' => $left, 'ref' => $summary['covered_until']]);
        }
    } elseif ($summary['status'] === 'expired') {
        $end = $summary['period']['end_date'];
        $insert->execute(['shop' => $shop_id, 'kind' => 'expired', 'key' => "expired:$shop_id:$end", 'days' => days_between($end, $today), 'ref' => $end]);
    }
    foreach (shop_billing($database, $shop_id, $today)['invoices'] as $invoice) {
        if ($invoice['status'] === 'overdue') {
            $insert->execute(['shop' => $shop_id, 'kind' => 'overdue', 'key' => "overdue:{$invoice['id']}",
                'days' => $invoice['days_overdue'], 'ref' => $invoice['due_date']]);
        }
    }
}

function list_subscription_notices(PDO $database, int $shop_id, bool $unread_only = false): array
{
    $statement = $database->prepare('SELECT * FROM subscription_notices WHERE shop_id = :id' . ($unread_only ? ' AND read_at IS NULL' : '')
        . ' ORDER BY created_at DESC, id DESC LIMIT 50');
    $statement->execute(['id' => $shop_id]);
    return $statement->fetchAll();
}

function mark_subscription_notices_read(array $account, int $shop_id): int
{
    $statement = get_database_connection()->prepare('UPDATE subscription_notices SET read_at = now(), read_by = :account WHERE shop_id = :shop AND read_at IS NULL');
    $statement->execute(['account' => $account['id'], 'shop' => $shop_id]);
    return $statement->rowCount();
}

/* ---------- One shop, everything (admin details page and the manager's page) ---------- */

function shop_subscription_details(PDO $database, int $shop_id, string $today): ?array
{
    $statement = $database->prepare('SELECT * FROM shops WHERE id = :id');
    $statement->execute(['id' => $shop_id]);
    $shop = $statement->fetch();
    if ($shop === false) {
        return null;
    }
    $statement = $database->prepare("SELECT display_name_ar, display_name_en, email, phone, status FROM accounts WHERE shop_id = :id AND role = 'manager' ORDER BY id LIMIT 1");
    $statement->execute(['id' => $shop_id]);
    $manager = $statement->fetch() ?: null;
    $periods = list_shop_subscriptions($database, $shop_id);
    $summary = summarise_subscription($periods, $today);
    $statement = $database->prepare(
        'SELECT s.*, v.version, v.name_ar, v.name_en, v.features, v.max_branches, v.max_users, v.modules
           FROM subscriptions s LEFT JOIN subscription_plan_versions v ON v.id = s.plan_version_id
          WHERE s.shop_id = :id ORDER BY s.start_date, s.id'
    );
    $statement->execute(['id' => $shop_id]);
    $all_periods = array_map(function ($row) {
        $row['features'] = json_decode((string) $row['features'], true) ?: [];
        $row['modules'] = normalize_plan_modules($row['modules']);
        return $row;
    }, $statement->fetchAll());
    $by_id = array_column($all_periods, null, 'id');
    $current = $summary['period'] !== null && subscription_covers_today($summary) ? $by_id[$summary['period']['id']] : null;
    $scheduled = array_values(array_filter($all_periods, fn ($p) => !$p['voided'] && $p['start_date'] > $today));
    $billing = shop_billing($database, $shop_id, $today);
    $statement = $database->prepare(
        'SELECT e.*, a.display_name_ar AS actor_name_ar, a.display_name_en AS actor_name_en
           FROM subscription_events e LEFT JOIN accounts a ON a.id = e.actor_id WHERE e.shop_id = :id ORDER BY e.created_at DESC, e.id DESC'
    );
    $statement->execute(['id' => $shop_id]);
    $events = array_map(function ($row) {
        $row['details'] = json_decode($row['details'], true) ?: [];
        return $row;
    }, $statement->fetchAll());
    $invoice_by_period = array_column($billing['invoices'], null, 'subscription_id');
    return [
        'shop' => $shop, 'manager' => $manager, 'summary' => $summary, 'periods' => $all_periods, 'current' => $current,
        'scheduled' => $scheduled, 'usage' => shop_usage($database, $shop_id), 'billing' => $billing,
        'current_invoice' => $current !== null ? ($invoice_by_period[$current['id']] ?? null) : null,
        'payment_status' => shop_payment_status($billing['invoices'], $current), 'events' => $events,
        'access' => shop_access_state($database, $shop, $today), 'outstanding_fils' => array_sum(array_column($billing['invoices'], 'balance_fils')),
    ];
}

/* ---------- Overview for the administrator ---------- */

/**
 * One row per shop (not cancelled): plan, cycle, agreed price, current period, coverage end, remaining days,
 * subscription status, payment status, balance. Filtered, sorted and paginated in PHP (a few hundred shops).
 * $filters: search, plan, status, payment, expiry ('' | '7' | '30' | '90' | 'expired'), sort, direction, page.
 */
function subscription_overview(array $filters, string $today, int $per_page = 25): array
{
    $database = get_database_connection();
    $settings = get_billing_settings($database);
    // The same periods as the status (not voided), to find where the CONTINUOUS coverage that covers today began
    $periods_by_shop = [];
    foreach ($database->query('SELECT sub.shop_id, sub.start_date, sub.end_date FROM subscriptions sub WHERE TRUE' . not_voided_condition()
        . ' ORDER BY sub.shop_id, sub.start_date, sub.id') as $p) {
        $periods_by_shop[(int) $p['shop_id']][] = $p;
    }
    $rows = [];
    foreach (list_shop_subscriptions_for_admin(['search' => $filters['search'] ?? '', 'status' => null], $today) as $shop) {
        $summary = $shop['subscription'];
        $period = $summary['period'];
        $statement = $database->prepare(
            'SELECT s.billing_cycle, s.cycles, s.agreed_price_fils, s.is_complimentary, v.name_ar, v.name_en, v.version FROM subscriptions s
               LEFT JOIN subscription_plan_versions v ON v.id = s.plan_version_id WHERE s.id = :id'
        );
        $extra = [];
        if ($period !== null) {
            $statement->execute(['id' => $period['id']]);
            $extra = $statement->fetch() ?: [];
        }
        $billing = shop_billing($database, (int) $shop['id'], $today);
        $covering = subscription_covers_today($summary) ? $period + $extra : null;
        $status = $summary['status'];   // Coverage only; a suspension is the shop status (shown and filtered separately)
        $has_scheduled = $summary['next_period'] !== null || $summary['status'] === 'upcoming';
        // Start of the continuous coverage covering today: the current period, extended back over periods that end
        // the day before (or overlap). null when nothing covers today.
        $coverage_start = null;
        if (subscription_covers_today($summary)) {
            $coverage_start = $period['start_date'];
            $periods = $periods_by_shop[(int) $shop['id']] ?? [];
            do {
                $moved = false;
                foreach ($periods as $p) {
                    if ($p['start_date'] < $coverage_start && $p['end_date'] >= add_days($coverage_start, -1)) {
                        $coverage_start = $p['start_date'];
                        $moved = true;
                    }
                }
            } while ($moved);
        }
        $rows[] = [
            'shop_id' => (int) $shop['id'], 'name_ar' => $shop['name_ar'], 'name_en' => $shop['name_en'], 'cr_number' => $shop['cr_number'],
            'shop_status' => $shop['status'], 'plan' => $period['plan'] ?? null,
            'plan_name_ar' => $extra['name_ar'] ?? null, 'plan_name_en' => $extra['name_en'] ?? null,
            'billing_cycle' => $extra['billing_cycle'] ?? null, 'agreed_price_fils' => isset($extra['agreed_price_fils']) ? (int) $extra['agreed_price_fils'] : null,
            'period_start' => $period['start_date'] ?? null, 'period_end' => $period['end_date'] ?? null,
            'covered_until' => $summary['covered_until'], 'remaining_days' => $summary['remaining_days'], 'coverage_start' => $coverage_start,
            'status' => $status, 'scheduled' => $has_scheduled,
            'payment_status' => shop_payment_status($billing['invoices'], $covering),
            'balance_fils' => array_sum(array_column($billing['invoices'], 'balance_fils')),
            'access' => shop_access_state($database, $shop, $today, $settings),
        ];
    }
    $cards = [
        'active' => count(array_filter($rows, fn ($r) => in_array($r['status'], ['valid', 'expiring'], true))),
        'expiring' => count(array_filter($rows, fn ($r) => $r['status'] === 'expiring')),
        'expired' => count(array_filter($rows, fn ($r) => $r['status'] === 'expired')),
        'scheduled' => count(array_filter($rows, fn ($r) => $r['scheduled'])),
        'outstanding_fils' => array_sum(array_column($rows, 'balance_fils')),
        'outstanding_shops' => count(array_filter($rows, fn ($r) => $r['balance_fils'] > 0)),
    ];
    $rows = array_values(array_filter($rows, function ($row) use ($filters) {
        if (($filters['plan'] ?? '') !== '' && $row['plan'] !== $filters['plan']) {
            return false;
        }
        if (($filters['status'] ?? '') !== '') {
            $wanted = $filters['status'];
            $matches = match ($wanted) {
                'active' => in_array($row['status'], ['valid', 'expiring'], true),
                'suspended' => $row['shop_status'] === 'suspended',
                'scheduled' => $row['scheduled'],   // has a period waiting to start (may also be covered today)
                default => $row['status'] === $wanted,
            };
            if (!$matches) {
                return false;
            }
        }
        if (($filters['payment'] ?? '') === 'outstanding') {   // recorded unpaid invoice balances
            if ($row['balance_fils'] <= 0) {
                return false;
            }
        } elseif (($filters['payment'] ?? '') !== '' && $row['payment_status'] !== $filters['payment']) {
            return false;
        }
        $expiry = $filters['expiry'] ?? '';
        if ($expiry === 'expired' && $row['status'] !== 'expired') {
            return false;
        }
        if (ctype_digit($expiry) && !($row['covered_until'] !== null && $row['remaining_days'] !== null && $row['remaining_days'] <= (int) $expiry
            && in_array($row['status'], ['valid', 'expiring'], true))) {
            return false;
        }
        return true;
    }));
    $sort = in_array($filters['sort'] ?? '', ['name', 'plan', 'covered_until', 'remaining_days', 'status', 'payment_status', 'balance'], true)
        ? $filters['sort'] : 'covered_until';
    $direction = ($filters['direction'] ?? 'asc') === 'desc' ? -1 : 1;
    usort($rows, function ($a, $b) use ($sort, $direction) {
        $key = fn ($r) => match ($sort) {
            'name' => mb_strtolower($r['name_en']), 'plan' => (string) $r['plan'], 'covered_until' => $r['covered_until'] ?? $r['period_end'] ?? '0000',
            'remaining_days' => $r['remaining_days'] ?? PHP_INT_MIN, 'status' => $r['status'], 'payment_status' => $r['payment_status'],
            'balance' => $r['balance_fils'],
        };
        return ($key($a) <=> $key($b)) * $direction ?: $a['shop_id'] <=> $b['shop_id'];
    });
    $total = count($rows);
    $pages = max(1, (int) ceil($total / $per_page));
    $page = min(max(1, (int) ($filters['page'] ?? 1)), $pages);
    return ['cards' => $cards, 'rows' => $rows, 'page_rows' => array_slice($rows, ($page - 1) * $per_page, $per_page),
            'total' => $total, 'page' => $page, 'pages' => $pages, 'sort' => $sort, 'direction' => $direction === 1 ? 'asc' : 'desc',
            'settings' => $settings];
}
