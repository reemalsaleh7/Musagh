<?php
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/invoice_identity.php';
require_once __DIR__ . '/employee_common.php';
require_once __DIR__ . '/approvals.php';
require_once __DIR__ . '/cash_register.php';

function employee_search(array $account, array $input): array
{
    $actor = employee_actor($account, 'sell');
    $text = employee_text($input, 'search', 80, true);
    $pattern = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $text) . '%';
    $statement = get_database_connection()->prepare("SELECT id, code, description_ar, description_en, karat, weight_mg FROM items
        WHERE shop_id = :shop AND branch_id = :branch AND status = 'available'
          AND (code ILIKE :code OR description_ar ILIKE :ar OR description_en ILIKE :en) ORDER BY code LIMIT 25");
    $statement->execute(['shop' => $actor['shop_id'], 'branch' => $actor['branch_id'], 'code' => $pattern, 'ar' => $pattern, 'en' => $pattern]);
    return ['items' => $statement->fetchAll()];
}

function employee_scan(array $account, array $input): array
{
    $actor = employee_actor($account, 'sell');
    $code = employee_text($input, 'code', 80, true);
    $statement = get_database_connection()->prepare('SELECT id FROM items WHERE shop_id = :shop AND branch_id = :branch AND code = :code');
    $statement->execute(['shop' => $actor['shop_id'], 'branch' => $actor['branch_id'], 'code' => $code]);
    $id = $statement->fetchColumn();
    if (!$id) {
        employee_fail('NOT_FOUND', 404);
    }
    $item = employee_item(get_database_connection(), $actor, (int) $id);
    if ($item['status'] !== 'available') {
        employee_fail('ITEM_NOT_AVAILABLE', 409);
    }
    // A scan (first or repeat) starts this item afresh: its discount is reset, so a request still waiting for it no
    // longer matches anything and is marked replaced for the manager.
    if (supersede_discount_requests(get_database_connection(), (int) $actor['shop_id'], (int) $actor['branch_id'], (int) $id) > 0) {
        log_activity($actor, 'discount_request_superseded', 'item', (string) $id, 'rescanned');
    }
    return ['item' => array_intersect_key($item, array_flip(['id', 'code', 'item_type', 'description_ar', 'description_en', 'karat', 'weight_mg', 'status']))];
}

/**
 * Per-item discounts from the request: 'line_discounts' => [['item_id' => id, 'discount_bhd' => '1.500', 'scan_id' => '...'], ...].
 * scan_id is chosen by the sales page each time the item is scanned (a rescan gives a new one). It is part of the
 * line's approval key, so an approval or request made before a rescan never applies after it.
 * Returns [item_id => ['fils' => int, 'scan' => string]]. Items without an entry have no discount.
 */
function employee_line_discounts(array $input, array $ids): array
{
    $entries = $input['line_discounts'] ?? [];
    if (!is_array($entries) || !array_is_list($entries) || count($entries) > count($ids)) {
        employee_fail('VALIDATION');
    }
    $result = [];
    foreach ($entries as $entry) {
        if (!is_array($entry) || !isset($entry['item_id']) || !is_string($entry['discount_bhd'] ?? '0') || !is_string($entry['scan_id'] ?? '')) {
            employee_fail('VALIDATION');   // Monetary request fields use decimal strings, never silent coercion.
        }
        $id = employee_id($entry['item_id']);
        $text = trim($entry['discount_bhd'] ?? '0');
        $fils = parse_bhd_to_fils($text === '' ? '0' : $text);
        $scan = $entry['scan_id'] ?? '';
        if (!in_array($id, $ids, true) || isset($result[$id]) || $fils === null || !preg_match('/^[A-Za-z0-9]{0,64}$/', $scan)) {
            employee_fail('VALIDATION');
        }
        $result[$id] = ['fils' => $fils, 'scan' => $scan];
    }
    return $result;
}

/**
 * Full price-sensitive snapshot is hashed, so an approval never authorizes a changed quote.
 * Each item has its OWN discount (never spread over the cart); each line gets its own approval key ('line_key')
 * and 'needs_approval' (discount above the branch limit for THAT item's subtotal).
 */
function employee_build_quote(array $actor, array $input, bool $lock = false): array
{
    $ids = $input['item_ids'] ?? null;
    if (!is_array($ids) || !array_is_list($ids) || $ids === [] || count($ids) > MAX_ITEMS_PER_BATCH) {
        employee_fail('VALIDATION');
    }
    $ids = array_map('employee_id', $ids);
    if (count(array_unique($ids)) !== count($ids)) {
        employee_fail('DUPLICATE_ITEM');
    }
    sort($ids, SORT_NUMERIC); // All checkout contenders acquire item locks in the same order.
    if (array_key_exists('discount_bhd', $input) && !is_string($input['discount_bhd'])) {
        employee_fail('VALIDATION'); // Monetary request fields use decimal strings, never silent coercion.
    }
    // The invoice-wide discount (spread over all items) was replaced by per-item discounts: only "0" is accepted
    $invoice_discount = parse_bhd_to_fils(employee_text($input, 'discount_bhd', 16) ?: '0');
    if ($invoice_discount === null) {
        employee_fail('VALIDATION');
    }
    if ($invoice_discount !== 0) {
        employee_fail('INVOICE_DISCOUNT_UNSUPPORTED');
    }
    $requested = employee_line_discounts($input, $ids);
    $db = get_database_connection();
    $statement = $db->prepare('SELECT * FROM shop_settings WHERE shop_id = :shop' . ($lock ? ' FOR SHARE' : ''));
    $statement->execute(['shop' => $actor['shop_id']]);
    $settings = $statement->fetch();
    if (!$settings) {
        employee_fail('SETTINGS_UNAVAILABLE', 409);
    }
    $statement = $db->prepare('SELECT * FROM branches WHERE id = :id AND shop_id = :shop' . ($lock ? ' FOR SHARE' : ''));
    $statement->execute(['id' => $actor['branch_id'], 'shop' => $actor['shop_id']]);
    $branch = $statement->fetch();
    $rate = get_latest_gold_rate();
    if (!$rate || get_gold_rate_status($rate, (int) $settings['rate_max_age_hours']) !== 'fresh') {
        employee_fail('RATE_STALE', 409);
    }
    $items = [];
    $lines = [];
    foreach ($ids as $id) {
        $item = employee_item($db, $actor, $id, $lock);
        if ($item['status'] !== 'available') {
            employee_fail('ITEM_NOT_AVAILABLE', 409);
        }
        $items[] = $item;
        $karat_rate = karat_rate_from_24k((int) $rate['price_per_unit_fils'], (int) $item['karat']);
        $line = price_item_line($item, $karat_rate);
        $lines[] = $line + ['item_id' => (int) $id, 'code' => $item['code'], 'karat' => (int) $item['karat'],
            'weight_mg' => (int) $item['weight_mg'], 'karat_rate_fils' => $karat_rate];
    }
    $discounts = array_map(fn ($line) => $requested[$line['item_id']]['fils'] ?? 0, $lines);
    try {
        $priced = price_quote_line_discounts($lines, $discounts, get_tax_rule($settings));
    } catch (InvalidArgumentException $error) {
        employee_fail($error->getMessage());
    }
    $limit = (int) $branch['discount_limit_bp'];
    $needs_approval = false;
    foreach ($priced['lines'] as $index => $line) {
        $scan = $requested[$line['item_id']]['scan'] ?? '';
        // One item, its price inputs, its discount and its scan: an approval is valid for exactly this line
        $priced['lines'][$index]['scan_id'] = $scan;
        $priced['lines'][$index]['line_key'] = employee_hash(['item' => $items[$index], 'rate' => $rate, 'tax' => get_tax_rule($settings),
            'discount' => $line['discount_fils'], 'scan' => $scan, 'branch' => $actor['branch_id'], 'limit' => $limit]);
        $priced['lines'][$index]['needs_approval'] = !is_within_discount_limit($line['discount_fils'], $line['subtotal_fils'], $limit);
        $needs_approval = $needs_approval || $priced['lines'][$index]['needs_approval'];
    }
    $key = employee_hash(['items' => $items, 'rate' => $rate, 'tax' => get_tax_rule($settings),
        'lines' => array_column($priced['lines'], 'line_key'), 'branch' => $actor['branch_id'], 'limit' => $limit]);
    return $priced + ['quote_key' => $key, 'needs_approval' => $needs_approval,
        'items' => $items, 'settings' => $settings, 'branch' => $branch, 'rate' => $rate];
}

/** The newest approval request of this cashier for each line key: [line_key => row]. */
function employee_line_approvals(PDO $db, array $actor, array $keys): array
{
    $found = [];
    $statement = $db->prepare('SELECT id, status, decision_reason, quote_key, discount_fils FROM discount_approvals
        WHERE shop_id = :shop AND branch_id = :branch AND requested_by = :actor AND quote_key = :key ORDER BY id DESC LIMIT 1');
    foreach (array_unique($keys) as $key) {
        $statement->execute(['shop' => $actor['shop_id'], 'branch' => $actor['branch_id'], 'actor' => $actor['id'], 'key' => $key]);
        $row = $statement->fetch();
        if ($row) {
            $found[$key] = $row;
        }
    }
    return $found;
}

/**
 * $after_pricing (optional): receives ($actor, full quote, answer) and returns a status that is added to the
 * answer as 'customer_display'. The sales page uses it to show THIS same quote on the customer display
 * (see customer_display_sales.php), so the cashier and the customer never get two different calculations.
 */
function employee_quote(array $account, array $input, ?callable $after_pricing = null): array
{
    $actor = employee_actor($account, 'sell');
    $quote = employee_build_quote($actor, $input);
    // Each discounted line has its own approval request (by its line key). There is no invoice-wide approval any more.
    $approvals = employee_line_approvals(get_database_connection(), $actor,
        array_column(array_filter($quote['lines'], fn ($line) => $line['discount_fils'] > 0), 'line_key'));
    foreach ($quote['lines'] as $index => $line) {
        $row = $approvals[$line['line_key']] ?? null;
        $quote['lines'][$index]['approval'] = $row === null ? null
            : ['id' => (int) $row['id'], 'status' => $row['status'], 'decision_reason' => $row['decision_reason']];
    }
    $answer = array_intersect_key($quote, array_flip(['lines', 'totals', 'quote_key', 'needs_approval']))
        + ['approval' => null, 'rate_source' => $quote['rate']['source'],
           'rate_updated_at' => $quote['rate']['provider_updated_at'] ?? $quote['rate']['fetched_at']];
    if ($after_pricing !== null) {
        $answer['customer_display'] = $after_pricing($actor, $quote, $answer);
    }
    return $answer;
}

function employee_request_discount(array $account, array $input): array
{
    return employee_mutation($account, 'sell', 'discount_request', $input, function ($db, $actor, $data) {
        // One request for ONE item's discount (item_id), tied to that line's key (its item, price, discount and scan)
        $quote = employee_build_quote($actor, $data, true);
        $item_id = employee_id($data['item_id'] ?? 0);
        $matches = array_values(array_filter($quote['lines'], fn ($line) => $line['item_id'] === $item_id));
        if ($matches === []) {
            employee_fail('VALIDATION');
        }
        $line = $matches[0];
        if ($line['discount_fils'] === 0 || !$line['needs_approval']) {
            employee_fail('APPROVAL_NOT_REQUIRED');
        }
        if (get_string_field($data, 'line_key') !== $line['line_key']) {
            employee_fail('QUOTE_CHANGED', 409);
        }
        $statement = $db->prepare("SELECT id, status FROM discount_approvals WHERE shop_id = :shop AND branch_id = :branch
            AND requested_by = :actor AND quote_key = :key AND status IN ('pending', 'approved') ORDER BY id DESC LIMIT 1");
        $statement->execute(['shop' => $actor['shop_id'], 'branch' => $actor['branch_id'], 'actor' => $actor['id'], 'key' => $line['line_key']]);
        $existing = $statement->fetch();
        $id = $existing['id'] ?? null;
        if ($id === null) {
            // A newer request for this item replaces the ones still waiting
            supersede_discount_requests($db, (int) $actor['shop_id'], (int) $actor['branch_id'], $item_id);
            $id = employee_insert($db, 'discount_approvals', ['shop_id' => $actor['shop_id'], 'branch_id' => $actor['branch_id'],
                'requested_by' => $actor['id'], 'item_ids' => '{' . $item_id . '}',
                'subtotal_fils' => $line['subtotal_fils'], 'discount_fils' => $line['discount_fils'],
                'quote_key' => $line['line_key'], 'note' => employee_text($data, 'note', 1000)]);
            log_activity($actor, 'discount_requested', 'discount', (string) $id);
            notify_approval_request((int) $actor['shop_id'], (int) $actor['id'], 'discount', (int) $id);
        }
        return ['approval_id' => (int) $id, 'status' => $existing['status'] ?? 'pending'];
    });
}

/** Approval must be attributable to an actual manager of this shop, never a client flag. */
function employee_valid_manager(PDO $db, $id, int $shop): bool
{
    if ($id === null) {
        return false;
    }
    $statement = $db->prepare("SELECT 1 FROM accounts WHERE id = :id AND shop_id = :shop AND role = 'manager'");
    $statement->execute(['id' => $id, 'shop' => $shop]);
    return $statement->fetchColumn() !== false;
}

function employee_checkout(array $account, array $input): array
{
    return employee_mutation($account, 'sell', 'checkout', $input, function ($db, $actor, $data, $request_key) {
        // The branch's open register session takes this sale (locked FOR SHARE before the items: a closing waits for it)
        $register_session_id = register_session_for_write($db, $actor);
        $quote = employee_build_quote($actor, $data, true);
        if (get_string_field($data, 'quote_key') !== $quote['quote_key']) {
            employee_fail('QUOTE_CHANGED', 409);
        }
        $payment = employee_text($data, 'payment_method', 30, true);
        $reference = employee_text($data, 'payment_reference', 200);
        if (!in_array($payment, ['cash', 'card', 'bank_transfer'], true) || ($payment !== 'cash' && $reference === '')) {
            employee_fail('PAYMENT_INVALID');
        }
        // Every line whose discount is above the limit needs an approved request for exactly that line (its line key:
        // item, price, discount and scan), decided by a manager of this shop. The server finds them itself.
        $approval_ids = [];
        $statement = $db->prepare("SELECT * FROM discount_approvals WHERE shop_id = :shop AND branch_id = :branch AND requested_by = :actor
            AND quote_key = :key AND status = 'approved' ORDER BY id DESC LIMIT 1 FOR UPDATE");
        foreach ($quote['lines'] as $line) {
            if (!$line['needs_approval']) {
                continue;
            }
            $statement->execute(['shop' => $actor['shop_id'], 'branch' => $actor['branch_id'], 'actor' => $actor['id'], 'key' => $line['line_key']]);
            $approval = $statement->fetch();
            if (!$approval || $approval['decided_at'] === null || (int) $approval['discount_fils'] !== $line['discount_fils']
                || !employee_valid_manager($db, $approval['decided_by'], (int) $actor['shop_id'])) {
                employee_fail('DISCOUNT_NEEDS_APPROVAL', 409);
            }
            $approval_ids[] = (int) $approval['id'];
        }
        // The sale keeps a link to the first approval (the table has one column); every approval used is marked 'used'
        $approval_id = $approval_ids[0] ?? null;
        $statement = $db->prepare('SELECT * FROM shops WHERE id = :id FOR SHARE');
        $statement->execute(['id' => $actor['shop_id']]);
        $shop = $statement->fetch();
        $db->prepare('INSERT INTO invoice_counters (shop_id) VALUES (:shop) ON CONFLICT DO NOTHING')->execute(['shop' => $actor['shop_id']]);
        $counter = $db->prepare('UPDATE invoice_counters SET last_number = last_number + 1 WHERE shop_id = :shop RETURNING last_number');
        $counter->execute(['shop' => $actor['shop_id']]);
        $number = 'INV-' . $actor['shop_id'] . '-' . $counter->fetchColumn();
        $sale = ['invoice_no' => $number, 'shop_id' => $actor['shop_id'], 'branch_id' => $actor['branch_id'], 'account_id' => $actor['id'],
            'payment_method' => $payment, 'payment_reference' => $reference, 'customer_name' => employee_text($data, 'customer_name', 200),
            'discount_approval_id' => $approval_id];
        $sale += $quote['totals'];
        $sale += ['tax_enabled' => $quote['settings']['tax_enabled'] ? 't' : 'f', 'tax_rate_bp' => $quote['settings']['tax_rate_bp'], 'tax_base' => $quote['settings']['tax_base']];
        foreach (['name_ar', 'name_en', 'cr_number', 'address_ar', 'address_en', 'phone', 'email'] as $field) {
            $sale['shop_' . $field] = $shop[$field];
        }
        foreach (['name_ar', 'name_en', 'address_ar', 'address_en', 'phone'] as $field) {
            $sale['branch_' . $field] = $quote['branch'][$field];
        }
        $sale['seller_name_ar'] = $actor['display_name_ar'];
        $sale['seller_name_en'] = $actor['display_name_en'];
        // Keep the existing sales uniqueness guard tied to the original scoped intent too.
        $sale['idempotency_key'] = employee_hash([$actor['id'], 'checkout', $request_key]);
        if ($register_session_id !== null) {
            $sale['register_session_id'] = $register_session_id;
        }
        $sale_id = employee_insert($db, 'sales', $sale);
        foreach ($quote['items'] as $index => $item) {
            $line = $quote['lines'][$index];
            $snapshot = ['sale_id' => $sale_id, 'item_id' => $item['id'], 'item_code' => $item['code'], 'item_type' => $item['item_type'],
                'description_ar' => $item['description_ar'], 'description_en' => $item['description_en'], 'karat' => $item['karat'], 'weight_mg' => $item['weight_mg'],
                'gold_rate_id' => $quote['rate']['id'], 'rate_source' => $quote['rate']['source'], 'rate_fetched_at' => $quote['rate']['fetched_at'],
                'karat_rate_fils' => $line['karat_rate_fils'], 'rate_derived' => (int) $item['karat'] !== 24 ? 't' : 'f',
                'making_basis' => $item['making_basis'], 'making_value' => $item['making_value'], 'cost_fils' => $item['cost_fils']];
            foreach (['gold_fils', 'making_fils', 'fees_fils', 'subtotal_fils', 'discount_fils', 'taxable_fils', 'vat_fils', 'total_fils'] as $field) {
                $snapshot[$field] = $line[$field];
            }
            employee_insert($db, 'sale_lines', $snapshot);
            $db->prepare("UPDATE items SET status = 'sold' WHERE id = :id")->execute(['id' => $item['id']]);
            employee_item_event($actor, $item, 'item_sold');
        }
        foreach ($approval_ids as $used_id) {
            $db->prepare("UPDATE discount_approvals SET status = 'used' WHERE id = :id")->execute(['id' => $used_id]);
        }
        // The invoice keeps its own copy of the logo (and the stamp, if printed) from this moment
        snapshot_invoice_identity($db, (int) $sale_id, (int) $actor['shop_id'], (int) $actor['branch_id']);
        log_activity($actor, 'sale_completed', 'sale', (string) $sale_id, $number);
        return ['sale_id' => $sale_id, 'invoice_no' => $number, 'total_fils' => $quote['totals']['total_fils']];
    });
}

function employee_invoice(array $account, int $id, bool $printing = false): array
{
    $actor = employee_actor($account, $printing ? 'print_invoices' : 'view_invoices');
    $statement = get_database_connection()->prepare('SELECT * FROM sales WHERE id = :id AND shop_id = :shop AND branch_id = :branch');
    $statement->execute(['id' => $id, 'shop' => $actor['shop_id'], 'branch' => $actor['branch_id']]);
    $sale = $statement->fetch();
    if (!$sale) {
        employee_fail('NOT_FOUND', 404);
    }
    $statement = get_database_connection()->prepare('SELECT id, item_id, item_code, item_type, description_ar, description_en, karat, weight_mg,
        gold_rate_id, rate_source, rate_fetched_at, karat_rate_fils, making_fils, fees_fils, gold_fils, subtotal_fils, discount_fils, taxable_fils, vat_fils, total_fils
        FROM sale_lines WHERE sale_id = :id ORDER BY id');
    $statement->execute(['id' => $id]);
    return ['sale' => $sale, 'lines' => $statement->fetchAll()];
}
