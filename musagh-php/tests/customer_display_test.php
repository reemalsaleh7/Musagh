<?php
/*
 * Customer display tests: one independent display per CASHIER TAB, identical server prices, update order,
 * cancel / complete / failed save, refresh and duplicated tabs, offline, expiry, logout, suspension and
 * permission removal.
 *
 * A "tab" here is a browser session (cookies) plus the tab's own context key and nonce, exactly what the
 * cashier page sends in the X-Cashier-Context / X-Cashier-Nonce headers. Two tabs of ONE browser share
 * the cookies but have different contexts.
 *
 * Needs a server started WITH development tools (for the simulated sale completion), e.g.:
 *   musagh-php\scripts\start-app-dev.cmd 8001
 *   set MUSAGH_TEST_URL=http://localhost:8001 && C:\xampp\php\php.exe musagh-php/tests/customer_display_test.php
 *
 * Everything it creates (CR numbers TEST-..., emails @musagh-test.invalid) is deleted at the end.
 * No sale, invoice or real record is created or changed. The latest real gold price may be fetched.
 */

require_once __DIR__ . '/test_helpers.php';
require_once __DIR__ . '/../src/database.php';
require_once __DIR__ . '/../src/gold_rates.php';
require_once __DIR__ . '/../src/pricing.php';
require_once __DIR__ . '/../src/shop_settings.php';

$suffix = bin2hex(random_bytes(4));
$password = random_password();

/* ---------- Test data ---------- */

function add_row(PDO $database, string $sql, array $params): int
{
    $statement = $database->prepare($sql . ' RETURNING id');
    $statement->execute($params);
    return (int) $statement->fetchColumn();
}

function add_seller(PDO $database, int $shop_id, ?int $branch_id, string $role, string $email, bool $can_sell, string $password): int
{
    return add_row($database,
        "INSERT INTO accounts (role, shop_id, branch_id, display_name_ar, display_name_en, email, password_hash, status, can_sell)
         VALUES (:role, :shop, :branch, 'كاشير', 'Cashier', :email, :hash, 'active', :sell)",
        ['role' => $role, 'shop' => $shop_id, 'branch' => $branch_id, 'email' => $email,
         'hash' => password_hash($password, PASSWORD_DEFAULT), 'sell' => $can_sell ? 't' : 'f']);
}

function add_item(PDO $database, int $shop_id, int $branch_id, string $code, array $values): int
{
    return add_row($database,
        "INSERT INTO items (code, shop_id, branch_id, item_type, description_ar, description_en, karat, weight_mg, supplier,
                            cost_fils, making_basis, making_value, fees_fils, status, created_by)
         VALUES (:code, :shop, :branch, :type, 'وصف', :description, :karat, :weight, 'SECRET-SUPPLIER-XYZ',
                 987654, :basis, :making, :fees, :status, (SELECT id FROM accounts WHERE shop_id = :shop2 LIMIT 1))",
        $values + ['code' => $code, 'description' => $code, 'shop' => $shop_id, 'shop2' => $shop_id, 'branch' => $branch_id]);
}

function setup_shop(PDO $database, string $label, string $suffix, string $password): array
{
    $shop = ['cr' => 'TEST-' . $label . '-' . $suffix];
    $shop['id'] = add_row($database, "INSERT INTO shops (name_ar, name_en, cr_number, status) VALUES (:ar, :en, :cr, 'active')",
        ['ar' => 'محل ' . $label, 'en' => 'Shop ' . $label, 'cr' => $shop['cr']]);
    $database->prepare('INSERT INTO shop_settings (shop_id) VALUES (:id)')->execute(['id' => $shop['id']]);
    $shop['branch_1'] = add_row($database, "INSERT INTO branches (shop_id, name_ar, name_en, discount_limit_bp) VALUES (:id, 'الفرع الأول', 'First branch', 1000)", ['id' => $shop['id']]);
    $shop['branch_2'] = add_row($database, "INSERT INTO branches (shop_id, name_ar, name_en, discount_limit_bp) VALUES (:id, 'الفرع الثاني', 'Second branch', 1000)", ['id' => $shop['id']]);
    $shop['manager_email'] = "manager-{$label}-{$suffix}" . TEST_EMAIL_DOMAIN;
    $shop['manager_id'] = add_seller($database, $shop['id'], null, 'manager', $shop['manager_email'], true, $password);
    $shop['seller_email'] = "seller-{$label}-{$suffix}" . TEST_EMAIL_DOMAIN;
    $shop['seller_id'] = add_seller($database, $shop['id'], $shop['branch_1'], 'branch', $shop['seller_email'], true, $password);
    $shop['seller_2_email'] = "seller2-{$label}-{$suffix}" . TEST_EMAIL_DOMAIN;
    add_seller($database, $shop['id'], $shop['branch_2'], 'branch', $shop['seller_2_email'], true, $password);
    $code = fn (int $n) => strtoupper("TCD-{$label}-{$suffix}-{$n}");   // Scanned codes are upper case
    $shop['codes'] = [$code(1), $code(2), $code(3), $code(4), $code(5)];
    add_item($database, $shop['id'], $shop['branch_1'], $code(1), ['type' => 'ring', 'karat' => 21, 'weight' => 4250, 'basis' => 'per_gram', 'making' => 2500, 'fees' => 1000, 'status' => 'available']);
    add_item($database, $shop['id'], $shop['branch_1'], $code(2), ['type' => 'bracelet', 'karat' => 22, 'weight' => 12800, 'basis' => 'per_item', 'making' => 15000, 'fees' => 0, 'status' => 'available']);
    add_item($database, $shop['id'], $shop['branch_1'], $code(3), ['type' => 'necklace', 'karat' => 18, 'weight' => 8100, 'basis' => 'percent_gold', 'making' => 1200, 'fees' => 500, 'status' => 'available']);
    add_item($database, $shop['id'], $shop['branch_2'], $code(4), ['type' => 'ring', 'karat' => 21, 'weight' => 3000, 'basis' => 'per_gram', 'making' => 2500, 'fees' => 0, 'status' => 'available']);
    add_item($database, $shop['id'], $shop['branch_1'], $code(5), ['type' => 'ring', 'karat' => 21, 'weight' => 3000, 'basis' => 'per_gram', 'making' => 2500, 'fees' => 0, 'status' => 'sold']);
    return $shop;
}

function delete_all_test_data(PDO $database, string $suffix): void
{
    $shops = implode(',', array_map('intval', $database->query("SELECT id FROM shops WHERE cr_number LIKE 'TEST-%-{$suffix}'")->fetchAll(PDO::FETCH_COLUMN))) ?: '0';
    $accounts = implode(',', array_map('intval', $database->query("SELECT id FROM accounts WHERE email LIKE '%{$suffix}" . TEST_EMAIL_DOMAIN . "'")->fetchAll(PDO::FETCH_COLUMN))) ?: '0';
    $database->exec("DELETE FROM customer_display_sessions WHERE shop_id IN ({$shops}) OR account_id IN ({$accounts})");
    $database->exec("DELETE FROM activity_log WHERE shop_id IN ({$shops}) OR account_id IN ({$accounts})");
    $database->exec("DELETE FROM items WHERE shop_id IN ({$shops})");
    $database->exec("DELETE FROM accounts WHERE id IN ({$accounts})");
    $database->exec("DELETE FROM branches WHERE shop_id IN ({$shops})");
    $database->exec("DELETE FROM shop_settings WHERE shop_id IN ({$shops})");
    $database->exec("DELETE FROM shops WHERE id IN ({$shops})");
    $database->prepare('DELETE FROM login_attempts WHERE email LIKE :pattern')->execute(['pattern' => '%' . TEST_EMAIL_DOMAIN]);
}

/* ---------- Tabs and displays ---------- */

$seq = 1000;
function next_seq(): int
{
    global $seq;
    return ++$seq;
}

/** A signed-in browser (one PHP session) with one cashier tab that has no context yet. */
function cashier(string $email, string $password): array
{
    $browser = new_browser();
    log_in($browser, $email, $password);
    http_request($browser, 'GET', '/inventory.php', null, false);   // Like opening a page: refreshes the CSRF token
    return $browser + ['context' => null, 'nonce' => null];
}

/** Another tab in the SAME browser: same cookies and session, but no context of its own yet. */
function new_tab(array $tab): array
{
    return ['context' => null, 'nonce' => null] + $tab;
}

/** POST from a tab: session cookies, CSRF token and the tab's own context headers (when it has a context). */
function tab_post(array &$tab, string $path, array $body = []): array
{
    $headers = ['Content-Type: application/json', 'X-CSRF-Token: ' . $tab['csrf']];
    if ($tab['context'] !== null) {
        $headers[] = 'X-Cashier-Context: ' . $tab['context'];
        $headers[] = 'X-Cashier-Nonce: ' . $tab['nonce'];
    }
    $curl = curl_init(BASE_URL . $path);
    curl_setopt_array($curl, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEFILE => $tab['cookie_file'], CURLOPT_COOKIEJAR => $tab['cookie_file'], CURLOPT_HTTPHEADER => $headers,
    ]);
    $response = curl_exec($curl);
    if ($response === false) {
        throw new RuntimeException('Cannot reach ' . BASE_URL . '. Is the PHP server running?');
    }
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    return ['status' => $status, 'json' => json_decode((string) $response, true) ?? []];
}

/** Opens (or reopens) THIS tab's display; the tab keeps the context and nonce the server returns. */
function open_display(array &$tab): string
{
    $response = tab_post($tab, '/api/customer-display/open.php');
    if ($response['status'] === 200) {
        $tab['context'] = $response['json']['context'];
        $tab['nonce'] = $response['json']['nonce'];
    }
    return (string) ($response['json']['token'] ?? '');
}

/** The tab loads again (refresh, or a duplicate that kept the copied context): the server rotates its nonce. */
function claim(array &$tab): array
{
    $response = tab_post($tab, '/api/customer-display/claim.php');
    if ($response['status'] === 200) {
        $tab['nonce'] = $response['json']['nonce'];
    }
    return $response;
}

function publish(array &$tab, array $codes, string $discount = '', ?int $seq = null): array
{
    return tab_post($tab, '/api/customer-display/publish.php', ['seq' => $seq ?? next_seq(), 'item_codes' => $codes, 'discount_bhd' => $discount]);
}

/** What the display window receives (no cookies at all, only the token header). */
function display_state(string $token, int $since = 0): array
{
    $curl = curl_init(BASE_URL . '/api/customer-display/state.php?since=' . $since);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['X-Display-Token: ' . $token]]);
    $body = (string) curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    return ['status' => $status, 'json' => json_decode($body, true) ?? [], 'body' => $body];
}

/** Sorts keys at every level, so two arrays can be compared strictly (===) whatever their key order.
 * Needed because PostgreSQL JSONB stores object keys in its own order; values and types are unchanged. */
function sorted_keys(array $value): array
{
    ksort($value);
    foreach ($value as $key => $inner) {
        if (is_array($inner)) {
            $value[$key] = sorted_keys($inner);
        }
    }
    return $value;
}

/** Item codes are not sent to the display; the test items use their code as the English description. */
function shown_codes(array $state): array
{
    return array_column($state['json']['state']['quotation']['lines'] ?? [], 'description_en');
}

/* ---------- Tests ---------- */

function test_access_and_pairing(PDO $database, array $a, string $password): void
{
    echo "\nAccess, pairing and token security\n";
    $visitor = new_browser() + ['context' => null, 'nonce' => null];
    check('visitors cannot open a display (401)', tab_post($visitor, '/api/customer-display/open.php')['status'] === 401);
    $tab = cashier($a['seller_email'], $password);
    $wrong = $tab;
    $wrong['csrf'] = 'wrong';
    check('opening needs the CSRF token (403)', tab_post($wrong, '/api/customer-display/open.php')['status'] === 403);
    check('publishing from a tab without a display is refused (DISPLAY_NOT_OPEN)', (publish($tab, [$a['codes'][0]])['json']['error'] ?? '') === 'DISPLAY_NOT_OPEN');

    $token = open_display($tab);
    check('opening returns a random token, context key and nonce (64 hex characters each)',
        preg_match('/^[0-9a-f]{64}$/', $token) === 1 && preg_match('/^[0-9a-f]{64}$/', (string) $tab['context']) === 1 && preg_match('/^[0-9a-f]{64}$/', (string) $tab['nonce']) === 1);
    $row = $database->query("SELECT * FROM customer_display_sessions WHERE account_id = {$a['seller_id']} ORDER BY id DESC LIMIT 1")->fetch();
    check('only SHA-256 hashes of the token, context and nonce are stored',
        $row['token_hash'] === hash('sha256', $token) && $row['context_key_hash'] === hash('sha256', $tab['context'])
        && $row['tab_nonce_hash'] === hash('sha256', $tab['nonce'])
        && !str_contains(json_encode($row), $token) && !str_contains(json_encode($row), $tab['context']) && !str_contains(json_encode($row), $tab['nonce']));
    check('no token, context or nonce is written to the activity log',
        (int) $database->query("SELECT COUNT(*) FROM activity_log WHERE details LIKE '%{$token}%' OR details LIKE '%{$tab['context']}%' OR record_id LIKE '%{$token}%'")->fetchColumn() === 0);
    $state = display_state($token);
    check('a new display shows the welcome screen with the shop and branch name', ($state['json']['state']['mode'] ?? '') === 'welcome'
        && ($state['json']['shop']['name_en'] ?? '') === 'Shop A' && ($state['json']['branch']['name_en'] ?? '') === 'First branch');
    check('a wrong token gets nothing (401)', display_state(str_repeat('a', 64))['status'] === 401);

    $without_nonce = $tab;
    $without_nonce['nonce'] = str_repeat('0', 64);
    check('the right context with a wrong nonce is refused (CONTEXT_MOVED)', (publish($without_nonce, [$a['codes'][0]])['json']['error'] ?? '') === 'CONTEXT_MOVED');
    $other_browser = cashier($a['seller_email'], $password);
    $stolen = ['context' => $tab['context'], 'nonce' => $tab['nonce']] + $other_browser;
    check("a tab's context and nonce do not work from another sign-in session (DISPLAY_NOT_OPEN)",
        (publish($stolen, [$a['codes'][0]])['json']['error'] ?? '') === 'DISPLAY_NOT_OPEN' && display_state($token)['json']['state']['mode'] === 'welcome');

    $page = http_request($visitor, 'GET', '/customer-display.php', null, false);
    check('the display page shows no CSRF token', $page['status'] === 200 && !str_contains($page['body'], 'csrf'));
}

function test_prices_match(array &$tab, string $token, array $a): void
{
    echo "\nThe customer sees exactly the cashier's server-calculated prices\n";
    $response = publish($tab, [$a['codes'][0], $a['codes'][1], $a['codes'][2]], '5.000');
    $state = display_state($token);
    check('the display shows EXACTLY the same quotation as the cashier (every value and type)',
        $response['status'] === 200 && sorted_keys($state['json']['state']['quotation'] ?? []) === sorted_keys($response['json']['quotation'] ?? ['missing']));
    $settings = get_shop_settings($a['id']);
    $rate_24k = (int) get_latest_gold_rate()['price_per_unit_fils'];
    $items = [[21, 4250, 'per_gram', 2500, 1000], [22, 12800, 'per_item', 15000, 0], [18, 8100, 'percent_gold', 1200, 500]];
    $lines = array_map(fn ($i) => price_item_line(['weight_mg' => $i[1], 'making_basis' => $i[2], 'making_value' => $i[3], 'fees_fils' => $i[4]], karat_rate_from_24k($rate_24k, $i[0])), $items);
    check('the totals equal the shared pricing functions', ($response['json']['quotation']['totals'] ?? null) === price_quote($lines, 5000, get_tax_rule($settings))['totals']);
    check('no purchase cost, supplier, item ID or profit is sent to the display', !str_contains($state['body'], '987654')
        && !str_contains($state['body'], 'SECRET-SUPPLIER') && !str_contains($state['body'], 'cost') && !str_contains($state['body'], '"id"'));
    check('it is marked as a quotation, not a final price', ($state['json']['state']['quotation']['is_final'] ?? true) === false);
    check('items of another branch, sold items and duplicates are refused',
        (publish($tab, [$a['codes'][3]])['json']['error'] ?? '') === 'ITEM_WRONG_BRANCH'
        && (publish($tab, [$a['codes'][4]])['json']['error'] ?? '') === 'ITEM_NOT_AVAILABLE'
        && (publish($tab, [$a['codes'][0], $a['codes'][0]])['json']['error'] ?? '') === 'DUPLICATE_ITEM');
    check('a discount above the branch limit is not shown (needs approval)', (publish($tab, [$a['codes'][0], $a['codes'][1]], '200')['json']['error'] ?? '') === 'DISCOUNT_NEEDS_APPROVAL'
        && count(shown_codes(display_state($token))) === 3);
}

function test_same_browser_tabs(PDO $database, array $a, string $password): void
{
    echo "\nSame account, SAME browser: two cashier tabs with two displays\n";
    $tab_1 = cashier($a['seller_email'], $password);
    $tab_2 = new_tab($tab_1);   // Same cookies / PHP session, different tab
    $token_1 = open_display($tab_1);
    $token_2 = open_display($tab_2);
    check('the two tabs get different contexts and different display tokens', $tab_1['context'] !== $tab_2['context'] && $token_1 !== $token_2);
    check('opening the second display does NOT revoke the first', display_state($token_1)['status'] === 200 && display_state($token_2)['status'] === 200);

    publish($tab_1, [$a['codes'][0], $a['codes'][1]]);
    publish($tab_2, [$a['codes'][2]]);
    check("tab 1's cart is only on display 1", shown_codes(display_state($token_1)) === [$a['codes'][0], $a['codes'][1]]);
    check("tab 2's cart is only on display 2", shown_codes(display_state($token_2)) === [$a['codes'][2]]);

    $version_1 = display_state($token_1)['json']['version'];
    tab_post($tab_2, '/api/customer-display/cancel.php', ['seq' => next_seq()]);
    tab_post($tab_2, '/api/customer-display/dev-complete-sale.php', ['seq' => next_seq(), 'outcome' => 'success']);
    check("tab 2 cancelling and completing a sale do not touch display 1",
        display_state($token_1)['json']['version'] === $version_1 && shown_codes(display_state($token_1)) === [$a['codes'][0], $a['codes'][1]]
        && display_state($token_2)['json']['state']['mode'] === 'thank_you');

    $tab_1_reopened = $tab_1;
    $new_token_1 = open_display($tab_1_reopened);
    check('reopening the display from tab 1 replaces only tab 1\'s display (same context)',
        $tab_1_reopened['context'] === $tab_1['context'] && display_state($token_1)['status'] === 401
        && display_state($new_token_1)['status'] === 200 && display_state($token_2)['status'] === 200);
    $tab_1 = $tab_1_reopened;

    tab_post($tab_2, '/api/customer-display/close.php');
    check('closing tab 2\'s display does not affect tab 1', display_state($token_2)['status'] === 401 && display_state($new_token_1)['status'] === 200);

    $tab_3 = new_tab($tab_1);
    $token_3 = open_display($tab_3);
    tab_post($tab_1, '/api/logout.php');
    check('logout revokes the displays of ALL tabs of that session', display_state($new_token_1)['status'] === 401 && display_state($token_3)['status'] === 401);
}

function test_separate_sessions_and_branches(array $a, array $b, string $password): void
{
    echo "\nSame account in separate browser sessions; different branches and shops\n";
    $browser_1 = cashier($a['seller_email'], $password);
    $browser_2 = cashier($a['seller_email'], $password);
    $token_1 = open_display($browser_1);
    $token_2 = open_display($browser_2);
    publish($browser_1, [$a['codes'][0]]);
    publish($browser_2, [$a['codes'][1]]);
    check('two browser sessions on one branch account have separate displays',
        shown_codes(display_state($token_1)) === [$a['codes'][0]] && shown_codes(display_state($token_2)) === [$a['codes'][1]]);

    $branch_2 = cashier($a['seller_2_email'], $password);
    $token_b2 = open_display($branch_2);
    check("another branch prices only its own items", (publish($branch_2, [$a['codes'][0]])['json']['error'] ?? '') === 'ITEM_WRONG_BRANCH'
        && publish($branch_2, [$a['codes'][3]])['status'] === 200);
    check("... and its display shows its branch, never the first branch's cart",
        shown_codes(display_state($token_b2)) === [$a['codes'][3]] && display_state($token_b2)['json']['branch']['name_en'] === 'Second branch'
        && shown_codes(display_state($token_1)) === [$a['codes'][0]]);

    $other_shop = cashier($b['seller_email'], $password);
    open_display($other_shop);
    check("another shop's cashier cannot price this shop's items (not found)", (publish($other_shop, [$a['codes'][0]])['json']['error'] ?? '') === 'ITEM_NOT_FOUND');

    // Selling (and its customer display) belongs to branch accounts: a manager account is refused on the server
    $manager = cashier($a['manager_email'], $password);
    post_api($manager, '/api/set-active-branch.php', ['branch_id' => $a['branch_1']]);
    check('a manager account cannot open a customer display (403)', tab_post($manager, '/api/customer-display/open.php')['status'] === 403);
    check('a manager account cannot publish a cart to a display (403)', (publish($manager, [$a['codes'][3]])['status'] ?? 0) === 403);
}

function test_refresh_and_duplicated_tabs(array $a, string $password): void
{
    echo "\nRefresh and duplicated tabs\n";
    $tab = cashier($a['seller_email'], $password);
    $token = open_display($tab);
    publish($tab, [$a['codes'][0]]);
    $before_refresh = $tab;
    $response = claim($tab);   // Refresh: the page loads again with its stored context
    check('a refreshed tab keeps its display (the server gives it a new nonce)', $response['status'] === 200 && $tab['nonce'] !== $before_refresh['nonce']
        && shown_codes(display_state($token)) === [$a['codes'][0]]);
    check('... and the display still shows that tab\'s cart; publishing keeps working', publish($tab, [$a['codes'][0], $a['codes'][1]])['status'] === 200
        && shown_codes(display_state($token)) === [$a['codes'][0], $a['codes'][1]]);

    // Duplicate made BEFORE the original's last load: it holds an old nonce
    check('a duplicate holding an outdated nonce cannot claim the context (CONTEXT_MOVED)', (claim($before_refresh)['json']['error'] ?? '') === 'CONTEXT_MOVED');
    $duplicate = $before_refresh;
    $duplicate_token = open_display($duplicate);
    check('... nor take it over when opening: CONTEXT_IN_USE, the original display is untouched',
        $duplicate_token === '' && display_state($token)['status'] === 200 && shown_codes(display_state($token)) === [$a['codes'][0], $a['codes'][1]]);
    $duplicate['context'] = null;   // What the cashier page does after CONTEXT_IN_USE: ask for a new context
    $duplicate_token = open_display($duplicate);
    publish($duplicate, [$a['codes'][2]]);
    check('the duplicate then gets its OWN context and display, separate from the original',
        $duplicate['context'] !== $tab['context'] && shown_codes(display_state($duplicate_token)) === [$a['codes'][2]]
        && shown_codes(display_state($token)) === [$a['codes'][0], $a['codes'][1]]);

    // Duplicate made AFTER the original's last load (same context and same nonce), if the browser could not detect it
    $exact_copy = $tab;
    check('an exact copy that loads claims the context: only ONE tab can use it', claim($exact_copy)['status'] === 200);
    $response = publish($tab, [$a['codes'][0]]);
    check('the other copy is refused explicitly (CONTEXT_MOVED), never silently mixing carts',
        ($response['json']['error'] ?? '') === 'CONTEXT_MOVED' && shown_codes(display_state($token)) === [$a['codes'][0], $a['codes'][1]]);
}

function test_order_and_lifecycle(PDO $database, array $a, string $password): void
{
    echo "\nUpdate order, cancel, complete and failed save\n";
    $tab = cashier($a['seller_email'], $password);
    $token = open_display($tab);
    publish($tab, [$a['codes'][0]], '', 5000000);
    $late = publish($tab, [$a['codes'][1]], '', 4000000);
    check('an older update arriving late is ignored (STALE_UPDATE)', ($late['json']['error'] ?? '') === 'STALE_UPDATE' && shown_codes(display_state($token)) === [$a['codes'][0]]);
    global $seq;
    $seq = 6000000;
    $version = display_state($token)['json']['version'];
    check('asking "since" the current version answers "unchanged"', display_state($token, $version)['json']['status'] === 'unchanged');

    tab_post($tab, '/api/customer-display/cancel.php', ['seq' => next_seq()]);
    check('cancelling shows the welcome screen, and a refresh does not bring the sale back',
        display_state($token)['json']['state']['mode'] === 'welcome' && !str_contains(display_state($token, 0)['body'], $a['codes'][0]));

    publish($tab, [$a['codes'][1]]);
    $version = display_state($token)['json']['version'];
    $response = tab_post($tab, '/api/customer-display/dev-complete-sale.php', ['seq' => next_seq(), 'outcome' => 'failure']);
    check('a failed sale save answers an error and the display keeps the quotation', $response['status'] === 500
        && display_state($token)['json']['version'] === $version && shown_codes(display_state($token)) === [$a['codes'][1]]);
    tab_post($tab, '/api/customer-display/dev-complete-sale.php', ['seq' => next_seq(), 'outcome' => 'success']);
    check('a completed sale shows the thank-you screen (no prices)', display_state($token)['json']['state']['mode'] === 'thank_you'
        && !str_contains(display_state($token)['body'], 'quotation'));
    $database->prepare("UPDATE customer_display_sessions SET state = jsonb_set(state, '{until}', to_jsonb(CAST(:past AS bigint))) WHERE token_hash = :hash")
        ->execute(['past' => time() - 1, 'hash' => hash('sha256', $token)]);
    check('after the thank-you time, a refresh shows the welcome screen, never the completed sale',
        display_state($token, 0)['json']['state']['mode'] === 'welcome' && !str_contains(display_state($token, 0)['body'], $a['codes'][1]));
}

function test_connection_and_revocation(PDO $database, array $a, string $password): void
{
    echo "\nOffline cashier, expiry, suspension and permission removal\n";
    $tab = cashier($a['seller_email'], $password);
    $token = open_display($tab);
    publish($tab, [$a['codes'][0]]);
    $database->prepare("UPDATE customer_display_sessions SET last_cashier_seen_at = now() - interval '60 seconds' WHERE token_hash = ?")->execute([hash('sha256', $token)]);
    $state = display_state($token, 0);
    check('without heartbeat for 45 s the display is "cashier offline" and gets NO quotation', ($state['json']['status'] ?? '') === 'cashier_offline' && !str_contains($state['body'], $a['codes'][0]));
    tab_post($tab, '/api/customer-display/heartbeat.php');
    check('after this tab\'s heartbeat the display gets the current state again', shown_codes(display_state($token, 0)) === [$a['codes'][0]]);
    $database->prepare("UPDATE customer_display_sessions SET expires_at = now() - interval '1 second' WHERE token_hash = ?")->execute([hash('sha256', $token)]);
    check('an expired display token gets nothing (401)', display_state($token)['status'] === 401);

    $tab = cashier($a['seller_email'], $password);
    $token_1 = open_display($tab);
    $tab_2 = new_tab($tab);
    $token_2 = open_display($tab_2);
    $database->prepare("UPDATE shops SET status = 'suspended' WHERE id = ?")->execute([$a['id']]);
    check('suspending the shop cuts off every display of every tab', display_state($token_1)['status'] === 401 && display_state($token_2)['status'] === 401);
    $database->prepare("UPDATE shops SET status = 'active' WHERE id = ?")->execute([$a['id']]);
    check('... and they stay off after reactivation (must be paired again)', display_state($token_1)['status'] === 401 && display_state($token_2)['status'] === 401);

    $tab = cashier($a['seller_email'], $password);
    $token_1 = open_display($tab);
    $tab_2 = new_tab($tab);
    $token_2 = open_display($tab_2);
    $database->prepare('UPDATE accounts SET can_sell = FALSE WHERE id = ?')->execute([$a['seller_id']]);
    check('removing the sales permission cuts off every display of every tab', display_state($token_1)['status'] === 401 && display_state($token_2)['status'] === 401);
    check('... and the tabs can no longer publish (403)', publish($tab, [$a['codes'][0]])['status'] === 403);
    $database->prepare('UPDATE accounts SET can_sell = TRUE WHERE id = ?')->execute([$a['seller_id']]);
}

/* ---------- Run ---------- */

$database = get_database_connection();
$real = $database->query("SELECT md5(string_agg(t::text, '' ORDER BY t::text)) FROM (SELECT * FROM shops WHERE cr_number NOT LIKE 'TEST-%') t")->fetchColumn()
      . $database->query("SELECT COUNT(*) FROM sales")->fetchColumn();

refresh_gold_rate_if_due();
if (get_gold_rate_status(get_latest_gold_rate(), 24) !== 'fresh') {
    echo "SKIP: no fresh real gold price (the provider could not be reached), so quotations cannot be tested.\n";
    exit(1);
}

try {
    $a = setup_shop($database, 'A', $suffix, $password);
    $b = setup_shop($database, 'B', $suffix, $password);
    test_access_and_pairing($database, $a, $password);
    $tab = cashier($a['seller_email'], $password);
    $token = open_display($tab);
    test_prices_match($tab, $token, $a);
    test_same_browser_tabs($database, $a, $password);
    test_separate_sessions_and_branches($a, $b, $password);
    test_refresh_and_duplicated_tabs($a, $password);
    test_order_and_lifecycle($database, $a, $password);
    test_connection_and_revocation($database, $a, $password);
} finally {
    delete_all_test_data($database, $suffix);
}

echo "\nCleanup\n";
check('all test records were removed', (int) $database->query("SELECT COUNT(*) FROM shops WHERE cr_number LIKE 'TEST-%-{$suffix}'")->fetchColumn() === 0
    && (int) $database->query("SELECT COUNT(*) FROM accounts WHERE email LIKE '%{$suffix}" . TEST_EMAIL_DOMAIN . "'")->fetchColumn() === 0);
check('real shops and sales are untouched (no sale was created)',
    $database->query("SELECT md5(string_agg(t::text, '' ORDER BY t::text)) FROM (SELECT * FROM shops WHERE cr_number NOT LIKE 'TEST-%') t")->fetchColumn()
    . $database->query("SELECT COUNT(*) FROM sales")->fetchColumn() === $real);

print_summary_and_exit();
