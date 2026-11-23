<?php
/*
 * MUSAGH_HISTORY_TESTS=1 php musagh-php/tests/item_history_test.php
 * --verify checks only the isolated target. Creates two uniquely marked fixture shops;
 * cleanup removes only their rows and the generated fixture photo. No provider/HTTP calls,
 * migrations, or schema changes. Sequence advances remain after fixture cleanup.
 */
if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}
require_once __DIR__ . '/../src/inventory.php';
require_once __DIR__ . '/../src/item_photos.php';
require_once __DIR__ . '/../src/views/item_history_views.php';

function history_test_database(): PDO
{
    if (getenv('MUSAGH_HISTORY_TESTS') !== '1') {
        throw new RuntimeException('Refusing writes without MUSAGH_HISTORY_TESTS=1');
    }
    if (getenv('MUSAGH_MEMBER3_TESTS') === '1') {
        require_once __DIR__ . '/member3_test_guard.php';
        return member3_test_database();
    }
    $db = load_config()['database'] ?? [];
    if (($db['host'] ?? '') !== '127.0.0.1' || (int) ($db['port'] ?? 0) !== 5433
        || ($db['name'] ?? '') !== 'musagh' || ($db['user'] ?? '') !== 'musagh_app') {
        throw new RuntimeException('Refusing connection: unexpected configuration');
    }
    $data = getenv('HOME') . '/.local/share/musagh/postgresql18/data';
    $pid_file = is_readable($data . '/postmaster.pid') ? file($data . '/postmaster.pid', FILE_IGNORE_NEW_LINES) : [];
    $pid = (int) ($pid_file[0] ?? 0);
    $process_file = '/proc/' . $pid . '/cmdline';
    $process = $pid > 1 && is_readable($process_file) ? file_get_contents($process_file) : '';
    if (($pid_file[1] ?? '') !== $data || (int) ($pid_file[3] ?? 0) !== 5433
        || !str_contains($process, '/usr/lib/postgresql/18/bin/postgres') || !str_contains($process, $data)) {
        throw new RuntimeException('Refusing connection: isolated cluster process not verified');
    }
    $pdo = get_database_connection();
    $identity = $pdo->query('SELECT host(inet_server_addr()) AS address, inet_server_port() AS port,
                                   current_database() AS name, current_user AS role, session_user AS session_role')->fetch();
    if ($identity['address'] !== '127.0.0.1' || (int) $identity['port'] !== 5433 || $identity['name'] !== 'musagh'
        || $identity['role'] !== 'musagh_app' || $identity['session_role'] !== 'musagh_app') {
        throw new RuntimeException('Refusing writes: unexpected server identity');
    }
    return $pdo;
}

$passed = 0;
function history_check(bool $condition, string $description): void
{
    global $passed;
    if (!$condition) {
        throw new RuntimeException($description);
    }
    $passed++;
    echo "PASS {$description}\n";
}

function history_insert(PDO $db, string $sql, array $params): int
{
    $statement = $db->prepare($sql . ' RETURNING id');
    $statement->execute($params);
    return (int) $statement->fetchColumn();
}

function history_account(PDO $db, int $id): array
{
    $statement = $db->prepare('SELECT * FROM accounts WHERE id = :id');
    $statement->execute(['id' => $id]);
    return $statement->fetch();
}

function history_event(PDO $db, int $shop, ?int $branch, ?int $actor, int $item,
    string $action, string $details, string $time, string $type = 'item'): int
{
    return history_insert($db,
        'INSERT INTO activity_log (shop_id, branch_id, account_id, record_type, record_id, action, details, created_at)
         VALUES (:shop, :branch, :actor, :type, :record, :action, :details, :time)',
        ['shop' => $shop, 'branch' => $branch, 'actor' => $actor, 'type' => $type,
         'record' => (string) $item, 'action' => $action, 'details' => $details, 'time' => $time]);
}

function history_html(array $events, string $language): string
{
    $_COOKIE['musagh_lang'] = $language;
    ob_start();
    render_item_history($events);
    return ob_get_clean();
}

$db = null;
$shops = [];
$photo = null;
$failed = false;
try {
    $db = history_test_database();
    if (($argv[1] ?? '') === '--verify') {
        echo "Verified 127.0.0.1:5433 / musagh / musagh_app and isolated PostgreSQL process\n";
        exit(0);
    }
    $suffix = bin2hex(random_bytes(8));
    $db->beginTransaction();
    foreach (['own', 'foreign'] as $label) {
        $shops[] = history_insert($db,
            "INSERT INTO shops (name_ar, name_en, cr_number, status) VALUES ('History test', 'History test', :cr, 'active')",
            ['cr' => 'TEST-HISTORY-' . $label . '-' . $suffix]);
        $db->prepare('INSERT INTO shop_settings (shop_id) VALUES (:id)')->execute(['id' => end($shops)]);
    }
    [$shop, $foreign_shop] = $shops;
    $actors = [];
    foreach (['own' => $shop, 'sibling' => $shop, 'foreign' => $foreign_shop] as $label => $owner) {
        $branch = history_insert($db,
            "INSERT INTO branches (shop_id, name_ar, name_en) VALUES (:shop, 'History branch', 'History branch')", ['shop' => $owner]);
        $id = history_insert($db,
            "INSERT INTO accounts (role, shop_id, branch_id, display_name_ar, display_name_en, email, password_hash, status, can_register_inventory)
             VALUES ('branch', :shop, :branch, :name, :name, :email, :hash, 'active', TRUE)",
            ['shop' => $owner, 'branch' => $branch, 'name' => 'History ' . $label,
             'email' => 'history-' . $label . '-' . $suffix . '@musagh-test.invalid',
             'hash' => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT)]);
        $actors[$label] = history_account($db, $id);
    }
    $manager_id = history_insert($db,
        "INSERT INTO accounts (role, shop_id, display_name_ar, display_name_en, email, password_hash, status)
         VALUES ('manager', :shop, 'History manager', 'History manager', :email, :hash, 'active')",
        ['shop' => $shop, 'email' => 'history-manager-' . $suffix . '@musagh-test.invalid',
         'hash' => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT)]);
    $manager = history_account($db, $manager_id);
    $db->commit();
    $actor = $actors['own'];
    $branch = (int) $actor['branch_id'];
    $items = [];
    foreach ($actors as $label => $account) {
        $result = register_items($account, (int) $account['branch_id'], [
            ['type' => 'ring', 'karat' => '21', 'weight_g' => '3', 'cost_bhd' => '150'],
        ], bin2hex(random_bytes(16)), true);
        history_check($result['status'] === 200, "{$label} fixture registered through existing writer");
        $items[$label] = $result['body']['items'][0];
    }
    $item_id = $items['own']['id'];
    $initial = get_item_history($actor, $item_id);
    history_check(count($initial) === 1 && $initial[0]['action'] === 'item_registered'
        && str_contains($initial[0]['details'], '21K'), 'recorded registration details are returned');
    $item = find_item_for_account($actor, $item_id);
    $context = get_item_check_context($shop);
    $form = item_to_form_values($item);
    $form['weight_g'] = '4.250';
    $form['description_en'] = '<script>alert("history")</script>';
    $checked = check_item_row($form, $context);
    update_item($actor, $item_id, $checked['item'], list_item_types($shop));
    $edited = get_item_history($actor, $item_id);
    history_check(count($edited) === 2 && str_contains($edited[1]['details'], '3.000 g → 4.250 g'),
        'actual edit writer exposes recorded old and new weight');

    if (!is_dir(get_photo_folder())) {
        mkdir(get_photo_folder(), 0700, true);
    }
    $photo = $item_id . '-' . bin2hex(random_bytes(6)) . '.png';
    file_put_contents(get_photo_folder() . '/' . $photo,
        base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII='));
    history_check(set_item_photo($actor, $item, $photo), 'existing photo writer succeeds');
    $after_photo = get_item_history($actor, $item_id);
    history_check(count($after_photo) === 3 && $after_photo[2]['action'] === 'item_photo_changed'
        && $after_photo[2]['details'] === $items['own']['code'], 'photo history uses only its recorded item code');

    $item = find_item_for_account($manager, $item_id);
    $new = check_item_row(item_to_form_values($item), $context)['item'];
    $new['weight_mg'] = 5000;
    $new['cost_fils'] = 765432;
    update_item($manager, $item_id, $new, list_item_types($shop));
    $events = get_item_history($manager, $item_id);
    // Deterministic test timestamps, modifying fixture events only.
    foreach ($events as $index => $event) {
        $db->prepare('UPDATE activity_log SET created_at = :time WHERE id = :id AND shop_id = :shop')->execute([
            'time' => '2026-01-01 ' . sprintf('%02d', $index) . ':00:00+00', 'id' => $event['id'], 'shop' => $shop,
        ]);
    }
    $tie_a = history_event($db, $shop, $branch, $actor['id'], $item_id, 'stock_checked',
        'INTERNAL_NOTE purchase cost: 999.001 BHD', '2026-01-01 04:00:00+00');
    $tie_b = history_event($db, $shop, $branch, null, $item_id, 'inspection_recorded', '', '2026-01-01 04:00:00+00');
    $earlier = history_event($db, $shop, $branch, $actor['id'], $item_id, 'legacy_event', '', '2026-01-01 02:30:00+00');
    history_event($db, $shop, (int) $actors['sibling']['branch_id'], $actors['sibling']['id'], $item_id,
        'sibling_event', 'SIBLING_BRANCH_SECRET', '2026-01-01 05:00:00+00');
    history_event($db, $foreign_shop, (int) $actors['foreign']['branch_id'], $actors['foreign']['id'], $item_id,
        'foreign_event', 'FOREIGN_SHOP_SECRET', '2026-01-01 05:00:00+00');
    history_event($db, $shop, (int) $actors['foreign']['branch_id'], $actors['foreign']['id'], $item_id,
        'inconsistent_branch_event', 'WRONG_BRANCH_SECRET', '2026-01-01 05:00:00+00');
    history_event($db, $shop, null, $manager_id, $item_id, 'shop_note', 'SHOP_NOTE_SECRET', '2026-01-01 05:00:00+00');
    history_event($db, $shop, $branch, $actor['id'], $item_id, 'sale_event', 'OTHER_RECORD_TYPE_SECRET', '2026-01-01 05:00:00+00', 'sale');
    history_event($db, $shop, $branch, $actors['foreign']['id'], $item_id,
        'actor_scope_event', '', '2026-01-01 06:00:00+00');

    $visible = get_item_history($actor, $item_id);
    $ids = array_map('intval', array_column($visible, 'id'));
    history_check(array_search($earlier, $ids, true) < array_search($tie_a, $ids, true),
        'history follows event timestamps rather than insertion order');
    history_check(array_search($tie_a, $ids, true) < array_search($tie_b, $ids, true),
        'equal timestamps use ascending event IDs as a stable tie breaker');
    history_check($visible[0]['action'] === 'item_registered', 'chronology starts with recorded registration');
    $actions = array_column($visible, 'action');
    history_check(in_array('stock_checked', $actions, true) && in_array('legacy_event', $actions, true),
        'other already-recorded item actions remain visible');
    history_check(!in_array('sibling_event', $actions, true) && !in_array('shop_note', $actions, true),
        'employee history excludes other branches and unscoped shop events');
    history_check(!in_array('foreign_event', $actions, true) && !in_array('inconsistent_branch_event', $actions, true)
        && !in_array('sale_event', $actions, true), 'cross-shop, inconsistent-branch and non-item records excluded');
    history_check(!str_contains(json_encode($visible), '765.432') && !str_contains(json_encode($visible), '999.001'),
        'purchase costs and unrestricted notes never reach employee presentation data');
    history_check(!str_contains(json_encode($visible), 'History foreign'), 'foreign-shop actor name is not exposed');
    history_check(get_item_history($actor, $items['sibling']['id']) === [], 'direct helper access to sibling branch item denied');
    history_check(get_item_history($actor, $items['foreign']['id']) === [], 'direct helper access to foreign shop item denied');
    history_check(get_item_history($actors['foreign'], $item_id) === [], 'foreign account cannot access own-shop item history');
    history_check(get_item_history(null, $item_id) === [], 'unauthenticated history access denied');
    $disabled = $actor;
    $disabled['status'] = 'disabled';
    history_check(get_item_history($disabled, $item_id) === [], 'disabled account history access denied');
    $read_only = $actor;
    $read_only['can_register_inventory'] = false;
    history_check(get_item_history($read_only, $item_id) == $visible, 'inventory viewers can read without edit permission');
    $privileged = get_item_history($manager, $item_id);
    history_check(str_contains(json_encode($privileged), '765.432')
        && in_array('sibling_event', array_column($privileged, 'action'), true), 'existing manager cost/shop access retained');
    history_check(!in_array('foreign_event', array_column($privileged, 'action'), true)
        && !in_array('inconsistent_branch_event', array_column($privileged, 'action'), true), 'manager history still excludes foreign-shop records');

    $html = history_html($visible, 'en');
    history_check(str_contains($html, 'Item edited') && str_contains($html, 'Item photo changed')
        && str_contains($html, '3.000 g → 4.250 g'), 'rendered history shows actions and meaningful recorded changes');
    history_check(str_contains($html, '2026-01-01T03:00:00+03:00') && str_contains($html, '2026-01-01 03:00:00'),
        'event timestamps render explicitly in Bahrain time');
    history_check(!str_contains($html, '<script>') && str_contains($html, '&lt;script&gt;'), 'recorded HTML is escaped in text and bilingual attributes');
    history_check(!str_contains($html, '765.432') && !str_contains($html, 'INTERNAL_NOTE')
        && str_contains($html, 'Additional details are restricted'), 'rendered employee history cannot leak restricted details');
    history_check(str_contains($html, 'No additional details were recorded') && str_contains($html, 'Account name unavailable'),
        'missing details and actor names have honest fallbacks');
    $arabic = history_html($visible, 'ar');
    history_check(str_contains($arabic, 'الوزن: 3.000 g → 4.250 g') && str_contains($arabic, 'data-en="')
        && str_contains($arabic, '>تعديل قطعة</span>'), 'Arabic field/action labels retain bilingual switching attributes');
    history_check(str_contains(history_html([], 'en'), 'No recorded item events are available'), 'empty history has an explicit empty state');
    $unknown_html = history_html([['action' => '<img src=x>', 'details' => '', 'details_restricted' => false,
        'created_at' => '2026-01-01T00:00:00Z', 'display_name_ar' => null, 'display_name_en' => null]], 'en');
    history_check(str_contains($unknown_html, '&lt;img src=x&gt;') && !str_contains($unknown_html, '<img'),
        'unknown action names are preserved and escaped rather than invented');
    $empty_item = history_insert($db,
        "INSERT INTO items (code, shop_id, branch_id, item_type, karat, weight_mg, cost_fils, making_basis, making_value, created_by)
         VALUES (:code, :shop, :branch, 'ring', 21, 1000, 1, 'per_item', 0, :actor)",
        ['code' => 'TEST-HISTORY-' . $suffix, 'shop' => $shop, 'branch' => $branch, 'actor' => $actor['id']]);
    history_check(get_item_history($actor, $empty_item) === [], 'no synthetic registration event is fabricated for missing audit data');
} catch (Throwable $error) {
    $failed = true;
    fwrite(STDERR, $error instanceof PDOException ? "FAIL database operation (details withheld)\n" : 'FAIL ' . $error->getMessage() . "\n");
} finally {
    if ($db !== null && $db->inTransaction()) {
        $db->rollBack();
    }
    if ($db !== null && $shops !== []) {
        try {
            $db->beginTransaction();
            foreach ($shops as $shop_id) {
                foreach (['activity_log', 'items', 'inventory_registration_requests', 'shop_settings', 'accounts', 'branches'] as $table) {
                    $db->prepare("DELETE FROM {$table} WHERE shop_id = :shop")->execute(['shop' => $shop_id]);
                }
                $db->prepare('DELETE FROM shops WHERE id = :id')->execute(['id' => $shop_id]);
            }
            $db->commit();
            delete_item_photo_file($photo);
            echo "PASS fixture rows and photo cleaned\n";
        } catch (Throwable $error) {
            $failed = true;
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            fwrite(STDERR, "FAIL fixture cleanup; retaining photo\n");
        }
    }
}
echo "{$passed} assertions passed; " . ($failed ? 'FAILED' : 'OK') . "\n";
exit($failed ? 1 : 0);
