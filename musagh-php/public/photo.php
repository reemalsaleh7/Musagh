<?php
/*
 * GET /photo.php?item=12   Sends an item's photo, only to accounts that may see the item.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/inventory.php';
require_once __DIR__ . '/../src/item_photos.php';

start_secure_session();
$account = get_signed_in_account();
$item_id = ctype_digit((string) ($_GET['item'] ?? '')) ? (int) $_GET['item'] : 0;
$item = ($account !== null && $item_id > 0 && account_can($account, 'view_inventory')) ? find_item_for_account($account, $item_id) : null;
$path = $item === null || $item['photo_path'] === null ? null : get_photo_folder() . '/' . basename($item['photo_path']);

if ($path === null || !is_file($path)) {
    http_response_code(404);
    exit;
}

$mime_type = (new finfo(FILEINFO_MIME_TYPE))->file($path);
header('Content-Type: ' . (isset(PHOTO_TYPES[$mime_type]) ? $mime_type : 'application/octet-stream'));
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, max-age=3600');
header('X-Content-Type-Options: nosniff');
readfile($path);
