<?php
/*
 * Item photos (FR16 shows them when an item is scanned).
 *
 * Photos are stored OUTSIDE the public folder (storage/uploads/items/) and served by
 * public/photo.php only to accounts that may see the item.
 */

const MAX_PHOTO_BYTES = 3 * 1024 * 1024;   // 3 MB
const PHOTO_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

class ItemPhotoChanged extends RuntimeException {}

function get_photo_folder(): string
{
    return __DIR__ . '/../storage/uploads/items';
}

/**
 * Checks an uploaded photo by its real content (not its file name) and stores it.
 * Returns ['file_name' => ...] or ['error' => code].
 */
function validate_item_image_upload(array $upload): array
{
    if (in_array($upload['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
        return ['error' => 'FILE_TOO_LARGE'];
    }
    if (($upload['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($upload['tmp_name'] ?? null)
        || !is_uploaded_file($upload['tmp_name'])) {
        return ['error' => 'FILE_MISSING'];
    }
    $bytes = filesize($upload['tmp_name']);
    if ($bytes === false || $bytes < 1 || $bytes > MAX_PHOTO_BYTES) {
        return ['error' => $bytes > MAX_PHOTO_BYTES ? 'FILE_TOO_LARGE' : 'FILE_MISSING'];
    }
    $mime_type = (new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']);
    $image_size = @getimagesize($upload['tmp_name']);
    if (!isset(PHOTO_TYPES[$mime_type]) || $image_size === false || ($image_size['mime'] ?? '') !== $mime_type) {
        return ['error' => 'FILE_TYPE'];
    }
    return ['mime' => $mime_type, 'extension' => PHOTO_TYPES[$mime_type]];
}

function store_item_photo(array $upload, int $item_id): array
{
    $checked = validate_item_image_upload($upload);
    if (isset($checked['error'])) {
        return $checked;
    }

    $folder = get_photo_folder();
    if (!is_dir($folder)) {
        mkdir($folder, 0700, true);
    }
    // The file name is chosen by the server, never taken from the upload
    $file_name = $item_id . '-' . bin2hex(random_bytes(6)) . '.' . $checked['extension'];
    if (!move_uploaded_file($upload['tmp_name'], $folder . '/' . $file_name)) {
        return ['error' => 'SERVER_ERROR'];
    }
    return ['file_name' => $file_name];
}

function delete_item_photo_file(?string $file_name): void
{
    if ($file_name !== null && preg_match('/^\d+-[0-9a-f]{12}\.(jpg|png|webp)$/', $file_name)) {
        @unlink(get_photo_folder() . '/' . $file_name);
    }
}

/**
 * Best-effort retirement after commit/rollback. Upload names are fresh server-generated
 * names, never reused by replacements. Thus another replacement cannot reattach a retired
 * name between this reference check and unlink. Retain the file if its safety is unknown.
 */
function delete_unreferenced_item_photo_file(PDO $database, ?string $file_name): void
{
    if ($file_name === null) {
        return;
    }
    try {
        $statement = $database->prepare('SELECT 1 FROM items WHERE photo_path = :path LIMIT 1');
        $statement->execute(['path' => $file_name]);
        if ($statement->fetchColumn() === false) {
            delete_item_photo_file($file_name);
        }
    } catch (Throwable $error) {
        error_log('Photo cleanup deferred: could not verify that the file is unreferenced');
    }
}
