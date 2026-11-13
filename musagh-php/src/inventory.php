<?php
/*
 * Inventory: checking, registering, listing and finding gold items (FR09-FR12, DR04, DR05).
 *
 * Every physical piece is its own row with a unique code (MS-10001, MS-10002, ...).
 * Items are always registered in the signed-in account's branch, with status "available".
 * Available items can later be edited (the code never changes, and every change is logged).
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/activity.php';
require_once __DIR__ . '/money.php';
require_once __DIR__ . '/pricing.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/item_types.php';
require_once __DIR__ . '/shop_settings.php';
require_once __DIR__ . '/gold_rates.php';

const ITEM_STATUSES = ['available', 'sold', 'in_transit', 'pending_inspection'];
const MAX_ITEMS_PER_BATCH = 200;
const MAX_ITEM_WEIGHT_MG = 5000000;   // 5 kg: anything heavier is surely a typing mistake
const ITEMS_PER_PAGE = 50;

/**
 * Purchase cost warning: the cost is compared with the gold value at today's rate.
 * Below 70% or above 300% of the gold value asks the employee to confirm (it is NOT an error:
 * stones and workmanship can make the cost much higher than the gold alone).
 */
const COST_WARNING_LOW_PERCENT = 70;
const COST_WARNING_HIGH_PERCENT = 300;

/** The columns of one item row, as typed by the employee or read from a file. */
const ITEM_ROW_FIELDS = [
    'type', 'karat', 'weight_g', 'cost_bhd', 'description_ar', 'description_en',
    'supplier', 'making_basis', 'making_value', 'fees_bhd',
];

const ARABIC_MAKING_BASES = ['لكل غرام' => 'per_gram', 'للقطعة' => 'per_item', 'نسبة' => 'percent_gold'];

/* ---------- Checking item rows ---------- */

function row_text(array $row, string $field): string
{
    $value = $row[$field] ?? '';
    return is_string($value) || is_int($value) || is_float($value) ? trim((string) $value) : '';
}

/** Accepts "21", "21K" or "21k". */
function read_karat(string $text): ?int
{
    $number = rtrim(strtolower($text), 'k');
    return ctype_digit($number) && in_array((int) $number, KARATS, true) ? (int) $number : null;
}

function read_making_basis(string $text): ?string
{
    if (in_array($text, MAKING_BASES, true)) {
        return $text;
    }
    return ARABIC_MAKING_BASES[$text] ?? null;
}

/**
 * Everything needed to check item rows for one shop:
 * its settings, its item types, and today's 24K gold rate (only when it is fresh, for the cost warning).
 */
function get_item_check_context(int $shop_id): array
{
    $settings = get_shop_settings($shop_id);
    $rate = get_latest_gold_rate();
    $rate_is_fresh = get_gold_rate_status($rate, (int) $settings['rate_max_age_hours']) === 'fresh';
    return [
        'settings'      => $settings,
        'type_lookup'   => build_item_type_lookup(list_item_types($shop_id)),
        'rate_24k_fils' => $rate_is_fresh ? (int) $rate['price_per_unit_fils'] : null,
    ];
}

/**
 * Checks one row. Empty making / fees use the shop's default settings.
 * Returns ['item' => normalised values] or ['errors' => [field => code]].
 */
function check_item_row(array $row, array $context): array
{
    $settings = $context['settings'];
    $errors = [];

    $type = resolve_item_type(row_text($row, 'type'), $context['type_lookup']);
    if ($type === null) {
        $errors['type'] = row_text($row, 'type') === '' ? 'required' : 'invalid_choice';
    }

    $karat = read_karat(row_text($row, 'karat'));
    if ($karat === null) {
        $errors['karat'] = row_text($row, 'karat') === '' ? 'required' : 'invalid_choice';
    }

    $weight_mg = parse_grams_to_mg(row_text($row, 'weight_g'));
    if (row_text($row, 'weight_g') === '') {
        $errors['weight_g'] = 'required';
    } elseif ($weight_mg === null || $weight_mg <= 0 || $weight_mg > MAX_ITEM_WEIGHT_MG) {
        $errors['weight_g'] = 'invalid_weight';
    }

    $cost_fils = parse_bhd_to_fils(row_text($row, 'cost_bhd'));
    if (row_text($row, 'cost_bhd') === '') {
        $errors['cost_bhd'] = 'required';
    } elseif ($cost_fils === null) {
        $errors['cost_bhd'] = 'invalid_amount';
    }

    // Making charges: the row's own values, or the shop defaults when left empty
    $basis_text = row_text($row, 'making_basis');
    $making_basis = $basis_text === '' ? $settings['making_basis'] : read_making_basis($basis_text);
    if ($making_basis === null) {
        $errors['making_basis'] = 'invalid_choice';
    }
    $making_value = (int) $settings['making_value'];
    $value_text = row_text($row, 'making_value');
    if ($value_text !== '' && $making_basis !== null) {
        $making_value = $making_basis === 'percent_gold'
            ? parse_decimal_to_integer($value_text, 2, 3)
            : parse_bhd_to_fils($value_text);
        if ($making_value === null || ($making_basis === 'percent_gold' && $making_value > 10000)) {
            $errors['making_value'] = $making_basis === 'percent_gold' ? 'invalid_percent' : 'invalid_amount';
        }
    } elseif ($value_text === '' && $basis_text !== '' && $making_basis !== $settings['making_basis']) {
        $errors['making_value'] = 'required';   // A different basis needs its own value
    }

    $fees_text = row_text($row, 'fees_bhd');
    $fees_fils = $fees_text === '' ? (int) $settings['fees_default_fils'] : parse_bhd_to_fils($fees_text);
    if ($fees_fils === null) {
        $errors['fees_bhd'] = 'invalid_amount';
    }

    $description_ar = row_text($row, 'description_ar');
    $description_en = row_text($row, 'description_en');
    $supplier = row_text($row, 'supplier');
    foreach (['description_ar' => $description_ar, 'description_en' => $description_en, 'supplier' => $supplier] as $field => $text) {
        if (mb_strlen($text) > 200) {
            $errors[$field] = 'too_long';
        }
    }

    if ($errors !== []) {
        return ['errors' => $errors];
    }
    return ['item' => [
        'item_type'      => $type,
        'karat'          => $karat,
        'weight_mg'      => $weight_mg,
        'cost_fils'      => $cost_fils,
        'making_basis'   => $making_basis,
        'making_value'   => $making_value,
        'fees_fils'      => $fees_fils,
        'description_ar' => $description_ar !== '' ? $description_ar : $description_en,
        'description_en' => $description_en !== '' ? $description_en : $description_ar,
        'supplier'       => $supplier,
    ]];
}

/**
 * Compares the purchase cost with the gold value at today's rate (when a fresh real rate exists).
 * Returns null when the cost looks normal (or there is no rate), otherwise
 * ['cost_bhd' => 'cost_low' | 'cost_high', 'gold_value_bhd' => '123.456'].
 */
function check_cost_warning(array $item, ?int $rate_24k_fils): ?array
{
    if ($rate_24k_fils === null) {
        return null;
    }
    $gold_fils = round_div($item['weight_mg'] * karat_rate_from_24k($rate_24k_fils, $item['karat']), 1000);
    if ($gold_fils <= 0) {
        return null;
    }
    if ($item['cost_fils'] * 100 < $gold_fils * COST_WARNING_LOW_PERCENT) {
        return ['cost_bhd' => 'cost_low', 'gold_value_bhd' => format_fils_as_bhd($gold_fils)];
    }
    if ($item['cost_fils'] * 100 > $gold_fils * COST_WARNING_HIGH_PERCENT) {
        return ['cost_bhd' => 'cost_high', 'gold_value_bhd' => format_fils_as_bhd($gold_fils)];
    }
    return null;
}

/**
 * Checks all rows. Returns
 * ['items' => [...], 'row_errors' => [row index => [field => code]], 'row_warnings' => [row index => warning]].
 */
function check_item_rows(array $rows, array $context): array
{
    $items = [];
    $row_errors = [];
    $row_warnings = [];
    foreach (array_values($rows) as $index => $row) {
        $result = check_item_row(is_array($row) ? $row : [], $context);
        if (isset($result['errors'])) {
            $row_errors[$index] = $result['errors'];
            continue;
        }
        $items[] = $result['item'];
        $warning = check_cost_warning($result['item'], $context['rate_24k_fils']);
        if ($warning !== null) {
            $row_warnings[$index] = $warning;
        }
    }
    return ['items' => $items, 'row_errors' => $row_errors, 'row_warnings' => $row_warnings];
}

/**
 * Replaces each row's type text ("Ring", "خاتم", "Anklet") with the matching type key, so the
 * review table's dropdown can select it. Text that matches no type is left as it is (shown as an error).
 */
function resolve_types_in_rows(array $rows, array $type_lookup): array
{
    foreach ($rows as $index => $row) {
        $key = resolve_item_type(row_text($row, 'type'), $type_lookup);
        if ($key !== null) {
            $rows[$index]['type'] = $key;
        }
    }
    return $rows;
}

/* ---------- Registering items (FR11) ---------- */

/**
 * Saves all items in one transaction: every item gets a unique code, the branch and "available".
 * Returns [['id' => .., 'code' => ..], ...].
 */
function register_items(array $account, int $branch_id, array $items): array
{
    $database = get_database_connection();
    $database->beginTransaction();

    try {
        $statement = $database->prepare(
            "INSERT INTO items (code, shop_id, branch_id, item_type, description_ar, description_en, karat, weight_mg,
                                supplier, cost_fils, making_basis, making_value, fees_fils, status, created_by)
             VALUES ('MS-' || nextval('item_code_seq'), :shop_id, :branch_id, :item_type, :description_ar, :description_en,
                     :karat, :weight_mg, :supplier, :cost_fils, :making_basis, :making_value, :fees_fils, 'available', :created_by)
             RETURNING id, code"
        );
        $saved = [];
        foreach ($items as $item) {
            $statement->execute($item + [
                'shop_id'    => $account['shop_id'],
                'branch_id'  => $branch_id,
                'created_by' => $account['id'],
            ]);
            $row = $statement->fetch();
            $saved[] = ['id' => (int) $row['id'], 'code' => $row['code']];
            log_activity(['branch_id' => $branch_id] + $account, 'item_registered', 'item', (string) $row['id'],
                sprintf('%s · %dK · %s g', $row['code'], $item['karat'], format_mg_as_grams($item['weight_mg'])));
        }
        $database->commit();
        return $saved;
    } catch (Throwable $error) {
        $database->rollBack();
        throw $error;
    }
}

/**
 * The branch new items go to: a branch account's own branch, or the manager's selected branch.
 * Returns null when there is no active branch to register into.
 */
function get_registration_branch(array $account): ?array
{
    require_once __DIR__ . '/navigation.php';
    $branch = get_active_branch($account, list_account_branches($account));
    return $branch !== null && $branch['is_active'] ? $branch : null;
}

/* ---------- Listing and finding items ---------- */

/**
 * Items the account may see, with filters. Returns ['items' => [...], 'total' => n].
 * $filters: branch_id, status, type, karat, search, page
 */
function list_items(array $account, array $filters): array
{
    $branch_ids = get_allowed_branch_ids($account);
    if ($branch_ids === []) {
        return ['items' => [], 'total' => 0];
    }
    if ($filters['branch_id'] !== null) {
        $branch_ids = in_array($filters['branch_id'], $branch_ids, true) ? [$filters['branch_id']] : [];
        if ($branch_ids === []) {
            return ['items' => [], 'total' => 0];
        }
    }

    $conditions = ['i.branch_id IN (' . implode(',', array_fill(0, count($branch_ids), '?')) . ')'];
    $params = $branch_ids;
    if ($filters['status'] !== null) {
        $conditions[] = 'i.status = ?';
        $params[] = $filters['status'];
    }
    if ($filters['type'] !== null) {
        $conditions[] = 'i.item_type = ?';
        $params[] = $filters['type'];
    }
    if ($filters['karat'] !== null) {
        $conditions[] = 'i.karat = ?';
        $params[] = $filters['karat'];
    }
    if ($filters['search'] !== '') {
        $conditions[] = '(i.code ILIKE ? OR i.description_ar ILIKE ? OR i.description_en ILIKE ? OR i.supplier ILIKE ?)';
        $pattern = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $filters['search']) . '%';
        array_push($params, $pattern, $pattern, $pattern, $pattern);
    }
    $where = implode(' AND ', $conditions);
    $database = get_database_connection();

    $count = $database->prepare("SELECT COUNT(*) FROM items i WHERE {$where}");
    $count->execute($params);

    $offset = (max(1, $filters['page']) - 1) * ITEMS_PER_PAGE;
    $statement = $database->prepare(
        "SELECT i.*, b.name_ar AS branch_name_ar, b.name_en AS branch_name_en
           FROM items i JOIN branches b ON b.id = i.branch_id
          WHERE {$where}
          ORDER BY i.created_at DESC, i.id DESC
          LIMIT " . ITEMS_PER_PAGE . " OFFSET {$offset}"
    );
    $statement->execute($params);

    return ['items' => $statement->fetchAll(), 'total' => (int) $count->fetchColumn()];
}

/** One item, but only if it is in a branch the account may see (null otherwise). */
function find_item_for_account(array $account, int $item_id): ?array
{
    $branch_ids = get_allowed_branch_ids($account);
    if ($branch_ids === []) {
        return null;
    }
    $statement = get_database_connection()->prepare(
        'SELECT i.*, b.name_ar AS branch_name_ar, b.name_en AS branch_name_en
           FROM items i JOIN branches b ON b.id = i.branch_id
          WHERE i.id = ? AND i.branch_id IN (' . implode(',', array_fill(0, count($branch_ids), '?')) . ')'
    );
    $statement->execute(array_merge([$item_id], $branch_ids));
    $row = $statement->fetch();
    return $row === false ? null : $row;
}

/** Several items by ID that the account may see (used for printing labels). */
function find_items_for_account(array $account, array $item_ids): array
{
    $items = [];
    foreach (array_slice(array_unique($item_ids), 0, MAX_ITEMS_PER_BATCH) as $item_id) {
        $item = find_item_for_account($account, (int) $item_id);
        if ($item !== null) {
            $items[] = $item;
        }
    }
    return $items;
}

/** The item's history from the activity log (registration, photo, later transfers and sales). */
function get_item_history(array $item): array
{
    $statement = get_database_connection()->prepare(
        "SELECT l.action, l.details, l.created_at, a.display_name_ar, a.display_name_en
           FROM activity_log l LEFT JOIN accounts a ON a.id = l.account_id
          WHERE l.record_type = 'item' AND l.record_id = :id AND l.shop_id = :shop_id
          ORDER BY l.created_at DESC, l.id DESC"
    );
    $statement->execute(['id' => (string) $item['id'], 'shop_id' => $item['shop_id']]);
    return $statement->fetchAll();
}

function set_item_photo(array $account, array $item, string $photo_file_name): void
{
    get_database_connection()->prepare('UPDATE items SET photo_path = :path WHERE id = :id')
        ->execute(['path' => $photo_file_name, 'id' => $item['id']]);
    log_activity(['branch_id' => $item['branch_id']] + $account, 'item_photo_changed', 'item', (string) $item['id'], $item['code']);
}

/* ---------- Editing a saved item ---------- */

/**
 * Only items that are "available" (in the shop, not sold, not being transferred or inspected) can be edited.
 * Sales keep their own copy of each item's details (sale_lines), so editing never changes an invoice.
 */
function item_can_be_edited(array $item): bool
{
    return $item['status'] === 'available';
}

/** The item's values in the same text format the employee types (to prefill the edit form). */
function item_to_form_values(array $item): array
{
    return [
        'type'           => $item['item_type'],
        'karat'          => (string) $item['karat'],
        'weight_g'       => format_mg_as_grams((int) $item['weight_mg']),
        'cost_bhd'       => format_fils_as_bhd((int) $item['cost_fils']),
        'description_ar' => $item['description_ar'],
        'description_en' => $item['description_en'],
        'supplier'       => $item['supplier'],
        'making_basis'   => $item['making_basis'],
        'making_value'   => format_making_value_for_input($item['making_basis'], (int) $item['making_value']),
        'fees_bhd'       => format_fils_as_bhd((int) $item['fees_fils']),
    ];
}

/** One changed value written in words for the activity log, e.g. "weight: 4.250 → 4.300". */
function describe_item_change(string $column, array $old, array $new, array $types): string
{
    $format = function (array $values) use ($column, $types): string {
        $value = $values[$column];
        if ($column === 'item_type') {
            return get_item_type_names($types, (string) $value)[1];
        }
        if ($column === 'weight_mg') {
            return format_mg_as_grams((int) $value) . ' g';
        }
        if ($column === 'cost_fils' || $column === 'fees_fils') {
            return format_fils_as_bhd((int) $value) . ' BHD';
        }
        if ($column === 'making_value') {
            return format_making_value_for_input($values['making_basis'], (int) $value);
        }
        return (string) $value;
    };
    $names = [
        'item_type' => 'type', 'karat' => 'karat', 'weight_mg' => 'weight', 'cost_fils' => 'purchase cost',
        'making_basis' => 'making basis', 'making_value' => 'making value', 'fees_fils' => 'fees',
        'description_ar' => 'description (AR)', 'description_en' => 'description (EN)', 'supplier' => 'supplier',
    ];
    return $names[$column] . ': ' . $format($old) . ' → ' . $format($new);
}

/**
 * Saves new values for one item. The code, branch, status and photo are never changed here.
 * $new comes from check_item_row(). The caller has already checked the account may see the item.
 * Returns ['changed' => [column names]] or ['error' => 'ITEM_NOT_EDITABLE'].
 */
function update_item(array $account, int $item_id, array $new, array $types): array
{
    $database = get_database_connection();
    $database->beginTransaction();
    try {
        // Lock the row so a sale or transfer cannot happen while it is being edited
        $statement = $database->prepare('SELECT * FROM items WHERE id = :id FOR UPDATE');
        $statement->execute(['id' => $item_id]);
        $old = $statement->fetch();
        if ($old === false || !item_can_be_edited($old)) {
            $database->rollBack();
            return ['error' => 'ITEM_NOT_EDITABLE'];
        }

        $changed = [];
        foreach ($new as $column => $value) {
            if ((string) $old[$column] !== (string) $value) {
                $changed[] = $column;
            }
        }
        if ($changed === []) {
            $database->rollBack();
            return ['changed' => []];
        }

        $assignments = implode(', ', array_map(fn ($column) => "{$column} = :{$column}", $changed));
        $values = ['id' => $item_id];
        foreach ($changed as $column) {
            $values[$column] = $new[$column];
        }
        $database->prepare("UPDATE items SET {$assignments}, updated_at = now() WHERE id = :id")->execute($values);

        $details = array_map(fn ($column) => describe_item_change($column, $old, $new, $types), $changed);
        log_activity(['branch_id' => $old['branch_id']] + $account, 'item_edited', 'item', (string) $item_id,
            $old['code'] . ' · ' . implode('; ', $details));

        $database->commit();
        return ['changed' => $changed];
    } catch (Throwable $error) {
        $database->rollBack();
        throw $error;
    }
}
