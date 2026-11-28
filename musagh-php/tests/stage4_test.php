<?php
/*
 * Stage 4 tests: pricing settings, the live gold rate, and inventory
 * (quick entry, import, registration, listing, item page, labels, photos),
 * shop item types, filters without reloading, editing items and the purchase cost warning.
 *
 * 1. Start the app:  musagh-php\scripts\start-app.cmd
 * 2. Run:            C:\xampp\php\php.exe musagh-php/tests/stage4_test.php
 *
 * The gold rate test talks to the real provider set in config.local.php (goldapi.dev or gold-api.com). Everything the test creates
 * (emails @musagh-test.invalid, CR numbers TEST-...) is deleted at the end; gold rates are real
 * data and are kept.
 */

require_once __DIR__ . '/test_helpers.php';
require_once __DIR__ . '/../src/database.php';
require_once __DIR__ . '/../src/gold_rates.php';
require_once __DIR__ . '/../src/item_photos.php';
require_once __DIR__ . '/../src/inventory.php';

$suffix = bin2hex(random_bytes(4));

/** Existing registration cases submit a fresh intent, as the review form now does. */
function post_stage4_registration(array &$browser, array $body): array
{
    $body['idempotency_key'] = bin2hex(random_bytes(16));
    return post_api($browser, '/api/inventory/register-items.php', $body);
}

/* ---------- Test data ---------- */

function insert_row(PDO $database, string $sql, array $params): int
{
    $statement = $database->prepare($sql . ' RETURNING id');
    $statement->execute($params);
    return (int) $statement->fetchColumn();
}

function create_shop_with_people(PDO $database, string $label, string $suffix): array
{
    $shop = ['password' => random_password()];
    $shop['id'] = insert_row($database, "INSERT INTO shops (name_ar, name_en, cr_number, status) VALUES (:name, :name, :cr, 'active')",
        ['name' => 'محل ' . $label, 'cr' => 'TEST-' . $label . '-' . $suffix]);
    $database->prepare('INSERT INTO shop_settings (shop_id) VALUES (:id)')->execute(['id' => $shop['id']]);
    $shop['branch_a'] = insert_row($database, "INSERT INTO branches (shop_id, name_ar, name_en) VALUES (:shop, 'فرع أ', 'Branch A')", ['shop' => $shop['id']]);
    $shop['branch_b'] = insert_row($database, "INSERT INTO branches (shop_id, name_ar, name_en) VALUES (:shop, 'فرع ب', 'Branch B')", ['shop' => $shop['id']]);

    $hash = password_hash($shop['password'], PASSWORD_DEFAULT);
    $people = [
        'manager'    => ['manager', null, false, false],
        'seller'     => ['branch', $shop['branch_a'], true, true],     // may register items and sell
        'view_only'  => ['branch', $shop['branch_b'], false, true],    // may sell, not register items
    ];
    foreach ($people as $key => [$role, $branch_id, $can_register, $can_sell]) {
        $shop['emails'][$key] = $key . '-' . $label . '-' . $suffix . TEST_EMAIL_DOMAIN;
        insert_row($database,
            "INSERT INTO accounts (role, shop_id, branch_id, display_name_ar, display_name_en, email, password_hash, status,
                                   can_register_inventory, can_sell)
             VALUES (:role, :shop, :branch, :name, :name, :email, :hash, 'active', :register, :sell)",
            ['role' => $role, 'shop' => $shop['id'], 'branch' => $branch_id, 'name' => $key, 'email' => $shop['emails'][$key],
             'hash' => $hash, 'register' => $can_register ? 't' : 'f', 'sell' => $can_sell ? 't' : 'f']);
    }
    return $shop;
}

function delete_test_data(PDO $database, string $suffix): void
{
    $shop_ids = $database->query("SELECT id FROM shops WHERE cr_number LIKE 'TEST-%-{$suffix}'")->fetchAll(PDO::FETCH_COLUMN);
    if ($shop_ids === []) {
        return;
    }
    $shops = implode(',', array_map('intval', $shop_ids));
    foreach ($database->query("SELECT photo_path FROM items WHERE shop_id IN ({$shops}) AND photo_path IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $photo) {
        delete_item_photo_file($photo);
    }
    $database->exec("DELETE FROM activity_log WHERE shop_id IN ({$shops})");
    $database->exec("DELETE FROM items WHERE shop_id IN ({$shops})");
    $database->exec("DELETE FROM item_types WHERE shop_id IN ({$shops})");
    $database->exec("DELETE FROM inventory_registration_requests WHERE shop_id IN ({$shops})");
    $database->exec("DELETE FROM accounts WHERE shop_id IN ({$shops})");
    $database->exec("DELETE FROM branches WHERE shop_id IN ({$shops})");
    $database->exec("DELETE FROM shop_settings WHERE shop_id IN ({$shops})");
    $database->exec("DELETE FROM shops WHERE id IN ({$shops})");
    $database->prepare('DELETE FROM login_attempts WHERE email LIKE :pattern')->execute(['pattern' => '%' . TEST_EMAIL_DOMAIN]);
}

function count_items(PDO $database, int $shop_id, string $extra = '', array $params = []): int
{
    $statement = $database->prepare("SELECT COUNT(*) FROM items WHERE shop_id = :shop {$extra}");
    $statement->execute(['shop' => $shop_id] + $params);
    return (int) $statement->fetchColumn();
}

function signed_in(array $shop, string $who): array
{
    $browser = new_browser();
    log_in($browser, $shop['emails'][$who], $shop['password']);
    return $browser;
}

function item_row(array $values = []): array
{
    return $values + ['type' => 'ring', 'karat' => '21', 'weight_g' => '4.250', 'cost_bhd' => '150', 'description_ar' => 'خاتم', 'description_en' => 'Ring'];
}

/* ---------- Tests ---------- */

function test_pricing_settings(PDO $database, array $shop): void
{
    echo "\nPricing settings (FR07)\n";
    $seller = signed_in($shop, 'seller');
    check('a branch account cannot open Settings (403)', http_request($seller, 'GET', '/settings.php', null, false)['status'] === 403);
    check('a branch account cannot save pricing settings (403)', post_api($seller, '/api/settings/save-pricing.php', [])['status'] === 403);

    $manager = signed_in($shop, 'manager');
    $page = http_request($manager, 'GET', '/settings.php', null, false);
    check('manager opens Settings with the gold rate panel', $page['status'] === 200 && str_contains($page['body'], 'id="gold-rate-panel"'));

    $response = post_api($manager, '/api/settings/save-pricing.php', [
        'making_basis' => 'by_magic', 'making_value' => '1', 'fees_default' => '1.2345', 'tax_enabled' => true,
        'tax_rate_percent' => 'abc', 'tax_base' => 'value_add', 'rate_max_age_hours' => '0',
    ]);
    $fields = $response['json']['fields'] ?? [];
    check('wrong values are rejected field by field', $response['status'] === 422
        && ($fields['making_basis'] ?? '') === 'invalid_choice' && ($fields['fees_default'] ?? '') === 'invalid_amount'
        && ($fields['tax_rate_percent'] ?? '') === 'invalid_percent' && ($fields['rate_max_age_hours'] ?? '') === 'out_of_range');

    $response = post_api($manager, '/api/settings/save-pricing.php', [
        'making_basis' => 'per_gram', 'making_value' => '2.5', 'fees_default' => '1', 'tax_enabled' => true,
        'tax_rate_percent' => '10', 'tax_base' => 'value_add', 'rate_max_age_hours' => '24',
    ]);
    $statement = $database->prepare('SELECT * FROM shop_settings WHERE shop_id = :id');
    $statement->execute(['id' => $shop['id']]);
    $saved = $statement->fetch();
    check('settings are saved in whole units (2.5 BHD/g = 2500 fils, 10% = 1000 bp)', $response['status'] === 200
        && (int) $saved['making_value'] === 2500 && (int) $saved['fees_default_fils'] === 1000
        && (int) $saved['tax_rate_bp'] === 1000 && $saved['tax_enabled'] === true);

    $response = post_api($manager, '/api/settings/save-pricing.php', [
        'making_basis' => 'percent_gold', 'making_value' => '12', 'fees_default' => '1', 'tax_enabled' => true,
        'tax_rate_percent' => '10', 'tax_base' => 'value_add', 'rate_max_age_hours' => '24',
    ]);
    $statement->execute(['id' => $shop['id']]);
    check('a percentage basis stores basis points (12% = 1200)', (int) $statement->fetch()['making_value'] === 1200);

    // Back to per gram for the inventory tests
    post_api($manager, '/api/settings/save-pricing.php', [
        'making_basis' => 'per_gram', 'making_value' => '2.5', 'fees_default' => '1', 'tax_enabled' => true,
        'tax_rate_percent' => '10', 'tax_base' => 'value_add', 'rate_max_age_hours' => '24',
    ]);
    $statement = $database->prepare("SELECT COUNT(*) FROM activity_log WHERE shop_id = :id AND action = 'settings_changed'");
    $statement->execute(['id' => $shop['id']]);
    check('each settings change is recorded in the activity log', (int) $statement->fetchColumn() === 3);
}

function test_gold_rate(PDO $database, array $shop): void
{
    echo "\nLive gold rate (FR17, DR02)\n";
    $visitor = new_browser();
    check('visitors cannot read the rate (401)', http_request($visitor, 'GET', '/api/gold-rate.php', null, false)['status'] === 401);

    $seller = signed_in($shop, 'seller');
    $response = http_request($seller, 'GET', '/api/gold-rate.php', null, false);
    $data = $response['json'] ?? [];
    check('signed-in staff get the rate with a clear status', $response['status'] === 200 && in_array($data['status'] ?? '', ['fresh', 'stale', 'unavailable'], true));

    $wrong_token = $seller;
    $wrong_token['csrf'] = 'wrong';
    check('"Refresh rate" without a valid CSRF token is refused (403)', post_api($wrong_token, '/api/gold-rate.php', [])['status'] === 403);

    if (($data['rate'] ?? null) === null) {
        check('provider reachable (needed for the remaining rate checks)', false);
        return;
    }
    $rate = $data['rate'];
    $latest = get_latest_gold_rate();
    check('the shown 24K price is the latest saved real rate', $rate['fils_per_gram']['24'] === (int) $latest['price_per_unit_fils']);
    if ($latest['source'] === 'goldapi.dev') {
        // goldapi.dev converts to BHD itself; Musagh checks it against USD x the official peg before saving
        check('the saved BHD price matches the provider\'s USD price x 0.376 (nothing invented)',
            check_bhd_conversion((int) $latest['price_per_unit_fils'], (float) $latest['spot_usd_per_ounce'], '0.376') === null);
        check('the provider\'s conversion rate is the official 0.376 peg (within 0.5%)', abs((float) $latest['usd_to_bhd'] - 0.376) < 0.376 * 0.005);
    } else {
        check('the saved price equals the provider\'s USD price converted at the peg (nothing invented)',
            (int) $latest['price_per_unit_fils'] === convert_usd_per_ounce_to_fils_per_gram((float) $latest['spot_usd_per_ounce'], (string) $latest['usd_to_bhd']));
        check('the conversion rate used is the official 0.376 peg', abs((float) $latest['usd_to_bhd'] - 0.376) < 1e-9);
    }
    check('22K, 21K and 18K are derived from 24K (rate x karat / 24)',
        $rate['fils_per_gram']['22'] === round_div($rate['fils_per_gram']['24'] * 22, 24)
        && $rate['fils_per_gram']['21'] === round_div($rate['fils_per_gram']['24'] * 21, 24)
        && $rate['fils_per_gram']['18'] === round_div($rate['fils_per_gram']['24'] * 18, 24));
    check('source and both update times are given', in_array($rate['source'], ['gold-api.com', 'goldapi.dev'], true) && $rate['provider_updated_at'] !== null && $rate['fetched_at'] !== null);
    $api_key = get_gold_price_settings()['api_key'];
    check('the API key / provider URL are never sent to the browser', !str_contains($response['body'], 'api_key') && !str_contains($response['body'], 'api.gold-api.com')
        && !str_contains($response['body'], 'goldapi.dev/api') && ($api_key === '' || !str_contains($response['body'], $api_key)));
    check('all 5 display karats are given (24K, 22K, 21K, 18K, 14K)', ($data['karats'] ?? null) === [24, 22, 21, 18, 14]
        && array_keys($rate['display_fils_per_gram'] ?? []) === [24, 22, 21, 18, 14]);
    check('the item karats used for calculations are unchanged (24K, 22K, 21K, 18K)', array_keys($rate['fils_per_gram']) === [24, 22, 21, 18]);
    check('the 24K price is plausible (20 to 200 BHD per gram)', $rate['fils_per_gram']['24'] > 20000 && $rate['fils_per_gram']['24'] < 200000);
}

function test_gold_prices_page(PDO $database, array $shop): void
{
    echo "\nGold Prices page\n";
    $visitor = new_browser();
    $response = http_request($visitor, 'GET', '/gold-prices.php', null, false);
    check('visitors are sent to sign in', $response['status'] === 302 && $response['location'] === '/index.php');
    check('platform administrators have no Gold Prices page', !account_can(['role' => 'admin', 'status' => 'active'], 'view_gold_prices'));

    $api_key = get_gold_price_settings()['api_key'];
    foreach (['manager' => 'the shop manager', 'seller' => 'a branch account that sells', 'view_only' => 'a branch account that cannot register items'] as $who => $label) {
        $browser = signed_in($shop, $who);
        $page = http_request($browser, 'GET', '/gold-prices.php', null, false);
        check("{$label} opens Gold Prices from the menu", $page['status'] === 200 && str_contains($page['body'], 'href="/gold-prices.php"')
            && str_contains($page['body'], 'id="gold-rate-panel"'));
        if ($who === 'manager') {
            $manager_page = $page['body'];
        }
    }
    check('the page checks for a new price every 60 seconds', str_contains($manager_page, 'data-auto-check-seconds="60"'));
    check('the page says the prices are the raw gold value only', str_contains($manager_page, 'Raw gold value only') || str_contains($manager_page, 'قيمة الذهب الخام فقط'));
    check('the page never contains the API key or the provider\'s API address', !str_contains($manager_page, 'goldapi.dev/api')
        && !str_contains($manager_page, 'X-API-Key') && ($api_key === '' || !str_contains($manager_page, $api_key)));
    // The calculator form only (the price chart may list 14K, which is shown but not used for item pricing)
    preg_match('/<form[^>]*id="gold-calc-form".*?<\/form>/s', $manager_page, $calculator);
    check('the calculator offers the item karats only (no 14K)', ($calculator[0] ?? '') !== '' && !str_contains($calculator[0], '<option value="14"'));

    $manager = signed_in($shop, 'manager');
    $page = http_request($manager, 'GET', '/gold-prices.php?weight=abc&karat=21', null, false)['body'];
    check('an invalid weight shows an error and no price', str_contains($page, 'class="field-error"') && !str_contains($page, 'id="gold-estimate"'));

    $page = http_request($manager, 'GET', '/gold-prices.php?weight=10&karat=21', null, false)['body'];
    $rate = get_latest_gold_rate();
    if (get_gold_rate_status($rate, 24) === 'fresh') {
        $settings = get_shop_settings((int) $shop['id']);
        $karat_rate = karat_rate_from_24k((int) $rate['price_per_unit_fils'], 21);
        $line = price_item_line(['weight_mg' => 10000, 'making_basis' => $settings['making_basis'],
            'making_value' => (int) $settings['making_value'], 'fees_fils' => (int) $settings['fees_default_fils']], $karat_rate);
        $totals = price_quote([$line], 0, get_tax_rule($settings))['totals'];
        check('calculator: 10 g of 21K uses 24K x 21 / 24 and the existing pricing (raw gold, making, fees, VAT on separate lines)',
            str_contains($page, 'id="gold-estimate"') && str_contains($page, format_fils_as_bhd($karat_rate))
            && str_contains($page, format_fils_as_bhd($totals['gold_fils'])) && str_contains($page, format_fils_as_bhd($totals['making_fils']))
            && str_contains($page, format_fils_as_bhd($totals['vat_fils'])) && str_contains($page, format_fils_as_bhd($totals['total_fils'])));
    } else {
        check('calculator: without a fresh real rate no price is calculated', !str_contains($page, 'id="gold-estimate"'));
    }

    check('items can still only be 24K, 22K, 21K or 18K', KARATS === [24, 22, 21, 18]);
    $seller = signed_in($shop, 'seller');
    $before = count_items($database, $shop['id']);
    $response = post_stage4_registration($seller, ['rows' => [item_row(['karat' => '14'])]]);
    check('registering a 14K item is refused', $response['status'] !== 200 && count_items($database, $shop['id']) === $before);
}

function test_registration(PDO $database, array &$shop, array $other): void
{
    echo "\nQuick entry and registration (FR10, FR11)\n";
    $view_only = signed_in($shop, 'view_only');
    check('a branch without the inventory permission can still view inventory', http_request($view_only, 'GET', '/inventory.php', null, false)['status'] === 200);
    check('... but cannot open Quick entry (403)', http_request($view_only, 'GET', '/inventory-new.php', null, false)['status'] === 403);
    check('... or register items through the API (403)', post_stage4_registration($view_only, ['rows' => [item_row()]])['status'] === 403);

    $seller = signed_in($shop, 'seller');
    $page = http_request($seller, 'GET', '/inventory-new.php', null, false);
    check('Quick entry shows the branch the items go to', $page['status'] === 200 && str_contains($page['body'], 'فرع أ'));

    $response = post_api($seller, '/api/inventory/check-items.php', ['rows' => [item_row(), item_row(['weight_g' => '', 'karat' => '23'])]]);
    $errors = $response['json']['row_errors'] ?? [];
    check('checking reports the exact row and fields with errors', $response['status'] === 200
        && !isset($errors['0']) && ($errors['1']['weight_g'] ?? '') === 'required' && ($errors['1']['karat'] ?? '') === 'invalid_choice');
    check('checking saves nothing', count_items($database, $shop['id']) === 0);

    $response = post_stage4_registration($seller, ['rows' => [item_row(), item_row(['cost_bhd' => 'free'])]]);
    check('one bad row means nothing is saved (all or nothing)', $response['status'] === 422 && count_items($database, $shop['id']) === 0);

    $response = post_stage4_registration($seller, ['rows' => [
        item_row(['description_ar' => '<img src=x onerror=alert(1)>']),
        item_row(['type' => 'bracelet', 'karat' => '22', 'weight_g' => '12.8', 'cost_bhd' => '520.5', 'making_basis' => 'per_item', 'making_value' => '15']),
        item_row(['type' => 'necklace', 'karat' => '18', 'weight_g' => '8.1', 'cost_bhd' => '260', 'fees_bhd' => '0']),
    ]]);
    $saved = $response['json']['items'] ?? [];
    check('three valid items are saved', $response['status'] === 200 && count($saved) === 3);
    check('each item gets its own code MS-#####', count(array_unique(array_column($saved, 'code'))) === 3
        && preg_match('/^MS-\d{5,}$/', $saved[0]['code'] ?? '') === 1);
    check('items are registered in the seller\'s branch as "available"',
        count_items($database, $shop['id'], "AND branch_id = :branch AND status = 'available'", ['branch' => $shop['branch_a']]) === 3);
    check('empty making / fees took the shop defaults (2.500 BHD/g, 1.000 BHD)',
        count_items($database, $shop['id'], "AND code = :code AND making_basis = 'per_gram' AND making_value = 2500 AND fees_fils = 1000", ['code' => $saved[0]['code']]) === 1);
    check('row values override the defaults (15 BHD per item; fees 0)',
        count_items($database, $shop['id'], "AND code = :code AND making_basis = 'per_item' AND making_value = 15000", ['code' => $saved[1]['code']]) === 1
        && count_items($database, $shop['id'], "AND code = :code AND fees_fils = 0", ['code' => $saved[2]['code']]) === 1);
    $shop['items'] = $saved;

    $manager = signed_in($shop, 'manager');
    post_api($manager, '/api/set-active-branch.php', ['branch_id' => $shop['branch_b']]);
    $response = post_stage4_registration($manager, ['rows' => [item_row(['weight_g' => '3'])]]);
    $shop['branch_b_item'] = $response['json']['items'][0] ?? ['id' => 0, 'code' => ''];
    check('a manager registers into the branch chosen in the top bar',
        count_items($database, $shop['id'], 'AND branch_id = :branch', ['branch' => $shop['branch_b']]) === 1);

    $statement = $database->prepare("SELECT COUNT(*) FROM activity_log WHERE shop_id = :id AND action = 'item_registered'");
    $statement->execute(['id' => $shop['id']]);
    check('every registered item is in the activity log', (int) $statement->fetchColumn() === 4);
}

function test_import(PDO $database, array $shop): void
{
    echo "\nImport from CSV and Excel (FR09)\n";
    $seller = signed_in($shop, 'seller');
    $before = count_items($database, $shop['id']);

    $csv = tempnam(sys_get_temp_dir(), 'musagh-import-');
    file_put_contents($csv, "type,karat,weight_g,cost_bhd,description_ar\nring,21,4.250,150,خاتم\nwatch,21,,10,ساعة\n");
    $response = upload_file($seller, '/api/inventory/read-import-file.php', [], 'file', $csv, 'items.csv', 'text/csv');
    check('a CSV file is read into rows for review', $response['status'] === 200 && count($response['json']['rows'] ?? []) === 2);
    check('the bad row is reported before saving', isset($response['json']['row_errors']['1']['type'], $response['json']['row_errors']['1']['weight_g']));
    check('reading a file saves nothing', count_items($database, $shop['id']) === $before);

    $response = upload_file($seller, '/api/inventory/read-import-file.php', [], 'file', $csv, 'items.txt', 'text/plain');
    check('other file types are refused', ($response['json']['error'] ?? '') === 'FILE_TYPE');
    unlink($csv);

    $view_only = signed_in($shop, 'view_only');
    $csv = tempnam(sys_get_temp_dir(), 'musagh-import-');
    file_put_contents($csv, "type,karat,weight_g,cost_bhd\nring,21,1,1\n");
    check('accounts without the inventory permission cannot import (403)',
        upload_file($view_only, '/api/inventory/read-import-file.php', [], 'file', $csv, 'items.csv', 'text/csv')['status'] === 403);
    unlink($csv);
}

function test_listing_and_privacy(PDO $database, array $shop, array $other): void
{
    echo "\nListing, filters and who sees what\n";
    $seller = signed_in($shop, 'seller');
    $page = http_request($seller, 'GET', '/inventory.php', null, false);
    check('the branch sees its own three items', substr_count($page['body'], 'class="item-checkbox"') === 3);
    check("the branch does not see the other branch's item", !str_contains($page['body'], $shop['branch_b_item']['code']));
    check('cost prices are hidden from branch accounts', !str_contains($page['body'], '520.500'));
    check('descriptions are shown as text, never run as HTML (XSS)', !str_contains($page['body'], '<img src=x') && str_contains($page['body'], '&lt;img src=x'));

    $manager = signed_in($shop, 'manager');
    $page = http_request($manager, 'GET', '/inventory.php', null, false);
    check('the manager sees all four items of the shop with costs', substr_count($page['body'], 'class="item-checkbox"') === 4 && str_contains($page['body'], '520.500'));

    $page = http_request($manager, 'GET', '/inventory.php?karat=22', null, false);
    check('filtering by karat 22 shows only the bracelet', substr_count($page['body'], 'class="item-checkbox"') === 1);
    $page = http_request($manager, 'GET', '/inventory.php?q=' . urlencode($shop['items'][2]['code']), null, false);
    check('searching by code finds that item', substr_count($page['body'], 'class="item-checkbox"') === 1);
    // A foreign ?branch= is ignored (src/branch_scope.php): the page stays on the saved choice, every branch of THIS shop
    $page = http_request($manager, 'GET', '/inventory.php?branch=' . $other['branch_a'], null, false);
    check("another shop's branch in ?branch= is ignored: only this shop's four items are listed", substr_count($page['body'], 'class="item-checkbox"') === 4
        && str_contains($page['body'], $shop['branch_b_item']['code']) && !str_contains($page['body'], 'value="' . $other['branch_a'] . '"'));

    $first_id = $shop['items'][0]['id'];
    check('the branch opens its own item page', http_request($seller, 'GET', '/item.php?id=' . $first_id, null, false)['status'] === 200);
    check("the branch cannot open the other branch's item (404)", http_request($seller, 'GET', '/item.php?id=' . $shop['branch_b_item']['id'], null, false)['status'] === 404);
    $other_manager = signed_in($other, 'manager');
    check("another shop's manager cannot open the item (404)", http_request($other_manager, 'GET', '/item.php?id=' . $first_id, null, false)['status'] === 404);

    $page = http_request($seller, 'GET', '/item.php?id=' . $first_id, null, false)['body'];
    $rate = get_latest_gold_rate();
    if (get_gold_rate_status($rate, 24) === 'fresh') {
        check('with a fresh real rate the item page shows the price breakdown and its source',
            str_contains($page, 'class="price-breakdown"') && str_contains($page, format_fils_as_bhd((int) $rate['price_per_unit_fils'])) && str_contains($page, $rate['source']));
    } else {
        check('without a fresh real rate the item page shows no price', !str_contains($page, 'class="price-breakdown"'));
    }
    check('the item page shows the Code 128 barcode', str_contains($page, 'class="barcode"'));

    $labels = http_request($seller, 'GET', '/labels.php?ids=' . $first_id . ',' . $shop['branch_b_item']['id'], null, false)['body'];
    check('labels are printed only for items the account may see', str_contains($labels, $shop['items'][0]['code']) && !str_contains($labels, $shop['branch_b_item']['code']));
    check('each label has a barcode', substr_count($labels, 'class="barcode"') === 1);
}

function test_photos(PDO $database, array $shop, array $other): void
{
    echo "\nItem photos\n";
    $seller = signed_in($shop, 'seller');
    $item_id = $shop['items'][0]['id'];

    $png = tempnam(sys_get_temp_dir(), 'musagh-photo-');
    file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
    $response = upload_file($seller, '/api/inventory/upload-photo.php', ['item_id' => (string) $item_id], 'photo', $png, 'ring.png', 'image/png');
    check('a PNG photo is uploaded', $response['status'] === 200);

    $photo = http_get_with_type($seller, '/photo.php?item=' . $item_id);
    check('the branch sees the photo as an image', $photo['status'] === 200 && str_starts_with($photo['type'], 'image/png'));
    $other_manager = signed_in($other, 'manager');
    check("another shop cannot load the photo (404)", http_get_with_type($other_manager, '/photo.php?item=' . $item_id)['status'] === 404);
    $visitor = new_browser();
    // Like every signed-in page, a visitor is sent to the sign-in page; the photo itself is never sent
    $visitor_photo = http_get_with_type($visitor, '/photo.php?item=' . $item_id);
    check('visitors cannot load the photo (sent to sign-in, no image)', $visitor_photo['status'] === 302
        && str_ends_with((string) parse_url($visitor_photo['location'], PHP_URL_PATH), '/index.php')
        && !str_starts_with($visitor_photo['type'], 'image/') && !str_contains($visitor_photo['body'], "PNG"));
    check('photos are stored outside the public folder', !is_dir(__DIR__ . '/../public/uploads')
        && count_items($database, $shop['id'], 'AND id = :id AND photo_path IS NOT NULL', ['id' => $item_id]) === 1);

    $fake = tempnam(sys_get_temp_dir(), 'musagh-fake-');
    file_put_contents($fake, '<?php echo "not an image"; ?>');
    $response = upload_file($seller, '/api/inventory/upload-photo.php', ['item_id' => (string) $item_id], 'photo', $fake, 'evil.png', 'image/png');
    check('a script renamed to .png is refused (checked by content)', ($response['json']['error'] ?? '') === 'FILE_TYPE');

    $response = upload_file($seller, '/api/inventory/upload-photo.php', ['item_id' => (string) $shop['branch_b_item']['id']], 'photo', $png, 'x.png', 'image/png');
    check("a photo cannot be set on the other branch's item (404)", $response['status'] === 404);
    unlink($png);
    unlink($fake);
}

function test_item_types(PDO $database, array &$shop, array $other): void
{
    echo "\nShop item types (added by the user)\n";
    $view_only = signed_in($shop, 'view_only');
    check('an account without the inventory permission cannot add types (403)',
        post_api($view_only, '/api/inventory/add-item-type.php', ['name_ar' => 'خلخال', 'name_en' => 'Anklet'])['status'] === 403);

    $seller = signed_in($shop, 'seller');
    $response = post_api($seller, '/api/inventory/add-item-type.php', ['name_ar' => 'خلخال', 'name_en' => 'Anklet']);
    $type = $response['json']['type'] ?? ['key' => ''];
    check('a branch with the inventory permission adds "خلخال / Anklet"', $response['status'] === 200 && preg_match('/^custom_\d+$/', $type['key']) === 1);
    $shop['custom_type'] = $type['key'];

    $response = post_api($seller, '/api/inventory/add-item-type.php', ['name_ar' => 'خلخـال', 'name_en' => '  ANKLET ']);
    check('the same type with other spelling / case is refused as a duplicate',
        $response['status'] === 422 && ($response['json']['fields']['name_ar'] ?? '') === 'duplicate' && ($response['json']['fields']['name_en'] ?? '') === 'duplicate');
    $response = post_api($seller, '/api/inventory/add-item-type.php', ['name_ar' => 'خاتم', 'name_en' => 'Rings']);
    check('built-in type names (and their aliases) cannot be added again', $response['status'] === 422
        && ($response['json']['fields']['name_ar'] ?? '') === 'duplicate' && ($response['json']['fields']['name_en'] ?? '') === 'duplicate');
    $response = post_api($seller, '/api/inventory/add-item-type.php', ['name_ar' => '', 'name_en' => 'Gold bag']);
    check('both the Arabic and English names are required', $response['status'] === 422 && ($response['json']['fields']['name_ar'] ?? '') === 'required');

    $manager = signed_in($shop, 'manager');
    post_api($manager, '/api/set-active-branch.php', ['branch_id' => $shop['branch_b']]);
    $page = http_request($manager, 'GET', '/inventory-new.php', null, false)['body'];
    check("the type is shared by all branches (shown in the other branch's Quick entry)", str_contains($page, 'value="' . $type['key'] . '"') && str_contains($page, 'Anklet'));
    $page = http_request($manager, 'GET', '/inventory.php', null, false)['body'];
    check('the type appears in the inventory type filter', str_contains($page, 'value="' . $type['key'] . '"'));

    $response = post_stage4_registration($seller, ['rows' => [
        item_row(['type' => $type['key']]), item_row(['type' => 'anklet']), item_row(['type' => 'خلخال']),
    ]]);
    check('items can be saved with the new type (by key, English or Arabic name)', $response['status'] === 200
        && count_items($database, $shop['id'], 'AND item_type = :type', ['type' => $type['key']]) === 3);
    $shop['anklet_items'] = $response['json']['items'] ?? [];

    $other_seller = signed_in($other, 'seller');
    $response = post_api($other_seller, '/api/inventory/check-items.php', ['rows' => [item_row(['type' => $type['key']]), item_row(['type' => 'Anklet'])]]);
    check("another shop cannot use this shop's type", ($response['json']['row_errors']['0']['type'] ?? '') === 'invalid_choice'
        && ($response['json']['row_errors']['1']['type'] ?? '') === 'invalid_choice');
    $page = http_request($other_seller, 'GET', '/inventory-new.php', null, false)['body'];
    check("another shop does not see this shop's type", !str_contains($page, 'Anklet'));

    $page = http_request($seller, 'GET', '/item.php?id=' . ($shop['anklet_items'][0]['id'] ?? 0), null, false)['body'];
    check('item details show the type name', str_contains($page, 'خلخال'));

    $statement = $database->prepare("SELECT COUNT(*) FROM activity_log WHERE shop_id = :id AND action = 'item_type_created'");
    $statement->execute(['id' => $shop['id']]);
    check('adding a type is recorded in the activity log', (int) $statement->fetchColumn() === 1);
}

function test_import_type_names(PDO $database, array $shop): void
{
    echo "\nImport: type names in Arabic and English (CSV saved by Excel)\n";
    $seller = signed_in($shop, 'seller');
    $csv = tempnam(sys_get_temp_dir(), 'musagh-import-');
    // Excel "CSV UTF-8": starts with the BOM mark, and the first title is in quotes
    file_put_contents($csv, "\xEF\xBB\xBF\"type\",\"karat\",\"weight_g\",\"cost_bhd\"\n"
        . "ring,21,4,150\nBracelet,21,4,150\n necklace ,21,4,150\nEarrings,21,4,150\nخاتم,21,4,150\nإسوارة,21,4,150\nعقد,21,4,150\nحلق,21,4,150\nAnklet,21,4,150\n");
    $response = upload_file($seller, '/api/inventory/read-import-file.php', [], 'file', $csv, 'items.csv', 'text/csv');
    $types = array_column($response['json']['rows'] ?? [], 'type');
    check('the Type column is read even after the BOM mark and quotes', count($types) === 9 && !in_array('', $types, true));
    check('Arabic and English names become the dropdown values', array_slice($types, 0, 8) === ['ring', 'bracelet', 'necklace', 'earrings', 'ring', 'bracelet', 'necklace', 'earrings']);
    check("the shop's own type is recognised by name", ($types[8] ?? '') === $shop['custom_type']);
    check('no row has a type error', (array) ($response['json']['row_errors'] ?? ['x']) === []);

    file_put_contents($csv, "Item Type;Karat;Weight;Purchase cost\nwatch;21;4;150\n");
    $response = upload_file($seller, '/api/inventory/read-import-file.php', [], 'file', $csv, 'items.csv', 'text/csv');
    check('other column titles (Item Type, Purchase cost, ";" separator) are accepted',
        ($response['json']['rows'][0]['cost_bhd'] ?? '') === '150' && ($response['json']['rows'][0]['type'] ?? '') === 'watch');
    check('an unknown type is kept as written and reported', ($response['json']['row_errors']['0']['type'] ?? '') === 'invalid_choice');
    unlink($csv);
}

function test_live_filters(PDO $database, array $shop, array $other): void
{
    echo "\nFilters without reloading the page\n";
    $manager = signed_in($shop, 'manager');
    $response = http_request($manager, 'GET', '/inventory.php?partial=1&type=' . $shop['custom_type'], null, false);
    check('partial=1 returns only the results (no page layout)', $response['status'] === 200 && !str_contains($response['body'], '<html') && str_contains($response['body'], 'id="inventory-total"'));
    check('filtering by the new type shows its 3 items and the count', substr_count($response['body'], 'class="item-checkbox"') === 3
        && str_contains($response['body'], 'id="inventory-total">3<'));
    $code = $shop['anklet_items'][1]['code'] ?? 'none';
    $response = http_request($manager, 'GET', '/inventory.php?partial=1&q=' . urlencode($code), null, false);
    check('searching a scanned code finds exactly that item', substr_count($response['body'], 'class="item-checkbox"') === 1 && str_contains($response['body'], $code));
    $seller = signed_in($shop, 'seller');
    $response = http_request($seller, 'GET', '/inventory.php?partial=1&q=' . urlencode($shop['branch_b_item']['code']), null, false);
    check("a branch still cannot find the other branch's item", substr_count($response['body'], 'class="item-checkbox"') === 0);
    $other_manager = signed_in($other, 'manager');
    $response = http_request($other_manager, 'GET', '/inventory.php?partial=1&type=' . $shop['custom_type'], null, false);
    check("another shop's filter ignores this shop's type and shows none of its items", !str_contains($response['body'], $code));
    $visitor = new_browser();
    check('visitors are sent to the sign-in page', http_request($visitor, 'GET', '/inventory.php?partial=1', null, false)['status'] === 302);
}

function test_editing(PDO $database, array $shop, array $other): void
{
    echo "\nEditing saved items\n";
    $item = $shop['items'][1];   // The bracelet in branch A: 22K, 12.800 g, cost 520.500
    $read = function (int $item_id) use ($database): array {
        $statement = $database->prepare('SELECT * FROM items WHERE id = :id');
        $statement->execute(['id' => $item_id]);
        return $statement->fetch();
    };
    $edit = function (array $browser, int $item_id, array $changes, bool $confirm = false) use ($read): array {
        return post_api($browser, '/api/inventory/update-item.php',
            ['item_id' => $item_id, 'values' => $changes + item_to_form_values($read($item_id)), 'confirm_cost_warnings' => $confirm]);
    };

    $view_only = signed_in($shop, 'view_only');
    check('an account without the inventory permission cannot edit (403)', $edit($view_only, $item['id'], ['weight_g' => '13'])['status'] === 403);
    check('... or open the edit page (403)', http_request($view_only, 'GET', '/item-edit.php?id=' . $item['id'], null, false)['status'] === 403);

    $seller = signed_in($shop, 'seller');
    $page = http_request($seller, 'GET', '/item-edit.php?id=' . $item['id'], null, false);
    check('the edit page opens with the current values', $page['status'] === 200 && str_contains($page['body'], 'value="12.800"'));
    check('a branch account does not see the cost on the edit page', !str_contains($page['body'], '520.500'));
    check('the item page has an Edit button', str_contains(http_request($seller, 'GET', '/item.php?id=' . $item['id'], null, false)['body'], '/item-edit.php?id=' . $item['id']));

    $response = $edit($seller, $item['id'], ['weight_g' => '0']);
    check('weight 0 is rejected when editing', $response['status'] === 422 && ($response['json']['fields']['weight_g'] ?? '') === 'invalid_weight');
    $response = $edit($seller, $item['id'], ['karat' => '23', 'type' => 'watch']);
    check('wrong karat and unknown type are rejected', $response['status'] === 422
        && ($response['json']['fields']['karat'] ?? '') === 'invalid_choice' && ($response['json']['fields']['type'] ?? '') === 'invalid_choice');

    $response = $edit($seller, $item['id'], ['weight_g' => '13.1', 'type' => $shop['custom_type'], 'cost_bhd' => '1']);
    $after = $read($item['id']);
    check('the branch edits weight and type', $response['status'] === 200 && (int) $after['weight_mg'] === 13100 && $after['item_type'] === $shop['custom_type']);
    check('... but cannot change the purchase cost', (int) $after['cost_fils'] === 520500);
    check('the code, branch and status did not change', $after['code'] === $item['code'] && (int) $after['branch_id'] === $shop['branch_a'] && $after['status'] === 'available');
    check('the edit time is recorded', $after['updated_at'] !== null);

    $statement = $database->prepare("SELECT details FROM activity_log WHERE record_type = 'item' AND record_id = :id AND action = 'item_edited'");
    $statement->execute(['id' => (string) $item['id']]);
    $logs = $statement->fetchAll(PDO::FETCH_COLUMN);
    check('the change is in the activity log with old and new values', count($logs) === 1
        && str_contains($logs[0], 'weight: 12.800 g → 13.100 g') && str_contains($logs[0], 'Anklet'));

    $response = $edit($seller, $item['id'], []);
    check('saving without changes changes nothing and logs nothing', ($response['json']['changed_count'] ?? -1) === 0);

    $manager = signed_in($shop, 'manager');
    $response = $edit($manager, $item['id'], ['cost_bhd' => '1220'], true);
    check('the manager can correct the purchase cost', $response['status'] === 200 && (int) $read($item['id'])['cost_fils'] === 1220000);

    check("a branch cannot edit the other branch's item (404)", $edit($seller, $shop['branch_b_item']['id'], ['weight_g' => '5'])['status'] === 404);
    check("... or open its edit page (404)", http_request($seller, 'GET', '/item-edit.php?id=' . $shop['branch_b_item']['id'], null, false)['status'] === 404);
    $other_manager = signed_in($other, 'manager');
    check("another shop's manager cannot edit the item (404)", $edit($other_manager, $item['id'], ['weight_g' => '5'])['status'] === 404);

    // A sold item keeps its details: invoices and sales must never be rewritten
    $sold = $shop['items'][2];
    $database->prepare("UPDATE items SET status = 'sold' WHERE id = :id")->execute(['id' => $sold['id']]);
    $response = $edit($manager, $sold['id'], ['weight_g' => '1']);
    check('a sold item cannot be edited (409)', $response['status'] === 409 && ($response['json']['error'] ?? '') === 'ITEM_NOT_EDITABLE'
        && (int) $read($sold['id'])['weight_mg'] === 8100);
    check('... and its edit page explains why (409)', http_request($manager, 'GET', '/item-edit.php?id=' . $sold['id'], null, false)['status'] === 409);
    $database->prepare("UPDATE items SET status = 'available' WHERE id = :id")->execute(['id' => $sold['id']]);
}

function test_cost_warning(PDO $database, array $shop): void
{
    echo "\nPurchase cost warning\n";
    $rate = get_latest_gold_rate();
    if (get_gold_rate_status($rate, 24) !== 'fresh') {
        echo "  SKIP  no fresh real gold rate, so no cost warning is given (correct behaviour)\n";
        return;
    }
    $seller = signed_in($shop, 'seller');
    $gold_value_fils = round_div(10000 * karat_rate_from_24k((int) $rate['price_per_unit_fils'], 21), 1000);   // 10 g of 21K
    $low_cost = format_fils_as_bhd(intdiv($gold_value_fils, 10));    // 10% of the gold value
    $normal_cost = format_fils_as_bhd($gold_value_fils);
    $before = count_items($database, $shop['id']);

    $response = post_api($seller, '/api/inventory/check-items.php', ['rows' => [
        item_row(['weight_g' => '10', 'cost_bhd' => $normal_cost]), item_row(['weight_g' => '10', 'cost_bhd' => $low_cost]),
    ]]);
    check('checking warns only about the unusual cost (row 2), and it is not an error', $response['status'] === 200
        && !isset($response['json']['row_warnings']['0']) && ($response['json']['row_warnings']['1']['cost_bhd'] ?? '') === 'cost_low'
        && (array) $response['json']['row_errors'] === []);

    $rows = [item_row(['weight_g' => '10', 'cost_bhd' => $low_cost])];
    $response = post_stage4_registration($seller, ['rows' => $rows]);
    check('saving an unusual cost needs confirmation (nothing saved yet)', $response['status'] === 409
        && ($response['json']['error'] ?? '') === 'COST_NEEDS_CONFIRMATION' && count_items($database, $shop['id']) === $before);
    $response = post_stage4_registration($seller, ['rows' => $rows, 'confirm_cost_warnings' => true]);
    check('after confirming, the item is saved with the cost exactly as entered', $response['status'] === 200
        && count_items($database, $shop['id'], 'AND cost_fils = :cost', ['cost' => parse_bhd_to_fils($low_cost)]) === 1);
}

/* ---------- Run ---------- */

$database = get_database_connection();
$real_counts = $database->query("SELECT (SELECT COUNT(*) FROM shops WHERE cr_number NOT LIKE 'TEST-%') || '/' || (SELECT COUNT(*) FROM accounts WHERE email NOT LIKE '%" . TEST_EMAIL_DOMAIN . "')")->fetchColumn();

try {
    $shop = create_shop_with_people($database, 'MAIN', $suffix);
    $other = create_shop_with_people($database, 'OTHER', $suffix);

    test_pricing_settings($database, $shop);
    test_gold_rate($database, $shop);
    test_gold_prices_page($database, $shop);
    test_registration($database, $shop, $other);
    test_import($database, $shop);
    test_listing_and_privacy($database, $shop, $other);
    test_photos($database, $shop, $other);
    test_item_types($database, $shop, $other);
    test_import_type_names($database, $shop);
    test_live_filters($database, $shop, $other);
    test_editing($database, $shop, $other);
    test_cost_warning($database, $shop);
} finally {
    delete_test_data($database, $suffix);
}

echo "\nCleanup\n";
check('all test shops and accounts were removed', (int) $database->query("SELECT COUNT(*) FROM shops WHERE cr_number LIKE 'TEST-%'")->fetchColumn() === 0);
check('real shops and accounts are untouched', $database->query("SELECT (SELECT COUNT(*) FROM shops WHERE cr_number NOT LIKE 'TEST-%') || '/' || (SELECT COUNT(*) FROM accounts WHERE email NOT LIKE '%" . TEST_EMAIL_DOMAIN . "')")->fetchColumn() === $real_counts);

print_summary_and_exit();
