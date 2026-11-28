<?php
/*
 * Shop manager approvals: approvals.php and /api/approvals/*.php.
 *
 * 1. Start the app:  musagh-php\scripts\start-app.cmd
 * 2. Run:            C:\xampp\php\php.exe musagh-php/tests/approvals_test.php
 *
 * Checks permissions, CSRF, shop isolation, every decision rule (reasons, states that block a
 * decision), that a request can be decided only once (also with two requests at the same moment),
 * the activity log, the page, the dashboard and the sidebar count.
 *
 * Test data only: shops TEST-..., emails @musagh-test.invalid, items TAP-..., invoices TEST-INV-....
 * Everything is deleted at the end. No gold rate is created (sold lines use an existing one).
 */

require_once __DIR__ . '/test_helpers.php';
require_once __DIR__ . '/../src/database.php';
require_once __DIR__ . '/../src/gold_rates.php';

date_default_timezone_set('Asia/Bahrain');
$suffix = bin2hex(random_bytes(4));

/* ---------- Test data ---------- */

function insert_row(PDO $database, string $sql, array $params): int
{
    $statement = $database->prepare($sql . ' RETURNING id');
    $statement->execute($params);
    return (int) $statement->fetchColumn();
}

function create_shop(PDO $database, string $label, string $suffix, array $branches): array
{
    $shop = ['label' => $label, 'suffix' => $suffix, 'password' => random_password(), 'branches' => [], 'emails' => [], 'accounts' => []];
    $hash = password_hash($shop['password'], PASSWORD_DEFAULT);
    $shop['id'] = insert_row($database, "INSERT INTO shops (name_ar, name_en, cr_number, status) VALUES (:n, :n, :cr, 'active')",
        ['n' => 'Shop ' . $label . ' ' . $suffix, 'cr' => 'TEST-' . $label . '-' . $suffix]);
    $database->prepare('INSERT INTO shop_settings (shop_id) VALUES (:id)')->execute(['id' => $shop['id']]);
    foreach ($branches as $key => [$active, $limit_bp]) {
        $shop['branches'][$key] = insert_row($database,
            'INSERT INTO branches (shop_id, name_ar, name_en, is_active, discount_limit_bp) VALUES (:s, :ar, :en, :a, :l)',
            ['s' => $shop['id'], 'ar' => 'فرع ' . $key . ' ' . $suffix, 'en' => 'Branch ' . $key . ' ' . $suffix, 'a' => $active ? 't' : 'f', 'l' => $limit_bp]);
    }
    $people = ['manager' => ['manager', null]];
    if (isset($shop['branches']['A'])) {
        $people['seller'] = ['branch', $shop['branches']['A']];
    }
    foreach ($people as $key => [$role, $branch_id]) {
        $shop['emails'][$key] = $key . '-' . $label . '-' . $suffix . TEST_EMAIL_DOMAIN;
        $shop['accounts'][$key] = insert_row($database,
            "INSERT INTO accounts (role, shop_id, branch_id, display_name_ar, display_name_en, email, password_hash, status, can_sell, can_transfer)
             VALUES (:r, :s, :b, :n, :n, :e, :h, 'active', 't', 't')",
            ['r' => $role, 's' => $shop['id'], 'b' => $branch_id, 'n' => 'User ' . $key, 'e' => $shop['emails'][$key], 'h' => $hash]);
    }
    return $shop;
}

function add_item(PDO $database, array $shop, string $branch, string $status): int
{
    static $number = 0;
    $number++;
    return insert_row($database,
        "INSERT INTO items (code, shop_id, branch_id, item_type, karat, weight_mg, cost_fils, making_basis, making_value, status, created_by)
         VALUES (:code, :shop, :branch, 'ring', 21, 4000, 100000, 'per_gram', 2000, :status, :by)",
        ['code' => 'TAP-' . $shop['suffix'] . '-' . $number, 'shop' => $shop['id'], 'branch' => $shop['branches'][$branch],
         'status' => $status, 'by' => $shop['accounts']['manager']]);
}

function add_discount_request(PDO $database, array $shop, string $branch, array $item_ids, int $subtotal, int $discount): int
{
    static $number = 0;
    $number++;
    return insert_row($database,
        'INSERT INTO discount_approvals (shop_id, branch_id, requested_by, item_ids, subtotal_fils, discount_fils, quote_key, note)
         VALUES (:s, :b, :by, :ids, :sub, :disc, :key, :note)',
        ['s' => $shop['id'], 'b' => $shop['branches'][$branch], 'by' => $shop['accounts'][isset($shop['accounts']['seller']) ? 'seller' : 'manager'],
         'ids' => '{' . implode(',', $item_ids) . '}', 'sub' => $subtotal, 'disc' => $discount, 'key' => 'test-quote-' . $shop['suffix'] . '-' . $number,
         'note' => 'Regular customer']);
}

function add_transfer(PDO $database, array $shop, int $item_id, string $from, string $to, string $status): int
{
    return insert_row($database,
        "INSERT INTO transfers (shop_id, item_id, from_branch_id, to_branch_id, status, dispatched_by, issue_reason, issue_reported_by, issue_reported_at)
         VALUES (:s, :i, :f, :t, :status, :by, :reason, :reporter, :reported)",
        ['s' => $shop['id'], 'i' => $item_id, 'f' => $shop['branches'][$from], 't' => $shop['branches'][$to], 'status' => $status,
         'by' => $shop['accounts']['manager'], 'reason' => $status === 'issue_reported' ? 'Box seal broken' : null,
         'reporter' => $status === 'issue_reported' ? $shop['accounts']['manager'] : null, 'reported' => $status === 'issue_reported' ? date('c') : null]);
}

function delete_test_data(PDO $database, string $suffix): void
{
    $shop_ids = $database->query("SELECT id FROM shops WHERE cr_number LIKE 'TEST-%-{$suffix}'")->fetchAll(PDO::FETCH_COLUMN);
    if ($shop_ids !== []) {
        $shops = implode(',', array_map('intval', $shop_ids));
        $database->exec("DELETE FROM return_requests WHERE shop_id IN ({$shops})");
        $database->exec("DELETE FROM sale_lines WHERE sale_id IN (SELECT id FROM sales WHERE shop_id IN ({$shops}))");
        foreach (['sales', 'discount_approvals', 'transfers', 'activity_log', 'items'] as $table) {
            $database->exec("DELETE FROM {$table} WHERE shop_id IN ({$shops})");
        }
        $database->exec("DELETE FROM accounts WHERE shop_id IN ({$shops})");
        foreach (['branches', 'shop_settings'] as $table) {
            $database->exec("DELETE FROM {$table} WHERE shop_id IN ({$shops})");
        }
        $database->exec("DELETE FROM shops WHERE id IN ({$shops})");
    }
    $database->prepare('DELETE FROM login_attempts WHERE email LIKE :p')->execute(['p' => '%' . TEST_EMAIL_DOMAIN]);
}

function signed_in(array $shop, string $who, string $cookie = ''): array
{
    $browser = new_browser($cookie);
    log_in($browser, $shop['emails'][$who], $shop['password']);
    return $browser;
}

function row(PDO $database, string $sql, array $params = []): array
{
    $statement = $database->prepare($sql);
    $statement->execute($params);
    return $statement->fetch() ?: [];
}

function stat_value(string $body, string $id): string
{
    preg_match('/id="' . $id . '".*?class="stat-card-value num">(.*?)<\/div>/s', $body, $m);
    return trim(preg_replace('/\s+/', ' ', strip_tags($m[1] ?? 'MISSING')));
}

/** Sends the same POST several times at the same moment (to test that only one decision wins). */
function parallel_posts(array $browser, string $path, array $json, int $count): array
{
    $multi = curl_multi_init();
    $handles = [];
    for ($i = 0; $i < $count; $i++) {
        $curl = curl_init(BASE_URL . $path);
        curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($json), CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEFILE => $browser['cookie_file'],
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $browser['csrf']]]);
        curl_multi_add_handle($multi, $curl);
        $handles[] = $curl;
    }
    do {
        curl_multi_exec($multi, $running);
        curl_multi_select($multi);
    } while ($running > 0);
    $statuses = [];
    foreach ($handles as $curl) {
        $statuses[] = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_multi_remove_handle($multi, $curl);
        curl_close($curl);
    }
    curl_multi_close($multi);
    sort($statuses);
    return $statuses;
}

/* ---------- Tests ---------- */

function test_access(array $main, array $data): void
{
    echo "Permissions and security\n";
    $visitor = new_browser();
    $response = http_request($visitor, 'GET', '/approvals.php', null, false);
    check('visitors are sent to sign in', $response['status'] === 302 && $response['location'] === '/index.php');
    check('visitors cannot decide (401)', post_api($visitor, '/api/approvals/decide-discount.php', ['request_id' => $data['d1'], 'decision' => 'approve'])['status'] === 401);

    $seller = signed_in($main, 'seller');
    check('a branch account cannot open the approvals page (403)', http_request($seller, 'GET', '/approvals.php', null, false)['status'] === 403);
    foreach (['decide-discount.php' => ['request_id' => $data['d1'], 'decision' => 'approve'], 'decide-return.php' => ['request_id' => $data['r1'], 'decision' => 'approve', 'reason' => 'x'],
              'resolve-transfer.php' => ['transfer_id' => $data['t1'], 'outcome' => 'received', 'note' => 'x'], 'release-item.php' => ['item_id' => $data['i10'], 'note' => 'x']] as $file => $body) {
        check("a branch account cannot call {$file} (403)", post_api($seller, '/api/approvals/' . $file, $body)['status'] === 403);
    }
    $branch_menu = http_request($seller, 'GET', '/inventory.php', null, false)['body'];
    check('the branch menu keeps its own Returns page, without the approvals page', str_contains($branch_menu, 'href="/returns.php"') && !str_contains($branch_menu, 'href="/approvals.php"'));

    $manager = signed_in($main, 'manager');
    $page = http_request($manager, 'GET', '/approvals.php', null, false);
    check('the manager opens the approvals page (200), marked in the menu', $page['status'] === 200
        && str_contains($page['body'], 'href="/approvals.php" class="sidebar-link is-current"'));
    check('the sidebar shows 13 requests waiting', preg_match('/id="sidebar-pending-approvals">13</', $page['body']) === 1);
    $wrong = $manager;
    $wrong['csrf'] = 'wrong-token';
    check('a decision without the right CSRF token is refused (403)', post_api($wrong, '/api/approvals/decide-discount.php', ['request_id' => $data['d1'], 'decision' => 'approve'])['status'] === 403);
    check('GET instead of POST is refused (405)', http_request($manager, 'GET', '/api/approvals/decide-discount.php', null, false)['status'] === 405);
    check('an unknown decision is refused (422)', post_api($manager, '/api/approvals/decide-discount.php', ['request_id' => $data['d1'], 'decision' => 'maybe'])['status'] === 422);
    check('a missing request id is refused (422)', post_api($manager, '/api/approvals/decide-discount.php', ['decision' => 'approve'])['status'] === 422);
}

function test_page(array $main, array $other, array $data): void
{
    echo "\nThe page, filters and dashboard\n";
    $manager = signed_in($main, 'manager');
    $body = http_request($manager, 'GET', '/approvals.php', null, false)['body'];
    check('waiting: 5 discounts, 3 returns, 2 transfer issues, 3 items for inspection', stat_value($body, 'pending-discount') === '5'
        && stat_value($body, 'pending-return') === '3' && stat_value($body, 'pending-transfer') === '2' && stat_value($body, 'pending-inspection') === '3');
    preg_match('/data-request="discount-' . $data['d1'] . '"(.*?)<\/article>/s', $body, $card);
    check('a discount card shows 8% against the 5% branch limit, over by 3%', str_contains($card[1] ?? '', '8%') && str_contains($card[1] ?? '', '5%')
        && str_contains($card[1] ?? '', 'Over the branch limit by') && str_contains($card[1] ?? '', '3%'));
    check('it shows the seller, the item and the seller\'s note', str_contains($card[1] ?? '', 'User seller') && str_contains($card[1] ?? '', 'TAP-')
        && str_contains($card[1] ?? '', 'Regular customer'));
    preg_match('/data-request="discount-' . $data['d3'] . '"(.*?)<\/article>/s', $body, $sold_card);
    // The decision card shows the shared amber alert (data-tone="warning") for an item that can no longer be approved
    check('a request whose item was sold can only be rejected (warning, Approve disabled)', str_contains($sold_card[1] ?? '', 'data-tone="warning"')
        && preg_match('/value="approve" disabled/', $sold_card[1] ?? '') === 1);
    check("the other shop's request never appears", !str_contains($body, 'data-request="discount-' . $data['dx'] . '"') && !str_contains($body, 'Branch X'));
    $returns = http_request($manager, 'GET', '/approvals.php?type=return', null, false)['body'];
    check('type filter: only return requests', str_contains($returns, 'id="approvals-return"') && !str_contains($returns, 'id="approvals-discount"'));
    check('a return card shows the invoice, item, amount paid and reason', str_contains($returns, 'TEST-INV-') && str_contains($returns, '100.000')
        && str_contains($returns, 'Wrong size'));
    $branch_b = http_request($manager, 'GET', '/approvals.php?type=transfer&branch=' . $main['branches']['B'], null, false)['body'];
    check('branch filter: transfers to or from branch B', substr_count($branch_b, 'data-request="transfer-') === 2);
    // The branch choice is saved (top-bar scope) until "all" is chosen; the checks after it are about every branch
    $saved = http_request($manager, 'GET', '/approvals.php?type=transfer', null, false)['body'];
    check('the chosen branch is saved: the next visit without ?branch= still shows branch B transfers only', substr_count($saved, 'data-request="transfer-') === 2);
    $history = http_request($manager, 'GET', '/approvals.php?branch=all&status=decided', null, false)['body'];
    check('the decision history is empty before any decision', !str_contains($history, 'data-request="discount-'));
    // (the saved choice is "all" again, from the request above): a foreign ?branch= is ignored and that choice stays
    $foreign = http_request($manager, 'GET', '/approvals.php?branch=' . $other['branches']['X'], null, false)['body'];
    check("another shop's branch in the link is ignored", stat_value($foreign, 'pending-discount') === '5' && !str_contains($foreign, 'Branch X'));

    $dashboard = http_request($manager, 'GET', '/overview.php?branch=all', null, false)['body'];
    preg_match('/id="stat-pending".*?class="stat-card-value num">(.*?)<\/div>.*?class="stat-card-hint[^"]*">(.*?)<\/div>/s', $dashboard, $pending);
    check('dashboard: 13 waiting, including transfer issues and inspection, with a link', trim(strip_tags($pending[1] ?? '')) === '13'
        && str_contains($pending[2] ?? '', 'href="/approvals.php"') && str_contains($pending[2] ?? '', 'transfer issues') && str_contains($pending[2] ?? '', 'awaiting inspection'));
    $english = signed_in($main, 'manager', 'musagh_lang=en');
    $page = http_request($english, 'GET', '/approvals.php', null, false)['body'];
    check('English (left-to-right)', str_contains($page, '<html lang="en" dir="ltr">') && str_contains($page, '>Returns &amp; Approvals<'));
    check('Arabic is the default (right-to-left)', str_contains($body, '<html lang="ar" dir="rtl">') && str_contains($body, '>المرتجعات والموافقات<'));
}

function test_discounts(PDO $database, array $main, array $data): void
{
    echo "\nDiscount requests\n";
    $manager = signed_in($main, 'manager');
    $post = fn (array $body) => post_api($manager, '/api/approvals/decide-discount.php', $body);
    $before = row($database, 'SELECT item_ids, subtotal_fils, discount_fils, quote_key FROM discount_approvals WHERE id = :id', ['id' => $data['d1']]);

    $response = $post(['request_id' => $data['d2'], 'decision' => 'reject', 'reason' => '  ']);
    check('rejecting without a reason is refused (REASON_REQUIRED)', $response['status'] === 422 && ($response['json']['error'] ?? '') === 'REASON_REQUIRED');
    $response = $post(['request_id' => $data['d2'], 'decision' => 'reject', 'reason' => '<script>alert(1)</script> too high']);
    $d2 = row($database, 'SELECT status, decided_by, decision_reason, decided_at FROM discount_approvals WHERE id = :id', ['id' => $data['d2']]);
    check('rejecting with a reason works: status, manager, time and reason are saved', $response['status'] === 200 && $d2['status'] === 'rejected'
        && (int) $d2['decided_by'] === $main['accounts']['manager'] && $d2['decided_at'] !== null && str_contains($d2['decision_reason'], 'too high'));

    $response = $post(['request_id' => $data['d1'], 'decision' => 'approve']);
    $d1 = row($database, 'SELECT status, decision_reason FROM discount_approvals WHERE id = :id', ['id' => $data['d1']]);
    check('approving works without a reason', $response['status'] === 200 && $d1['status'] === 'approved' && $d1['decision_reason'] === null);
    check('approving does not change the request (same items, subtotal, discount and quote)',
        row($database, 'SELECT item_ids, subtotal_fils, discount_fils, quote_key FROM discount_approvals WHERE id = :id', ['id' => $data['d1']]) === $before);
    check('the item is not sold or changed by an approval (the sale does that later)',
        row($database, 'SELECT status FROM items WHERE id = :id', ['id' => $data['i1']])['status'] === 'available');
    $again = $post(['request_id' => $data['d1'], 'decision' => 'reject', 'reason' => 'changed my mind']);
    check('an already decided request cannot be decided again (ALREADY_DECIDED)', $again['status'] === 409 && ($again['json']['error'] ?? '') === 'ALREADY_DECIDED'
        && row($database, 'SELECT status FROM discount_approvals WHERE id = :id', ['id' => $data['d1']])['status'] === 'approved');

    $response = $post(['request_id' => $data['d3'], 'decision' => 'approve']);
    check('a request whose item is no longer available cannot be approved', $response['status'] === 409 && ($response['json']['error'] ?? '') === 'ITEM_NOT_AVAILABLE'
        && row($database, 'SELECT status FROM discount_approvals WHERE id = :id', ['id' => $data['d3']])['status'] === 'pending');
    $response = $post(['request_id' => $data['d5'], 'decision' => 'approve']);
    check('a request of an inactive branch cannot be approved (BRANCH_INACTIVE)', $response['status'] === 409 && ($response['json']['error'] ?? '') === 'BRANCH_INACTIVE');
    $response = $post(['request_id' => $data['dx'], 'decision' => 'approve']);
    check("another shop's request is not found (404) and stays pending", $response['status'] === 404
        && row($database, 'SELECT status FROM discount_approvals WHERE id = :id', ['id' => $data['dx']])['status'] === 'pending');

    $statuses = parallel_posts($manager, '/api/approvals/decide-discount.php', ['request_id' => $data['d4'], 'decision' => 'approve'], 4);
    $logged = (int) row($database, "SELECT COUNT(*) AS c FROM activity_log WHERE action = 'discount_approved' AND record_id = :id", ['id' => (string) $data['d4']])['c'];
    check('4 approvals sent at the same moment: exactly one wins, the others get 409', $statuses === [200, 409, 409, 409]);
    check('...and the decision is logged once', $logged === 1);
}

function test_returns(PDO $database, array $main, array $data): void
{
    echo "\nReturn requests\n";
    $manager = signed_in($main, 'manager');
    $post = fn (array $body) => post_api($manager, '/api/approvals/decide-return.php', $body);

    $response = $post(['request_id' => $data['r1'], 'decision' => 'approve']);
    check('approving a return also needs a reason', $response['status'] === 422 && ($response['json']['error'] ?? '') === 'REASON_REQUIRED');
    $response = $post(['request_id' => $data['r1'], 'decision' => 'approve', 'reason' => 'Within 3 days, unworn']);
    $r1 = row($database, 'SELECT status, decision_reason, refund_fils, refunded_at FROM return_requests WHERE id = :id', ['id' => $data['r1']]);
    check('approving with a reason works', $response['status'] === 200 && $r1['status'] === 'approved' && $r1['decision_reason'] === 'Within 3 days, unworn');
    check('no refund is made here: the item stays sold and no refund is recorded (the branch does that)',
        $r1['refund_fils'] === null && $r1['refunded_at'] === null && row($database, 'SELECT status FROM items WHERE id = :id', ['id' => $data['i4']])['status'] === 'sold');
    $response = $post(['request_id' => $data['r2'], 'decision' => 'reject', 'reason' => 'Return window has passed']);
    check('rejecting with a reason works', $response['status'] === 200 && row($database, 'SELECT status FROM return_requests WHERE id = :id', ['id' => $data['r2']])['status'] === 'rejected');
    $response = $post(['request_id' => $data['r3'], 'decision' => 'approve', 'reason' => 'ok']);
    check('a return of an item that is no longer sold cannot be approved (ITEM_NOT_SOLD)', $response['status'] === 409 && ($response['json']['error'] ?? '') === 'ITEM_NOT_SOLD');
    $response = $post(['request_id' => $data['r1'], 'decision' => 'reject', 'reason' => 'again']);
    check('an already decided return cannot be decided again', $response['status'] === 409 && ($response['json']['error'] ?? '') === 'ALREADY_DECIDED');
}

function test_transfers(PDO $database, array $main, array $data): void
{
    echo "\nTransfer issues\n";
    $manager = signed_in($main, 'manager');
    $post = fn (array $body) => post_api($manager, '/api/approvals/resolve-transfer.php', $body);

    check('a note is required', $post(['transfer_id' => $data['t1'], 'outcome' => 'returned_to_source', 'note' => ''])['json']['error'] === 'REASON_REQUIRED');
    check('an unknown outcome is refused (422)', $post(['transfer_id' => $data['t1'], 'outcome' => 'lost', 'note' => 'x'])['status'] === 422);
    $response = $post(['transfer_id' => $data['t1'], 'outcome' => 'returned_to_source', 'note' => 'Seal broken, keep at source']);
    $t1 = row($database, 'SELECT status, resolution_outcome, resolution_note, resolved_by, resolved_at FROM transfers WHERE id = :id', ['id' => $data['t1']]);
    $i7 = row($database, 'SELECT status, branch_id FROM items WHERE id = :id', ['id' => $data['i7']]);
    check('return to the sending branch: transfer resolved with outcome, note, manager and time', $response['status'] === 200 && $t1['status'] === 'resolved'
        && $t1['resolution_outcome'] === 'returned_to_source' && $t1['resolution_note'] === 'Seal broken, keep at source'
        && (int) $t1['resolved_by'] === $main['accounts']['manager'] && $t1['resolved_at'] !== null);
    check('...and the item is available again in the sending branch (A)', $i7['status'] === 'available' && (int) $i7['branch_id'] === $main['branches']['A']);
    $response = $post(['transfer_id' => $data['t2'], 'outcome' => 'received', 'note' => 'Checked by phone, item is fine']);
    $i8 = row($database, 'SELECT status, branch_id FROM items WHERE id = :id', ['id' => $data['i8']]);
    check('accept at the receiving branch: the item is available in branch B', $response['status'] === 200 && $i8['status'] === 'available'
        && (int) $i8['branch_id'] === $main['branches']['B']);
    $response = $post(['transfer_id' => $data['t3'], 'outcome' => 'received', 'note' => 'x']);
    check('a transfer without a reported issue cannot be resolved (TRANSFER_NOT_PENDING)', $response['status'] === 409 && ($response['json']['error'] ?? '') === 'TRANSFER_NOT_PENDING');
    check('a resolved transfer cannot be resolved again', $post(['transfer_id' => $data['t1'], 'outcome' => 'received', 'note' => 'x'])['status'] === 409);
    check("another shop's transfer is not found (404)", $post(['transfer_id' => $data['tx'], 'outcome' => 'received', 'note' => 'x'])['status'] === 404);
}

function test_inspection(PDO $database, array $main, array $data): void
{
    echo "\nItems awaiting inspection\n";
    $manager = signed_in($main, 'manager');
    $post = fn (array $body) => post_api($manager, '/api/approvals/release-item.php', $body);

    check('the inspection result (note) is required', $post(['item_id' => $data['i10'], 'note' => ''])['json']['error'] === 'REASON_REQUIRED');
    $response = $post(['item_id' => $data['i10'], 'note' => 'Polished, no damage']);
    check('releasing works: the item is available again', $response['status'] === 200
        && row($database, 'SELECT status FROM items WHERE id = :id', ['id' => $data['i10']])['status'] === 'available');
    $response = $post(['item_id' => $data['i10'], 'note' => 'again']);
    check('an item that is not waiting for inspection cannot be released (ITEM_NOT_IN_INSPECTION)', $response['status'] === 409
        && ($response['json']['error'] ?? '') === 'ITEM_NOT_IN_INSPECTION');
    check('an available item cannot be "released"', $post(['item_id' => $data['i1'], 'note' => 'x'])['status'] === 409);
    $response = $post(['item_id' => $data['i11'], 'note' => 'x']);
    check('an item in an inactive branch cannot be released (BRANCH_INACTIVE)', $response['status'] === 409 && ($response['json']['error'] ?? '') === 'BRANCH_INACTIVE');
    $response = $post(['item_id' => $data['i12'], 'note' => 'x']);
    check('an item in an open transfer cannot be released (ITEM_IN_TRANSFER)', $response['status'] === 409 && ($response['json']['error'] ?? '') === 'ITEM_IN_TRANSFER');
    check("another shop's item is not found (404)", $post(['item_id' => $data['ix'], 'note' => 'x'])['status'] === 404);
}

function test_after(PDO $database, array $main, array $data): void
{
    echo "\nActivity log, history and counts after the decisions\n";
    $logged = $database->prepare("SELECT action, COUNT(*) AS c FROM activity_log WHERE shop_id = :s AND account_id = :m
                                   AND action IN ('discount_approved', 'discount_rejected', 'return_approved', 'return_rejected', 'transfer_resolved', 'item_released')
                                 GROUP BY action ORDER BY action");
    $logged->execute(['s' => $main['id'], 'm' => $main['accounts']['manager']]);
    check('every decision is in the activity log, by the manager (2 discounts approved, 1 rejected, 1 return approved, 1 rejected, 2 transfers, 1 release)',
        $logged->fetchAll(PDO::FETCH_KEY_PAIR) === ['discount_approved' => 2, 'discount_rejected' => 1, 'item_released' => 1,
            'return_approved' => 1, 'return_rejected' => 1, 'transfer_resolved' => 2]);
    check('log entries carry the branch of the request', (int) row($database, "SELECT branch_id FROM activity_log WHERE action = 'discount_rejected' AND record_id = :id",
        ['id' => (string) $data['d2']])['branch_id'] === $main['branches']['A']);

    $manager = signed_in($main, 'manager');
    $activity = http_request($manager, 'GET', '/activity.php?action=transfer_resolved', null, false)['body'];
    check('the activity log page shows the new event names and filters by them', str_contains($activity, 'حسم مشكلة تحويل') && str_contains($activity, 'id="activity-total">2<'));

    $history = http_request($manager, 'GET', '/approvals.php?status=decided', null, false)['body'];
    check('history: decided requests with the decision, the manager and the reason', str_contains($history, 'data-request="discount-' . $data['d1'] . '"')
        && str_contains($history, 'User manager') && str_contains($history, 'Return window has passed') && str_contains($history, 'Seal broken, keep at source'));
    check('history: the released item with its inspection result', str_contains($history, 'data-request="inspection-' . $data['i10'] . '-released"')
        && str_contains($history, 'Polished, no damage'));
    check('a stored reason is shown as text, never run (XSS)', !str_contains($history, '<script>alert(1)</script>') && str_contains($history, '&lt;script&gt;alert(1)&lt;/script&gt;'));
    check('decided requests have no decision buttons', preg_match('/data-request="discount-' . $data['d1'] . '"(?:(?!<\/article>).)*approval-form/s', $history) === 0);

    $page = http_request($manager, 'GET', '/approvals.php', null, false)['body'];
    check('still waiting: 2 discounts, 1 return, 0 transfer issues, 2 items', stat_value($page, 'pending-discount') === '2'
        && stat_value($page, 'pending-return') === '1' && stat_value($page, 'pending-transfer') === '0' && stat_value($page, 'pending-inspection') === '2');
    check('the sidebar count went down to 5', preg_match('/id="sidebar-pending-approvals">5</', $page) === 1);
    check('the dashboard shows 5 waiting', stat_value(http_request($manager, 'GET', '/overview.php', null, false)['body'], 'stat-pending') === '5');
}

/* ---------- Run ---------- */

$database = get_database_connection();
$real_counts = fn () => $database->query(
    "SELECT (SELECT COUNT(*) FROM shops WHERE cr_number NOT LIKE 'TEST-%') || '/' ||
            (SELECT COUNT(*) FROM accounts WHERE email NOT LIKE '%" . TEST_EMAIL_DOMAIN . "') || '/' ||
            (SELECT COUNT(*) FROM items WHERE code NOT LIKE 'TAP-%') || '/' || (SELECT COUNT(*) FROM discount_approvals) || '/' ||
            (SELECT COUNT(*) FROM return_requests) || '/' || (SELECT COUNT(*) FROM transfers) || '/' || (SELECT COUNT(*) FROM sales) || '/' ||
            (SELECT COUNT(*) FROM gold_rates)"
)->fetchColumn();
$before = $real_counts();
$rate = get_latest_gold_rate();
if ($rate === null) {
    echo "No gold rate in the database: return requests need one for their sold lines. Open the app once to fetch a rate.\n";
    exit(1);
}

try {
    $main = create_shop($database, 'MAIN', $suffix, ['A' => [true, 500], 'B' => [true, 500], 'C' => [false, 500]]);
    $other = create_shop($database, 'OTHER', $suffix, ['X' => [true, 500]]);
    $d = [];

    // Discounts: d1/d4 on an available item, d2 to reject, d3 on a sold item, d5 in the inactive branch C
    $d['i1'] = add_item($database, $main, 'A', 'available');
    $d['i2'] = add_item($database, $main, 'A', 'available');
    $d['i3'] = add_item($database, $main, 'A', 'sold');
    $d['i13'] = add_item($database, $main, 'C', 'available');
    $d['d1'] = add_discount_request($database, $main, 'A', [$d['i1']], 100000, 8000);   // 8% against a 5% limit
    $d['d2'] = add_discount_request($database, $main, 'A', [$d['i2']], 100000, 9000);
    $d['d3'] = add_discount_request($database, $main, 'A', [$d['i3']], 100000, 7000);
    $d['d4'] = add_discount_request($database, $main, 'A', [$d['i2']], 100000, 6000);
    $d['d5'] = add_discount_request($database, $main, 'C', [$d['i13']], 100000, 6000);

    // Returns: one sale in branch A with three lines; r3's item is no longer sold
    $d['i4'] = add_item($database, $main, 'A', 'sold');
    $d['i5'] = add_item($database, $main, 'A', 'sold');
    $d['i6'] = add_item($database, $main, 'A', 'available');
    $sale = insert_row($database,
        "INSERT INTO sales (invoice_no, shop_id, branch_id, account_id, payment_method, idempotency_key, gold_fils, making_fils, fees_fils,
                            subtotal_fils, discount_fils, vat_fils, total_fils, tax_enabled, tax_rate_bp, tax_base, shop_name_ar, shop_name_en,
                            shop_cr_number, shop_address_ar, shop_address_en, shop_phone, shop_email, branch_name_ar, branch_name_en,
                            branch_address_ar, branch_address_en, branch_phone, seller_name_ar, seller_name_en)
         VALUES (:inv, :s, :b, :a, 'cash', :key, 300000, 0, 0, 300000, 0, 0, 300000, 'f', 0, 'value_add', '', '', '', '', '', '', '', '', '', '', '', '', '', '')",
        ['inv' => 'TEST-INV-' . $suffix, 's' => $main['id'], 'b' => $main['branches']['A'], 'a' => $main['accounts']['seller'], 'key' => 'test-' . $suffix]);
    foreach (['r1' => 'i4', 'r2' => 'i5', 'r3' => 'i6'] as $request => $item) {
        $line = insert_row($database,
            "INSERT INTO sale_lines (sale_id, item_id, item_code, item_type, description_ar, description_en, karat, weight_mg, gold_rate_id, rate_source,
                                     rate_fetched_at, karat_rate_fils, rate_derived, making_basis, making_value, gold_fils, making_fils, fees_fils,
                                     subtotal_fils, discount_fils, taxable_fils, vat_fils, total_fils, cost_fils)
             VALUES (:sale, :item, :code, 'ring', '', '', 21, 4000, :rate, 'test', now(), 25000, 't', 'per_gram', 0, 100000, 0, 0, 100000, 0, 0, 0, 100000, 100000)",
            ['sale' => $sale, 'item' => $d[$item], 'code' => 'TAP-LINE-' . $request, 'rate' => $rate['id']]);
        $d[$request] = insert_row($database,
            'INSERT INTO return_requests (shop_id, branch_id, sale_id, sale_line_id, item_id, reason, paid_fils, requested_by)
             VALUES (:s, :b, :sale, :line, :item, :reason, 100000, :by)',
            ['s' => $main['id'], 'b' => $main['branches']['A'], 'sale' => $sale, 'line' => $line, 'item' => $d[$item],
             'reason' => 'Wrong size', 'by' => $main['accounts']['seller']]);
    }

    // Transfers: t1 and t2 with a reported issue, t3 simply on its way
    $d['i7'] = add_item($database, $main, 'A', 'in_transit');
    $d['i8'] = add_item($database, $main, 'A', 'in_transit');
    $d['i9'] = add_item($database, $main, 'A', 'in_transit');
    $d['t1'] = add_transfer($database, $main, $d['i7'], 'A', 'B', 'issue_reported');
    $d['t2'] = add_transfer($database, $main, $d['i8'], 'A', 'B', 'issue_reported');
    $d['t3'] = add_transfer($database, $main, $d['i9'], 'A', 'B', 'in_transit');

    // Inspection: i10 ready to release, i11 in the inactive branch, i12 still in an open transfer
    $d['i10'] = add_item($database, $main, 'A', 'pending_inspection');
    $d['i11'] = add_item($database, $main, 'C', 'pending_inspection');
    $d['i12'] = add_item($database, $main, 'A', 'pending_inspection');
    add_transfer($database, $main, $d['i12'], 'A', 'B', 'in_transit');

    // The other shop: a discount request, a transfer issue and an item awaiting inspection
    $d['ix'] = add_item($database, $other, 'X', 'pending_inspection');
    $other_item = add_item($database, $other, 'X', 'available');
    $d['dx'] = add_discount_request($database, $other, 'X', [$other_item], 100000, 9000);
    $moving = add_item($database, $other, 'X', 'in_transit');
    $other['branches']['Y'] = insert_row($database, "INSERT INTO branches (shop_id, name_ar, name_en) VALUES (:s, 'Y', 'Y')", ['s' => $other['id']]);
    $d['tx'] = add_transfer($database, $other, $moving, 'X', 'Y', 'issue_reported');

    test_access($main, $d);
    test_page($main, $other, $d);
    test_discounts($database, $main, $d);
    test_returns($database, $main, $d);
    test_transfers($database, $main, $d);
    test_inspection($database, $main, $d);
    test_after($database, $main, $d);
} finally {
    delete_test_data($database, $suffix);
}

echo "\nCleanup\n";
check('all test shops, requests, sales, transfers and items were removed',
    (int) $database->query("SELECT COUNT(*) FROM shops WHERE cr_number LIKE 'TEST-%-{$suffix}'")->fetchColumn() === 0
    && (int) $database->query("SELECT COUNT(*) FROM items WHERE code LIKE 'TAP-{$suffix}-%'")->fetchColumn() === 0);
check('real shops, accounts, items, requests, transfers, sales and gold rates are untouched', $real_counts() === $before);

print_summary_and_exit();
