<?php
/* Same capability, live ownership checks and transaction/file retirement as upload-photo.php. */
require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/inventory.php';
require_once __DIR__ . '/../../../src/item_photos.php';

require_post_method();
$account = require_capability_api('register_inventory');
require_valid_csrf_token();
$body = read_json_body();
$item_id = inventory_read_id($body['item_id'] ?? null);
$version = get_string_field($body, 'photo_version');
if ($item_id === null || !preg_match('/^[0-9a-f]{64}$/D', $version)) {
    send_json(['error' => 'VALIDATION'], 422);
}
$item = find_item_for_account($account, $item_id);
if ($item === null) send_json(['error' => 'NOT_FOUND'], 404);
try {
    if (!set_item_photo($account, $item, null, $version)) send_json(['error' => 'NOT_FOUND'], 404);
} catch (ItemPhotoChanged $error) {
    send_json(['error' => 'PHOTO_CHANGED'], 409);
}
send_json(['saved' => true]);
