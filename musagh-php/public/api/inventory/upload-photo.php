<?php
/*
 * POST /api/inventory/upload-photo.php   (multipart form: "item_id", "photo" = JPEG / PNG / WebP, max 3 MB)
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/inventory.php';
require_once __DIR__ . '/../../../src/item_photos.php';

require_post_method();
$account = require_capability_api('register_inventory');
require_valid_csrf_token();

$item_id = ctype_digit((string) ($_POST['item_id'] ?? '')) ? (int) $_POST['item_id'] : 0;
$item = $item_id > 0 ? find_item_for_account($account, $item_id) : null;
if ($item === null) {
    send_json(['error' => 'NOT_FOUND'], 404);
}

$result = store_item_photo($_FILES['photo'] ?? ['error' => UPLOAD_ERR_NO_FILE, 'size' => 0, 'tmp_name' => ''], (int) $item['id']);
if (isset($result['error'])) {
    send_json(['error' => $result['error']], 422);
}

$old_photo = $item['photo_path'];
set_item_photo($account, $item, $result['file_name']);
delete_item_photo_file($old_photo);

send_json(['saved' => true]);
