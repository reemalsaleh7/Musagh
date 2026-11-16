<?php
require_once __DIR__ . '/employee_common.php';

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
    return ['item' => array_intersect_key($item, array_flip(['id', 'code', 'item_type', 'description_ar', 'description_en', 'karat', 'weight_mg', 'status']))];
}

/** Full price-sensitive snapshot is hashed, so an approval never authorizes a changed quote. */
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
    $discount = parse_bhd_to_fils(employee_text($input, 'discount_bhd', 16) ?: '0');
    if ($discount === null) {
        employee_fail('VALIDATION');
    }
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
    try {
        $priced = price_quote($lines, $discount, get_tax_rule($settings));
    } catch (InvalidArgumentException $error) {
        employee_fail($error->getMessage());
    }
    $key = employee_hash(['items' => $items, 'rate' => $rate, 'tax' => get_tax_rule($settings),
        'discount' => $discount, 'branch' => $actor['branch_id'], 'limit' => $branch['discount_limit_bp']]);
    return $priced + ['quote_key' => $key, 'needs_approval' => !is_within_discount_limit($discount, $priced['totals']['subtotal_fils'], (int) $branch['discount_limit_bp']),
        'items' => $items, 'settings' => $settings, 'branch' => $branch, 'rate' => $rate];
}

function employee_quote(array $account, array $input): array
{
    $actor = employee_actor($account, 'sell');
    $quote = employee_build_quote($actor, $input);
    $statement = get_database_connection()->prepare('SELECT id, status, decision_reason FROM discount_approvals
        WHERE shop_id = :shop AND branch_id = :branch AND requested_by = :actor AND quote_key = :key ORDER BY id DESC LIMIT 1');
    $statement->execute(['shop' => $actor['shop_id'], 'branch' => $actor['branch_id'], 'actor' => $actor['id'], 'key' => $quote['quote_key']]);
    return array_intersect_key($quote, array_flip(['lines', 'totals', 'quote_key', 'needs_approval']))
        + ['approval' => $statement->fetch() ?: null, 'rate_source' => $quote['rate']['source'],
           'rate_updated_at' => $quote['rate']['provider_updated_at'] ?? $quote['rate']['fetched_at']];
}

function employee_request_discount(array $account, array $input): array
{
    return employee_mutation($account, 'sell', 'discount_request', $input, function ($db, $actor, $data) {
        $quote = employee_build_quote($actor, $data, true);
        if (!$quote['needs_approval']) {
            employee_fail('APPROVAL_NOT_REQUIRED');
        }
        if (get_string_field($data, 'quote_key') !== $quote['quote_key']) {
            employee_fail('QUOTE_CHANGED', 409);
        }
        $statement = $db->prepare("SELECT id, status FROM discount_approvals WHERE shop_id = :shop AND branch_id = :branch
            AND requested_by = :actor AND quote_key = :key AND status IN ('pending', 'approved') ORDER BY id DESC LIMIT 1");
        $statement->execute(['shop' => $actor['shop_id'], 'branch' => $actor['branch_id'], 'actor' => $actor['id'], 'key' => $quote['quote_key']]);
        $existing = $statement->fetch();
        $id = $existing['id'] ?? null;
        if ($id === null) {
            $id = employee_insert($db, 'discount_approvals', ['shop_id' => $actor['shop_id'], 'branch_id' => $actor['branch_id'],
                'requested_by' => $actor['id'], 'item_ids' => '{' . implode(',', array_column($quote['items'], 'id')) . '}',
                'subtotal_fils' => $quote['totals']['subtotal_fils'], 'discount_fils' => $quote['totals']['discount_fils'],
                'quote_key' => $quote['quote_key'], 'note' => employee_text($data, 'note', 1000)]);
            log_activity($actor, 'discount_requested', 'discount', (string) $id);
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
        $quote = employee_build_quote($actor, $data, true);
        if (get_string_field($data, 'quote_key') !== $quote['quote_key']) {
            employee_fail('QUOTE_CHANGED', 409);
        }
        $payment = employee_text($data, 'payment_method', 30, true);
        $reference = employee_text($data, 'payment_reference', 200);
        if (!in_array($payment, ['cash', 'card', 'bank_transfer'], true) || ($payment !== 'cash' && $reference === '')) {
            employee_fail('PAYMENT_INVALID');
        }
        $approval_id = null;
        if ($quote['needs_approval']) {
            if (empty($data['approval_id'])) {
                employee_fail('DISCOUNT_NEEDS_APPROVAL', 409);
            }
            $approval_id = employee_id($data['approval_id'] ?? 0);
            $statement = $db->prepare('SELECT * FROM discount_approvals WHERE id = :id AND shop_id = :shop AND branch_id = :branch FOR UPDATE');
            $statement->execute(['id' => $approval_id, 'shop' => $actor['shop_id'], 'branch' => $actor['branch_id']]);
            $approval = $statement->fetch();
            if (!$approval || $approval['status'] !== 'approved' || $approval['quote_key'] !== $quote['quote_key']
                || (int) $approval['requested_by'] !== (int) $actor['id'] || $approval['decided_at'] === null
                || !employee_valid_manager($db, $approval['decided_by'], (int) $actor['shop_id'])) {
                employee_fail('DISCOUNT_NEEDS_APPROVAL', 409);
            }
        }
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
        if ($approval_id !== null) {
            $db->prepare("UPDATE discount_approvals SET status = 'used' WHERE id = :id")->execute(['id' => $approval_id]);
        }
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
