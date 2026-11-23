<?php
/*
 * POST /api/inventory/read-import-file.php   (multipart form, field "file": .csv or .xlsx)
 * Reads the rows of an uploaded file and checks them, WITHOUT saving (FR09: review before saving).
 * Type names in Arabic or English ("Ring", "خاتم", or the shop's own types) are turned into the
 * type key so the review table selects them. The file itself is not kept on the server.
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/import_reader.php';

require_post_method();
$account = require_capability_api('register_inventory');
require_valid_csrf_token();

$upload = $_FILES['file'] ?? null;
if (!is_array($upload) || ($upload['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($upload['tmp_name'] ?? null)
    || !is_string($upload['name'] ?? null) || !is_uploaded_file($upload['tmp_name'])) {
    send_json(['error' => ($upload['error'] ?? null) === UPLOAD_ERR_INI_SIZE ? 'FILE_TOO_LARGE' : 'FILE_MISSING'], 422);
}

$result = read_import_file($upload['tmp_name'], (string) $upload['name']);
if (isset($result['error'])) {
    send_json(['error' => $result['error']], 422);
}

$context = get_item_check_context((int) $account['shop_id']);
$rows = resolve_types_in_rows($result['rows'], $context['type_lookup']);
$checked = check_item_rows($rows, $context);
send_json([
    'rows'         => $rows,
    'row_errors'   => (object) $checked['row_errors'],
    'row_warnings' => (object) $checked['row_warnings'],
]);
