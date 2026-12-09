<?php
/*
 * Shop item types (src/item_types.php): which names a shop may add, and how imported text is read.
 *   - A related word that is only a reading aid (synonym, e.g. "Bangle" for the built-in Bracelet) is NOT an existing
 *     type: a shop can add "معضد / Bangle", and from then on "Bangle" in that shop's files means its own type.
 *   - A name of a type the shop already has (built-in or its own, any spelling / case, either language) or a plural /
 *     singular form of a built-in type (e.g. "Rings") is refused, and the answer names the existing type.
 *   - Types belong to one shop: another shop is not affected and can add the same names.
 *
 * ISOLATED TEST DATABASE ONLY (name contains "test"). Uses tests/cash_register_fixtures.php (two shops of its own) and
 * removes everything at the end.   C:\xampp\php\php.exe musagh-php/tests/item_types_test.php
 */

require_once __DIR__ . '/test_helpers.php';
require_once __DIR__ . '/cash_register_fixtures.php';
require_once __DIR__ . '/../src/item_types.php';

$db = get_database_connection();
register_fixture_guard($db);
$fx = register_fixture_create($db, 1);
$other_rows_before = (int) $db->query('SELECT COUNT(*) FROM item_types WHERE shop_id NOT IN (' . (int) $fx['shops']['main'] . ', ' . (int) $fx['shops']['other'] . ')')->fetchColumn();

$account = fn (string $k) => $db->query('SELECT * FROM accounts WHERE id = ' . (int) $fx['accounts'][$k])->fetch();
$resolve = fn (int $shop, string $text) => resolve_item_type($text, build_item_type_lookup(list_item_types($shop)));
$main = (int) $fx['shops']['main'];
$other = (int) $fx['shops']['other'];

try {
    $manager = $account('manager');
    $other_manager = $account('otherManager');

    echo "Before: \"Bangle\" is only a reading aid for the built-in Bracelet\n";
    check('an imported "Bangle" reads as Bracelet in a shop without its own Bangle type', $resolve($main, 'Bangle') === 'bracelet');
    check('"Bangle" is not one of the shop\'s types (not in the dropdown list)',
        !in_array('bangle', array_map(fn ($t) => simplify_type_name($t['name_en']), list_item_types($main)), true));

    echo "The reported case: add «معضد / Bangle»\n";
    $added = create_item_type($manager, 'معضد', 'Bangle');
    $key = $added['type']['key'] ?? '';
    check('accepted: a new custom type is created', preg_match('/^custom_\d+$/', $key) === 1);
    check('it is in the shop\'s type list at once (the dropdown)', in_array($key, array_column(list_item_types($main), 'key'), true));
    check('from now on "Bangle" / "معضد" in this shop\'s files mean the new type', $resolve($main, ' bangle ') === $key && $resolve($main, 'معضد') === $key);

    echo "Real duplicates are still refused, and the existing type is named\n";
    $again = create_item_type($manager, 'مَعضد', 'BANGLE');
    check('the same type again (other spelling / case) is refused in both languages',
        ($again['errors']['name_ar'] ?? '') === 'duplicate' && ($again['errors']['name_en'] ?? '') === 'duplicate');
    check('... and the answer names the existing type «معضد / Bangle»', ($again['conflicts']['name_en']['key'] ?? '') === $key
        && ($again['conflicts']['name_en']['name_en'] ?? '') === 'Bangle' && ($again['conflicts']['name_ar']['name_ar'] ?? '') === 'معضد');
    $ring = create_item_type($manager, 'خاتم', 'Rings');
    check('a built-in name and a plural of one ("Rings") are refused, naming Ring',
        ($ring['errors']['name_ar'] ?? '') === 'duplicate' && ($ring['errors']['name_en'] ?? '') === 'duplicate'
        && ($ring['conflicts']['name_en']['name_en'] ?? '') === 'Ring');
    $bracelet = create_item_type($manager, 'إسواره', 'Bracelets');
    check('"إسواره" (ة / ه spelling) and "Bracelets" are the built-in Bracelet',
        ($bracelet['errors']['name_ar'] ?? '') === 'duplicate' && ($bracelet['errors']['name_en'] ?? '') === 'duplicate'
        && ($bracelet['conflicts']['name_ar']['key'] ?? '') === 'bracelet');
    $cross = create_item_type($manager, 'Bangle', 'Armlet');
    check('a name already used in the other language is refused (cross-language)', ($cross['errors']['name_ar'] ?? '') === 'duplicate');
    check('no extra rows were saved by the refused attempts', (int) $db->query("SELECT COUNT(*) FROM item_types WHERE shop_id = {$main}")->fetchColumn() === 1);

    echo "Other shops are not affected\n";
    check('another shop does not see the new type', !in_array($key, array_column(list_item_types($other), 'key'), true));
    check('in another shop "Bangle" still reads as the built-in Bracelet', $resolve($other, 'Bangle') === 'bracelet');
    $theirs = create_item_type($other_manager, 'معضد', 'Bangle');
    check('another shop can add the same names for itself', preg_match('/^custom_\d+$/', $theirs['type']['key'] ?? '') === 1
        && ($theirs['type']['key'] ?? '') !== $key);
    check('each shop keeps exactly its own one type', (int) $db->query("SELECT COUNT(*) FROM item_types WHERE shop_id = {$main}")->fetchColumn() === 1
        && (int) $db->query("SELECT COUNT(*) FROM item_types WHERE shop_id = {$other}")->fetchColumn() === 1);
} finally {
    $db->exec('DELETE FROM activity_log WHERE shop_id IN (' . $main . ', ' . $other . ") AND action = 'item_type_created'");
    $db->exec('DELETE FROM item_types WHERE shop_id IN (' . $main . ', ' . $other . ')');
    register_fixture_clean($db, $fx);
}
check('item types of all other shops are untouched',
    (int) $db->query('SELECT COUNT(*) FROM item_types WHERE shop_id NOT IN (' . $main . ', ' . $other . ')')->fetchColumn() === $other_rows_before);
print_summary_and_exit();
