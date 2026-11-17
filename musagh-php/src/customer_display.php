<?php
/*
 * Customer display (FR16-FR18): a read-only screen that shows the customer the current quotation.
 *
 * PAIRING: ONE DISPLAY PER CASHIER TAB
 *   Several cashiers may share one branch account, and several cashier tabs may share one browser (and
 *   therefore one PHP session). So a display is bound to a CASHIER CONTEXT issued by the server for one tab:
 *     - context key: 32 random bytes, kept by that tab only (sessionStorage, survives a refresh);
 *     - tab nonce:   32 random bytes, ROTATED by the server every time a tab loads ("claim").
 *   Every cashier request (publish, heartbeat, cancel, completion) must send both, in the X-Cashier-Context
 *   and X-Cashier-Nonce headers, AND come from the same PHP session ($_SESSION['customer_display_key']) and
 *   account. Only the SHA-256 hashes are stored. Opening a display in another tab creates another context,
 *   so it never revokes or overwrites the first one.
 *
 *   Duplicated tabs: a duplicated tab copies sessionStorage. The browser side detects the still-open
 *   original (BroadcastChannel) and drops the copied context. If two tabs ever hold the same context anyway,
 *   the server's nonce rotation leaves only the most recently loaded tab working; the other gets
 *   CONTEXT_MOVED and stops. Two tabs can never silently share one display.
 *
 * DISPLAY TOKEN
 *   32 random bytes, shown once to the cashier's browser, which puts it in the display window's URL
 *   fragment (#...). Fragments are never sent to the server or in the Referer header, so the token does
 *   not appear in server logs. The display then sends it in the X-Display-Token header. Only its SHA-256
 *   hash is stored. It expires after DISPLAY_SESSION_HOURS and is revoked on logout or loss of access.
 *
 * WHAT THE CUSTOMER SEES
 *   Only the values listed in quotation_for_customer(): never cost, profit, supplier, internal notes,
 *   customer data or other inventory. The cashier receives exactly the same stored values, so both
 *   screens always show the same server-calculated numbers (made with the shared pricing functions).
 *
 * ORDER OF UPDATES
 *   Each cashier update carries an increasing sequence number; the server ignores an update older than
 *   the last one applied (last_cashier_seq). The display ignores answers older than what it shows (state_version).
 *
 * The sales workflow (sales.php) is not built yet. docs/customer-display-integration.md explains how it
 * should call build_sale_quotation(), publish_customer_display_quotation() and show_customer_display_thank_you().
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/activity.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/pricing.php';
require_once __DIR__ . '/gold_rates.php';
require_once __DIR__ . '/shop_settings.php';
require_once __DIR__ . '/item_types.php';

const DISPLAY_SESSION_HOURS = 12;              // Same as the longest sign-in session
const CASHIER_HEARTBEAT_TIMEOUT_SECONDS = 45;  // No news from the cashier for this long: "not connected"
const THANK_YOU_SECONDS = 8;                   // Thank-you screen after a completed sale
const MAX_QUOTATION_ITEMS = 50;
const MAX_DISPLAYS_PER_SESSION = 10;           // Open displays (cashier tabs) per sign-in session

/* ---------- The cashier's side (signed in, with the "sell" permission) ---------- */

/** The active branch the cashier sells in: a branch account's own branch, or the manager's selected branch. */
function get_selling_branch(array $account): ?array
{
    require_once __DIR__ . '/navigation.php';
    $branch = get_active_branch($account, list_account_branches($account));
    return $branch !== null && $branch['is_active'] ? $branch : null;
}

/** The random key that ties displays to this PHP sign-in session (so logout can revoke them all). */
function get_cashier_display_key(): string
{
    if (empty($_SESSION['customer_display_key'])) {
        $_SESSION['customer_display_key'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['customer_display_key'];
}

/** The tab's context key and nonce from the request headers ('' when missing or malformed). */
function read_cashier_context_headers(): array
{
    $context = (string) ($_SERVER['HTTP_X_CASHIER_CONTEXT'] ?? '');
    $nonce = (string) ($_SERVER['HTTP_X_CASHIER_NONCE'] ?? '');
    return [
        preg_match('/^[0-9a-f]{64}$/', $context) === 1 ? $context : '',
        preg_match('/^[0-9a-f]{64}$/', $nonce) === 1 ? $nonce : '',
    ];
}

/** The open display of ONE cashier context, in this session, for this account (null when none). */
function find_context_display(array $account, string $context): ?array
{
    if ($context === '' || empty($_SESSION['customer_display_key'])) {
        return null;
    }
    $statement = get_database_connection()->prepare(
        'SELECT * FROM customer_display_sessions
          WHERE context_key_hash = :context AND cashier_key_hash = :key AND account_id = :account_id
            AND revoked_at IS NULL AND expires_at > now()'
    );
    $statement->execute([
        'context' => hash('sha256', $context), 'key' => hash('sha256', $_SESSION['customer_display_key']), 'account_id' => $account['id'],
    ]);
    $row = $statement->fetch();
    return $row === false ? null : $row;
}

/**
 * The display of the tab making this request. Checks the context, the tab nonce, the session and the account.
 * Returns ['display' => row] or ['error' => DISPLAY_NOT_OPEN | CONTEXT_MOVED].
 */
function find_cashier_display_for_request(array $account): array
{
    [$context, $nonce] = read_cashier_context_headers();
    $display = find_context_display($account, $context);
    if ($display === null) {
        return ['error' => 'DISPLAY_NOT_OPEN'];
    }
    if ($nonce === '' || !hash_equals((string) $display['tab_nonce_hash'], hash('sha256', $nonce))) {
        return ['error' => 'CONTEXT_MOVED'];   // Another tab loaded with this context later: this tab must stop
    }
    return ['display' => $display];
}

/**
 * For the cashier API endpoints: the signed-in account (with "sell") and THIS TAB's open display.
 * Answers with an error (and stops) when the tab has no open display, lost it to another tab,
 * or the cashier changed branch since opening it.
 */
function require_cashier_display_api(): array
{
    $account = require_capability_api('sell');
    require_valid_csrf_token();
    $found = find_cashier_display_for_request($account);
    if (isset($found['error'])) {
        send_json(['error' => $found['error']], 409);
    }
    $branch = get_selling_branch($account);
    if ($branch === null || (int) $branch['id'] !== (int) $found['display']['branch_id']) {
        send_json(['error' => 'DISPLAY_BRANCH_CHANGED'], 409);
    }
    return [$account, $found['display']];
}

/** The cashier's update number: a positive whole number that grows with every update. */
function read_display_seq(array $data): int
{
    $seq = $data['seq'] ?? null;
    if (!is_int($seq) || $seq <= 0) {
        send_json(['error' => 'VALIDATION', 'fields' => ['seq' => 'invalid_choice']], 422);
    }
    return $seq;
}

/**
 * Opens (pairs) a display for ONE cashier tab and returns the plain token, context key and tab nonce (shown once).
 *  - No context (a new tab): a new context is created. Other tabs' displays are NOT touched.
 *  - The tab's own context and current nonce: that tab's previous display is replaced (same context).
 *  - A context whose display belongs to another tab (wrong nonce): refused with CONTEXT_IN_USE,
 *    so a duplicated tab can never take over or revoke the original tab's display.
 * Returns ['token', 'context', 'nonce', 'display_id'] or ['error' => code].
 */
function open_customer_display(array $account, array $branch, string $context, string $nonce): array
{
    $key_hash = hash('sha256', get_cashier_display_key());
    $database = get_database_connection();
    $database->beginTransaction();
    try {
        $previous = find_context_display($account, $context);
        if ($previous !== null && ($nonce === '' || !hash_equals((string) $previous['tab_nonce_hash'], hash('sha256', $nonce)))) {
            $database->rollBack();
            return ['error' => 'CONTEXT_IN_USE'];
        }
        if ($previous !== null) {
            $database->prepare('UPDATE customer_display_sessions SET revoked_at = now() WHERE id = :id')->execute(['id' => $previous['id']]);
        } else {
            $context = bin2hex(random_bytes(32));   // A new tab context, issued by the server
        }

        $statement = $database->prepare('SELECT COUNT(*) FROM customer_display_sessions WHERE cashier_key_hash = :key AND revoked_at IS NULL AND expires_at > now()');
        $statement->execute(['key' => $key_hash]);
        if ((int) $statement->fetchColumn() >= MAX_DISPLAYS_PER_SESSION) {
            $database->rollBack();
            return ['error' => 'TOO_MANY_DISPLAYS'];
        }

        $token = bin2hex(random_bytes(32));
        $new_nonce = bin2hex(random_bytes(32));
        $statement = $database->prepare(
            "INSERT INTO customer_display_sessions
                    (token_hash, cashier_key_hash, context_key_hash, tab_nonce_hash, account_id, shop_id, branch_id, expires_at)
             VALUES (:token_hash, :key, :context, :nonce, :account_id, :shop_id, :branch_id, now() + make_interval(hours => :hours))
             RETURNING id"
        );
        $statement->execute([
            'token_hash' => hash('sha256', $token), 'key' => $key_hash, 'context' => hash('sha256', $context),
            'nonce' => hash('sha256', $new_nonce), 'account_id' => $account['id'], 'shop_id' => $account['shop_id'],
            'branch_id' => $branch['id'], 'hours' => DISPLAY_SESSION_HOURS,
        ]);
        $display_id = (int) $statement->fetchColumn();
        // Tokens, context keys and nonces are never written to the log, only the display's number
        log_activity(['branch_id' => $branch['id']] + $account, 'customer_display_opened', 'customer_display', (string) $display_id);
        $database->commit();
    } catch (Throwable $error) {
        $database->rollBack();
        throw $error;
    }
    return ['display_id' => $display_id, 'token' => $token, 'context' => $context, 'nonce' => $new_nonce];
}

/**
 * A tab loaded (first load, refresh, or a duplicate that kept a copied context): the server gives that tab a
 * NEW nonce. Any other tab still holding the old nonce is rejected from now on (CONTEXT_MOVED).
 * Returns ['nonce' => new nonce] or ['error' => DISPLAY_NOT_OPEN | CONTEXT_MOVED].
 */
function claim_cashier_context(array $account, string $context, string $nonce): array
{
    $display = find_context_display($account, $context);
    if ($display === null) {
        return ['error' => 'DISPLAY_NOT_OPEN'];
    }
    $new_nonce = bin2hex(random_bytes(32));
    $statement = get_database_connection()->prepare(
        'UPDATE customer_display_sessions SET tab_nonce_hash = :new, last_cashier_seen_at = now()
          WHERE id = :id AND tab_nonce_hash = :old AND revoked_at IS NULL'
    );
    $statement->execute(['new' => hash('sha256', $new_nonce), 'id' => $display['id'], 'old' => hash('sha256', $nonce)]);
    return $statement->rowCount() === 1 ? ['nonce' => $new_nonce] : ['error' => 'CONTEXT_MOVED'];
}

/**
 * Saves a new customer-facing state if $seq is newer than the last applied cashier update.
 * Returns the new version, or null when the update was older (ignored).
 */
function save_display_state(int $display_id, int $seq, array $state): ?int
{
    $statement = get_database_connection()->prepare(
        'UPDATE customer_display_sessions
            SET state = :state, state_version = state_version + 1, last_cashier_seq = :seq, last_cashier_seen_at = now()
          WHERE id = :id AND last_cashier_seq < :seq_check AND revoked_at IS NULL
          RETURNING state_version'
    );
    $statement->execute(['state' => json_encode($state, JSON_UNESCAPED_UNICODE), 'seq' => $seq, 'seq_check' => $seq, 'id' => $display_id]);
    $version = $statement->fetchColumn();
    return $version === false ? null : (int) $version;
}

/** Shows a quotation (from build_sale_quotation()) on the tab's display. */
function publish_customer_display_quotation(array $display, int $seq, array $quotation): ?int
{
    return save_display_state((int) $display['id'], $seq, ['mode' => 'quotation', 'quotation' => $quotation]);
}

/** Sale cancelled (or cart emptied): back to the welcome screen. Nothing of the old sale is kept. */
function clear_customer_display(array $display, int $seq): ?int
{
    return save_display_state((int) $display['id'], $seq, ['mode' => 'welcome']);
}

/**
 * Call ONLY after the sale has been saved successfully (after COMMIT), with the display of the tab that sent
 * the sale (find_cashier_display_for_request()). Shows a short thank-you screen, then the welcome screen.
 * If saving the sale fails, do not call this: the quotation stays on screen.
 */
function show_customer_display_thank_you(array $display, int $seq): ?int
{
    return save_display_state((int) $display['id'], $seq, ['mode' => 'thank_you', 'until' => time() + THANK_YOU_SECONDS]);
}

/** The cashier tab is still open (called every few seconds). */
function touch_cashier_display(array $display): void
{
    get_database_connection()->prepare('UPDATE customer_display_sessions SET last_cashier_seen_at = now() WHERE id = :id')
        ->execute(['id' => $display['id']]);
}

/** The cashier closes ONE tab's display (only that context; other tabs keep theirs). */
function revoke_customer_display(array $display): void
{
    get_database_connection()->prepare('UPDATE customer_display_sessions SET revoked_at = now() WHERE id = :id')
        ->execute(['id' => $display['id']]);
}

/** Logout: every display opened from this browser session (all its tabs) stops working at once. */
function revoke_customer_displays_for_current_session(): void
{
    if (empty($_SESSION['customer_display_key'])) {
        return;
    }
    get_database_connection()->prepare('UPDATE customer_display_sessions SET revoked_at = now() WHERE cashier_key_hash = :key AND revoked_at IS NULL')
        ->execute(['key' => hash('sha256', $_SESSION['customer_display_key'])]);
}

/* ---------- Quotation (shared pricing; also meant for the future sales page) ---------- */

/**
 * Prices the given item codes for a sale in $branch_id with the shared pricing functions
 * (karat_rate_from_24k, price_item_line, price_quote) and the shop's tax settings.
 * Every item must belong to the account's shop and to this branch, and be "available".
 * The discount must be within the branch limit (bigger discounts need manager approval in the sales workflow).
 *
 * Returns ['quotation' => customer-facing values] or ['error' => code, 'code' => the item code concerned].
 */
function build_sale_quotation(array $account, int $branch_id, array $item_codes, int $discount_fils): array
{
    $codes = array_values(array_map(fn ($code) => strtoupper(trim((string) $code)), $item_codes));
    if (count($codes) > MAX_QUOTATION_ITEMS) {
        return ['error' => 'TOO_MANY_ROWS'];
    }
    if (count($codes) !== count(array_unique($codes))) {
        return ['error' => 'DUPLICATE_ITEM'];
    }
    if ($codes === []) {
        return ['error' => 'EMPTY_SALE'];
    }

    $database = get_database_connection();
    $statement = $database->prepare('SELECT * FROM items WHERE code = :code');
    $items = [];
    foreach ($codes as $code) {
        $statement->execute(['code' => $code]);
        $item = $statement->fetch();
        // Items of another shop answer "not found", so codes of other shops cannot be probed
        if ($item === false || (int) $item['shop_id'] !== (int) $account['shop_id']) {
            return ['error' => 'ITEM_NOT_FOUND', 'code' => $code];
        }
        if ((int) $item['branch_id'] !== $branch_id) {
            return ['error' => 'ITEM_WRONG_BRANCH', 'code' => $code];
        }
        if ($item['status'] !== 'available') {
            return ['error' => 'ITEM_NOT_AVAILABLE', 'code' => $code];
        }
        $items[] = $item;
    }

    $settings = get_shop_settings((int) $account['shop_id']);
    $rate = get_latest_gold_rate();
    if (get_gold_rate_status($rate, (int) $settings['rate_max_age_hours']) !== 'fresh') {
        return ['error' => $rate === null ? 'NO_RATE' : 'RATE_UNAVAILABLE'];
    }
    $rate_24k = (int) $rate['price_per_unit_fils'];

    $lines = [];
    foreach ($items as $item) {
        $karat_rate = karat_rate_from_24k($rate_24k, (int) $item['karat']);
        $lines[] = price_item_line([
            'weight_mg'    => (int) $item['weight_mg'],
            'making_basis' => $item['making_basis'],
            'making_value' => (int) $item['making_value'],
            'fees_fils'    => (int) $item['fees_fils'],
        ], $karat_rate) + ['karat_rate_fils' => $karat_rate];
    }

    $subtotal = array_sum(array_column($lines, 'subtotal_fils'));
    if ($discount_fils > $subtotal) {
        return ['error' => 'DISCOUNT_EXCEEDS_SUBTOTAL'];
    }
    $statement = $database->prepare('SELECT discount_limit_bp FROM branches WHERE id = :id');
    $statement->execute(['id' => $branch_id]);
    if ($discount_fils > 0 && !is_within_discount_limit($discount_fils, $subtotal, (int) $statement->fetchColumn())) {
        return ['error' => 'DISCOUNT_NEEDS_APPROVAL'];
    }

    $tax = get_tax_rule($settings);
    $quote = price_quote($lines, $discount_fils, $tax);
    return ['quotation' => quotation_for_customer($items, $quote, $tax, $rate, list_item_types((int) $account['shop_id']))];
}

/**
 * The ONLY values that leave the server for the customer display (an explicit list).
 * Cost, supplier, item IDs, branch stock and anything else about the item are left out on purpose.
 */
function quotation_for_customer(array $items, array $quote, array $tax, array $rate, array $types): array
{
    $lines = [];
    foreach ($quote['lines'] as $index => $line) {
        $item = $items[$index];
        [$type_ar, $type_en] = get_item_type_names($types, $item['item_type']);
        $lines[] = [
            'code'            => $item['code'],
            'type_ar'         => $type_ar,
            'type_en'         => $type_en,
            'description_ar'  => $item['description_ar'],
            'description_en'  => $item['description_en'],
            'karat'           => (int) $item['karat'],
            'weight_mg'       => (int) $item['weight_mg'],
            'karat_rate_fils' => $line['karat_rate_fils'],   // Reference gold price per gram for this karat
            'gold_fils'       => $line['gold_fils'],
            'making_fils'     => $line['making_fils'],
            'fees_fils'       => $line['fees_fils'],
            'discount_fils'   => $line['discount_fils'],
            'vat_fils'        => $line['vat_fils'],
            'total_fils'      => $line['total_fils'],
        ];
    }
    return [
        'lines'      => $lines,
        'totals'     => $quote['totals'],
        'tax'        => ['enabled' => $tax['enabled'], 'rate_bp' => $tax['rate_bp']],
        'rate'       => ['source' => $rate['source'], 'updated_at' => gmdate('c', strtotime($rate['provider_updated_at'] ?? $rate['fetched_at']))],
        'priced_at'  => gmdate('c'),
        'is_final'   => false,   // A quotation until the sale is completed
    ];
}

/* ---------- The display's side (no sign-in: only the display token) ---------- */

/** Can the account that opened this display still sell in this shop and branch? */
function display_owner_still_allowed(array $display): bool
{
    $statement = get_database_connection()->prepare(
        'SELECT a.*, s.status AS shop_status, b.is_active AS branch_is_active
           FROM accounts a
           LEFT JOIN shops s ON s.id = a.shop_id
           LEFT JOIN branches b ON b.id = a.branch_id
          WHERE a.id = :id'
    );
    $statement->execute(['id' => $display['account_id']]);
    $account = $statement->fetch();
    if ($account === false || !account_may_sign_in($account) || !account_can($account, 'sell')) {
        return false;
    }
    if ((int) $account['shop_id'] !== (int) $display['shop_id']) {
        return false;
    }
    // A branch account must still belong to the display's branch; the branch must still be active
    if ($account['role'] === 'branch' && (int) $account['branch_id'] !== (int) $display['branch_id']) {
        return false;
    }
    $statement = get_database_connection()->prepare('SELECT is_active FROM branches WHERE id = :id');
    $statement->execute(['id' => $display['branch_id']]);
    return $statement->fetchColumn() === true;
}

/**
 * What the display shows now, for the token it sends. Checked on EVERY request:
 * token, expiry, revocation, and that its cashier may still sell (account, shop suspension, branch, permission).
 *
 * Returns one of:
 *   ['status' => 'invalid']                      the display must be paired again (nothing else is shown)
 *   ['status' => 'cashier_offline', ...]         the cashier page is closed or lost connection: no prices shown
 *   ['status' => 'unchanged', 'version' => n]    nothing new since version $since
 *   ['status' => 'ok', 'version' => n, 'state' => [...], 'shop' => [...], 'branch' => [...]]
 */
function get_display_state(string $token, int $since): array
{
    if (!preg_match('/^[0-9a-f]{64}$/', $token)) {
        return ['status' => 'invalid'];
    }
    $database = get_database_connection();
    $statement = $database->prepare(
        "SELECT d.*, EXTRACT(EPOCH FROM (now() - d.last_cashier_seen_at)) AS seconds_since_cashier,
                s.name_ar AS shop_name_ar, s.name_en AS shop_name_en, b.name_ar AS branch_name_ar, b.name_en AS branch_name_en
           FROM customer_display_sessions d
           JOIN shops s ON s.id = d.shop_id
           JOIN branches b ON b.id = d.branch_id
          WHERE d.token_hash = :hash AND d.revoked_at IS NULL AND d.expires_at > now()"
    );
    $statement->execute(['hash' => hash('sha256', $token)]);
    $display = $statement->fetch();
    if ($display === false) {
        return ['status' => 'invalid'];
    }
    if (!display_owner_still_allowed($display)) {
        $database->prepare('UPDATE customer_display_sessions SET revoked_at = now() WHERE id = :id')->execute(['id' => $display['id']]);
        return ['status' => 'invalid'];
    }

    $names = [
        'shop'   => ['name_ar' => $display['shop_name_ar'], 'name_en' => $display['shop_name_en']],
        'branch' => ['name_ar' => $display['branch_name_ar'], 'name_en' => $display['branch_name_en']],
    ];
    if ((float) $display['seconds_since_cashier'] > CASHIER_HEARTBEAT_TIMEOUT_SECONDS) {
        return ['status' => 'cashier_offline'] + $names;   // Never show an old quotation as current
    }

    $version = (int) $display['state_version'];
    if ($since === $version) {
        return ['status' => 'unchanged', 'version' => $version];
    }
    $state = json_decode($display['state'], true);
    if ($state['mode'] === 'thank_you') {
        $state['seconds_left'] = max(0, $state['until'] - time());
        if ($state['seconds_left'] === 0) {
            $state = ['mode' => 'welcome'];   // The thank-you time is over: never bring the old sale back
        }
        unset($state['until']);
    }
    return ['status' => 'ok', 'version' => $version, 'state' => $state] + $names;
}

/* ---------- Development tools ---------- */

/** The development-only test harness is available only when the server was started with MUSAGH_DEV_TOOLS=1. */
function dev_tools_enabled(): bool
{
    return getenv('MUSAGH_DEV_TOOLS') === '1';
}
