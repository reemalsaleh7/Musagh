<?php
/*
 * Item types (ring, bracelet, ... and the shop's own types such as "anklet / خلخال").
 *
 * - The four built-in types are the same for every shop and are defined below.
 * - A shop can add its own types (table item_types). They are shared by all of its branches.
 * - Items store a type KEY: 'ring', 'bracelet', ... or 'custom_<id>' for a shop's own type.
 *
 * The same list is used by Quick entry, Import, the inventory filters, item details and editing,
 * so a type added in one place appears everywhere.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/activity.php';

/** Built-in types: key => [Arabic name, English name]. */
const BUILT_IN_ITEM_TYPES = [
    'ring'     => ['خاتم', 'Ring'],
    'bracelet' => ['إسوارة', 'Bracelet'],
    'necklace' => ['عقد', 'Necklace'],
    'earrings' => ['حلق', 'Earrings'],
];

/**
 * Other spellings accepted for the built-in types when READING text (e.g. an imported file), in two groups:
 *   variants - the same word in another form (plural / singular). A shop cannot add these as its own type,
 *              because "Rings" next to "Ring" would be the same type twice.
 *   synonyms - a different, related word. They only help to read a file that has no type of that name: a shop
 *              CAN add one of them as its own type (e.g. "معضد / Bangle"), and then that shop's type is used.
 */
const ITEM_TYPE_VARIANTS = [
    'rings' => 'ring', 'خواتم' => 'ring',
    'bracelets' => 'bracelet',
    'necklaces' => 'necklace', 'عقود' => 'necklace',
    'earring' => 'earrings', 'حلقان' => 'earrings',
];
const ITEM_TYPE_SYNONYMS = [
    'bangle' => 'bracelet', 'bangles' => 'bracelet', 'سوار' => 'bracelet', 'اساور' => 'bracelet',
    'قلاده' => 'necklace',
    'اقراط' => 'earrings', 'قرط' => 'earrings',
];
const ITEM_TYPE_ALIASES = ITEM_TYPE_VARIANTS + ITEM_TYPE_SYNONYMS;

const MAX_ITEM_TYPE_NAME_LENGTH = 60;
const MAX_ITEM_TYPES_PER_SHOP = 100;

/**
 * Simplifies a name so different spellings of the same word match:
 * lower case, single spaces, and common Arabic letter variations (أ إ آ -> ا, ة -> ه, ى -> ي),
 * without tatweel (ـ) or short-vowel marks.
 */
function simplify_type_name(string $name): string
{
    $name = mb_strtolower(trim($name));
    $name = preg_replace('/\s+/u', ' ', $name);
    $name = preg_replace('/[\x{064B}-\x{065F}\x{0640}]/u', '', $name);   // Short vowels and tatweel
    return strtr($name, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ة' => 'ه', 'ى' => 'ي']);
}

/**
 * All types the shop can use: built-in first, then the shop's own (oldest first).
 * Each: ['key' => 'ring', 'name_ar' => 'خاتم', 'name_en' => 'Ring', 'built_in' => true]
 */
function list_item_types(int $shop_id): array
{
    $types = [];
    foreach (BUILT_IN_ITEM_TYPES as $key => [$arabic, $english]) {
        $types[] = ['key' => $key, 'name_ar' => $arabic, 'name_en' => $english, 'built_in' => true];
    }
    $statement = get_database_connection()->prepare('SELECT id, name_ar, name_en FROM item_types WHERE shop_id = :shop_id ORDER BY id');
    $statement->execute(['shop_id' => $shop_id]);
    foreach ($statement->fetchAll() as $row) {
        $types[] = custom_type_to_array($row);
    }
    return $types;
}

function custom_type_to_array(array $row): array
{
    return ['key' => 'custom_' . $row['id'], 'name_ar' => $row['name_ar'], 'name_en' => $row['name_en'], 'built_in' => false];
}

/** Just the keys, e.g. ['ring', 'bracelet', 'necklace', 'earrings', 'custom_3']. */
function get_item_type_keys(array $types): array
{
    return array_column($types, 'key');
}

/** The type's names for showing it, e.g. ['خاتم', 'Ring']. Unknown keys are shown as they are. */
function get_item_type_names(array $types, string $key): array
{
    foreach ($types as $type) {
        if ($type['key'] === $key) {
            return [$type['name_ar'], $type['name_en']];
        }
    }
    return [$key, $key];
}

/**
 * A lookup from every accepted spelling to the type key:
 * the key itself, the Arabic and English names, and the aliases of built-in types.
 * The shop's own types are added last, so a shop type named like a synonym (e.g. "Bangle") wins for that shop.
 */
function build_item_type_lookup(array $types, array $aliases = ITEM_TYPE_ALIASES): array
{
    $lookup = [];
    foreach ($aliases as $alias => $key) {
        $lookup[simplify_type_name($alias)] = $key;
    }
    foreach ($types as $type) {
        $lookup[simplify_type_name($type['key'])] = $type['key'];
        $lookup[simplify_type_name($type['name_ar'])] = $type['key'];
        $lookup[simplify_type_name($type['name_en'])] = $type['key'];
    }
    return $lookup;
}

/** "Ring", "ring ", "خاتم", "custom_3" or "Anklet" -> the type key, or null when not recognised. */
function resolve_item_type(string $text, array $lookup): ?string
{
    return $lookup[simplify_type_name($text)] ?? null;
}

/**
 * Adds a new type for the account's shop.
 * Returns ['type' => [...]] or ['errors' => [field => code]].
 */
function create_item_type(array $account, string $name_ar, string $name_en): array
{
    require_once __DIR__ . '/inventory_access.php';
    $db = get_database_connection();
    $db->beginTransaction();
    try {
        // Serialize cross-language aliases and the per-shop limit, as well as the insert/audit.
        $statement = $db->prepare('SELECT id FROM shops WHERE id = :id FOR UPDATE');
        $statement->execute(['id' => $account['shop_id']]);
        $actor = inventory_live_actor($db, $account);
        if ($actor === null) {
            $db->rollBack();
            return ['error' => 'FORBIDDEN'];
        }
        $result = insert_checked_item_type($actor, trim($name_ar), trim($name_en));
        if (isset($result['errors'])) {
            $db->rollBack();
        } else {
            $db->commit();
        }
        return $result;
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}

function insert_checked_item_type(array $account, string $name_ar, string $name_en): array
{
    $shop_id = (int) $account['shop_id'];
    $errors = [];
    foreach (['name_ar' => $name_ar, 'name_en' => $name_en] as $field => $name) {
        if ($name === '') {
            $errors[$field] = 'required';
        } elseif (str_contains($name, "\0") || !mb_check_encoding($name, 'UTF-8')) {
            $errors[$field] = 'invalid_choice';
        } elseif (mb_strlen($name) > MAX_ITEM_TYPE_NAME_LENGTH) {
            $errors[$field] = 'too_long';
        }
    }
    if ($errors !== []) {
        return ['errors' => $errors];
    }

    // The new names must not match a type the shop already has (built-in or its own), in either language, nor a
    // spelling variant of one (e.g. "Rings"). Synonyms such as "Bangle" are not types of the shop: they are allowed.
    $types = list_item_types($shop_id);
    $lookup = build_item_type_lookup($types, ITEM_TYPE_VARIANTS);
    $conflicts = [];
    foreach (['name_ar' => $name_ar, 'name_en' => $name_en] as $field => $name) {
        $key = resolve_item_type($name, $lookup);
        if ($key !== null) {
            $errors[$field] = 'duplicate';
            [$existing_ar, $existing_en] = get_item_type_names($types, $key);
            $conflicts[$field] = ['key' => $key, 'name_ar' => $existing_ar, 'name_en' => $existing_en];
        }
    }
    if ($errors !== []) {
        return ['errors' => $errors, 'conflicts' => $conflicts];   // which existing type each name matches
    }
    if (count($types) - count(BUILT_IN_ITEM_TYPES) >= MAX_ITEM_TYPES_PER_SHOP) {
        return ['errors' => ['name_en' => 'too_many']];
    }

    try {
        $statement = get_database_connection()->prepare(
            'INSERT INTO item_types (shop_id, name_ar, name_en, name_ar_key, name_en_key, created_by)
             VALUES (:shop_id, :name_ar, :name_en, :name_ar_key, :name_en_key, :created_by)
             RETURNING id, name_ar, name_en'
        );
        $statement->execute([
            'shop_id'     => $shop_id,
            'name_ar'     => $name_ar,
            'name_en'     => $name_en,
            'name_ar_key' => simplify_type_name($name_ar),
            'name_en_key' => simplify_type_name($name_en),
            'created_by'  => $account['id'],
        ]);
    } catch (PDOException $error) {
        // Two people added the same type at the same moment: the database's unique rule stops the second one
        if ($error->getCode() === '23505') {
            $field = str_contains($error->getMessage(), 'item_types_unique_ar') ? 'name_ar' : 'name_en';
            return ['errors' => [$field => 'duplicate']];
        }
        throw $error;
    }

    $type = custom_type_to_array($statement->fetch());
    log_activity($account, 'item_type_created', 'item_type', $type['key'], $name_ar . ' / ' . $name_en);
    return ['type' => $type];
}
