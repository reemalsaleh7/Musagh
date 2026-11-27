<?php
/*
 * Isolated fixtures for the cash register tests (backend and browser). TEST DATABASE ONLY.
 *
 * register_fixture_create() makes a NEW shop for each run: branches A and B, a branch account per branch (Sell on),
 * two managers, a manager of a second shop, fresh available items in each branch and a temporary fresh gold rate
 * (source 'test-register-fx'), so a run never depends on stock sold or register sessions left by an earlier run.
 * register_fixture_clean() removes everything it created (sales, refunds, sessions, closings, notifications...).
 *
 * CLI (used by the browser test):  php tests/cash_register_fixtures.php create <out.json>   |   clean <in.json>
 * The JSON holds the test accounts' password: write it to a private temp file, never print it.
 */

require_once __DIR__ . '/../src/database.php';
require_once __DIR__ . '/../src/cash_register.php';

function register_fixture_guard(PDO $db): void
{
    $name = (string) $db->query('SELECT current_database()')->fetchColumn();
    if (!str_contains($name, 'test') || !register_schema_ready()) {
        fwrite(STDERR, "Refusing to run: '{$name}' is not a test database with the register migrations.\n");
        exit(2);
    }
}

function register_fixture_insert(PDO $db, string $sql, array $params): int
{
    $statement = $db->prepare($sql . ' RETURNING id');
    $statement->execute($params);
    return (int) $statement->fetchColumn();
}

/** Creates the fixture; returns ids, emails, the password and item codes. $items_per_branch fresh items in A and B. */
function register_fixture_create(PDO $db, int $items_per_branch = 8): array
{
    register_fixture_guard($db);
    $suffix = bin2hex(random_bytes(4));
    $password = bin2hex(random_bytes(10));
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $fx = ['suffix' => $suffix, 'password' => $password, 'emails' => [], 'accounts' => [], 'branches' => [], 'items' => [], 'shops' => []];
    $fx['rate_id'] = register_fixture_insert($db, "INSERT INTO gold_rates (karat, price_per_unit_fils, source, fetched_at, provider_updated_at)
                                                  VALUES (24, 43100, 'test-register-fx', now(), now())", []);
    foreach (['main' => 'Riffa Gold ' . $suffix, 'other' => 'Other Shop ' . $suffix] as $key => $name) {
        $fx['shops'][$key] = register_fixture_insert($db, "INSERT INTO shops (name_ar, name_en, cr_number, status) VALUES (:ar, :en, :cr, 'active')",
            ['ar' => $key === 'main' ? 'مجوهرات الرفاع ' . $suffix : 'محل آخر ' . $suffix, 'en' => $name, 'cr' => 'TEST-REGFX-' . $key . '-' . $suffix]);
        $db->prepare("INSERT INTO shop_settings (shop_id, tax_enabled, tax_rate_bp, tax_base) VALUES (:s, 't', 1000, 'value_add')")->execute(['s' => $fx['shops'][$key]]);
    }
    $shop = $fx['shops']['main'];
    foreach (['A' => ['فرع الرفاع', 'Riffa branch'], 'B' => ['فرع المنامة', 'Manama branch']] as $key => [$ar, $en]) {
        $fx['branches'][$key] = register_fixture_insert($db, 'INSERT INTO branches (shop_id, name_ar, name_en) VALUES (:s, :ar, :en)', ['s' => $shop, 'ar' => $ar, 'en' => $en]);
    }
    $other_branch = register_fixture_insert($db, "INSERT INTO branches (shop_id, name_ar, name_en) VALUES (:s, 'فرع', 'Branch')", ['s' => $fx['shops']['other']]);
    $people = [
        'branchA' => ['branch', $shop, $fx['branches']['A'], ['كاشير الرفاع', 'Riffa cashier']],
        'branchB' => ['branch', $shop, $fx['branches']['B'], ['كاشير المنامة', 'Manama cashier']],
        'manager' => ['manager', $shop, null, ['سارة (المديرة)', 'Sara (manager)']],
        'manager2' => ['manager', $shop, null, ['مدير ثان', 'Second manager']],
        'otherManager' => ['manager', $fx['shops']['other'], null, ['مدير آخر', 'Other manager']],
        'otherBranch' => ['branch', $fx['shops']['other'], $other_branch, ['فرع آخر', 'Other branch']],
    ];
    foreach ($people as $key => [$role, $shop_id, $branch_id, [$ar, $en]]) {
        $fx['emails'][$key] = strtolower($key) . '-regfx-' . $suffix . '@musagh-test.invalid';
        $fx['accounts'][$key] = register_fixture_insert($db,
            "INSERT INTO accounts (role, shop_id, branch_id, display_name_ar, display_name_en, email, password_hash, status,
                                   can_sell, can_register_inventory, can_transfer, can_print_invoices, can_use_support)
             VALUES (:r, :s, :b, :ar, :en, :e, :h, 'active', 't', 'f', 'f', 't', 'f')",
            ['r' => $role, 's' => $shop_id, 'b' => $branch_id, 'ar' => $ar, 'en' => $en, 'e' => $fx['emails'][$key], 'h' => $hash]);
    }
    foreach (['A', 'B'] as $key) {
        for ($i = 1; $i <= $items_per_branch; $i++) {
            $code = 'RGX-' . $suffix . '-' . $key . $i;
            register_fixture_insert($db, "INSERT INTO items (code, shop_id, branch_id, item_type, description_ar, description_en, karat, weight_mg, cost_fils,
                                                          making_basis, making_value, status, created_by)
                                         VALUES (:c, :s, :b, 'ring', 'خاتم اختبار', 'Test ring', 21, :w, 150000, 'per_gram', 2000, 'available', :by)",
                ['c' => $code, 's' => $shop, 'b' => $fx['branches'][$key], 'w' => 3000 + 250 * $i, 'by' => $fx['accounts']['manager']]);
            $fx['items'][$key][] = $code;
        }
    }
    return $fx;
}

function register_fixture_clean(PDO $db, array $fx): void
{
    register_fixture_guard($db);
    foreach ($fx['shops'] as $shop) {
        $shop = (int) $shop;
        $accounts = "SELECT id FROM accounts WHERE shop_id = {$shop}";
        $db->exec("UPDATE cash_register_sessions SET current_closing_id = NULL WHERE shop_id = {$shop}");
        foreach (["DELETE FROM notifications WHERE shop_id = {$shop} OR account_id IN ({$accounts})", "DELETE FROM return_requests WHERE shop_id = {$shop}",
                  "DELETE FROM discount_approvals WHERE shop_id = {$shop}",
                  "DELETE FROM sale_lines WHERE sale_id IN (SELECT id FROM sales WHERE shop_id = {$shop})", "DELETE FROM sales WHERE shop_id = {$shop}",
                  "DELETE FROM cash_register_closings WHERE shop_id = {$shop}", "DELETE FROM cash_register_movements WHERE shop_id = {$shop}",
                  "DELETE FROM cash_register_sessions WHERE shop_id = {$shop}", "DELETE FROM employee_operation_requests WHERE account_id IN ({$accounts})",
                  "DELETE FROM activity_log WHERE shop_id = {$shop} OR account_id IN ({$accounts})", "DELETE FROM customer_display_sessions WHERE shop_id = {$shop}",
                  "DELETE FROM items WHERE shop_id = {$shop}", "DELETE FROM invoice_counters WHERE shop_id = {$shop}",
                  "DELETE FROM login_attempts WHERE email LIKE '%-regfx-{$fx['suffix']}@musagh-test.invalid'",
                  "DELETE FROM accounts WHERE shop_id = {$shop}", "DELETE FROM branches WHERE shop_id = {$shop}",
                  "DELETE FROM shop_settings WHERE shop_id = {$shop}", "DELETE FROM shops WHERE id = {$shop}"] as $sql) {
            try {
                $db->exec($sql);
            } catch (PDOException $error) {
                if ($error->getCode() !== '42P01' && $error->getCode() !== '42703') {   // a table / column this database does not have
                    throw $error;
                }
            }
        }
    }
    $db->exec("DELETE FROM gold_rates WHERE id = " . (int) $fx['rate_id'] . " AND source = 'test-register-fx'");
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    $db = get_database_connection();
    [$mode, $file] = [$argv[1] ?? '', $argv[2] ?? ''];
    if ($mode === 'create' && $file !== '') {
        file_put_contents($file, json_encode(register_fixture_create($db, (int) ($argv[3] ?? 8)), JSON_UNESCAPED_UNICODE));
        echo "fixture created\n";
    } elseif ($mode === 'clean' && is_file($file)) {
        register_fixture_clean($db, json_decode((string) file_get_contents($file), true));
        unlink($file);
        echo "fixture removed\n";
    } else {
        fwrite(STDERR, "usage: create <out.json> [items] | clean <in.json>\n");
        exit(1);
    }
}
