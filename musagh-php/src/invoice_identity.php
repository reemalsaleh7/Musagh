<?php
/*
 * The shop's real stamp and the fixed identity of each invoice (database/migrations/014_...).
 *
 * Stamp: uploaded by the shop manager in Settings (same checks and re-drawing as logos, src/logo_image.php), shown
 * there as a preview, and printed on NEW invoices only while "Print the stamp on invoices" is on.
 * Invoice identity: when a sale is completed, the logo it shows (branch logo, else shop logo) and the stamp (if on)
 * are COPIED for that invoice (storage/uploads/invoices/sale-<id>-logo|stamp.<ext>), so a later change never alters an
 * issued invoice. Invoices issued before this have no copy and show no logo / stamp (nothing historical is invented).
 * Files are never served directly: public/invoice-asset.php and public/stamp.php check the account first.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/branding.php';

function invoice_identity_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        $ready = get_database_connection()->query("SELECT COUNT(*) = 2 FROM information_schema.columns WHERE table_schema = 'public'
            AND ((table_name = 'shops' AND column_name = 'stamp_path') OR (table_name = 'sales' AND column_name = 'invoice_logo_path'))")->fetchColumn() === true;
    }
    return $ready;
}

function get_invoice_asset_folder(): string
{
    return __DIR__ . '/../storage/uploads/invoices';
}

function is_invoice_asset_name(?string $name): bool
{
    return $name !== null && preg_match('/^sale-[0-9]+-(logo|stamp)\.(png|jpg|webp)$/', $name) === 1;
}

/** ['file', 'enabled', 'url'] of the shop's stamp, or null when none was uploaded. */
function shop_stamp(int $shop_id): ?array
{
    if (!invoice_identity_ready()) {
        return null;
    }
    $statement = get_database_connection()->prepare('SELECT stamp_path, stamp_enabled FROM shops WHERE id = :id');
    $statement->execute(['id' => $shop_id]);
    $row = $statement->fetch();
    if (!$row || !is_logo_file_name($row['stamp_path'], 'stamp')) {
        return null;
    }
    return ['file' => $row['stamp_path'], 'enabled' => (bool) $row['stamp_enabled'],
        'url' => '/stamp.php?v=' . substr(md5((string) $row['stamp_path']), 0, 8), 'size' => logo_file_size($row['stamp_path'])];
}

/** Stores a new stamp for the manager's shop (re-drawn, metadata removed). Returns ['saved'] or ['error']. */
function store_shop_stamp(array $account, array $upload): array
{
    $shop_id = (int) $account['shop_id'];
    $stored = store_logo_file($upload, 'stamp', $shop_id);
    if (isset($stored['error'])) {
        return $stored;
    }
    $database = get_database_connection();
    $statement = $database->prepare('SELECT stamp_path FROM shops WHERE id = :id FOR UPDATE');
    $database->beginTransaction();
    try {
        $statement->execute(['id' => $shop_id]);
        $old = $statement->fetchColumn();
        $database->prepare('UPDATE shops SET stamp_path = :path WHERE id = :id')->execute(['path' => $stored['file_name'], 'id' => $shop_id]);
        log_activity($account, 'stamp_updated', 'shop', (string) $shop_id);
        $database->commit();
    } catch (Throwable $error) {
        $database->rollBack();
        delete_logo_file($stored['file_name'], 'stamp');
        throw $error;
    }
    if ($old !== false && $old !== null) {
        delete_logo_file((string) $old, 'stamp');   // issued invoices keep their own copy
    }
    return ['saved' => true, 'image' => $stored['image']];
}

function remove_shop_stamp(array $account): void
{
    $shop_id = (int) $account['shop_id'];
    $stamp = shop_stamp($shop_id);
    get_database_connection()->prepare('UPDATE shops SET stamp_path = NULL, stamp_enabled = FALSE WHERE id = :id')->execute(['id' => $shop_id]);
    log_activity($account, 'stamp_removed', 'shop', (string) $shop_id);
    if ($stamp !== null) {
        delete_logo_file($stamp['file'], 'stamp');
    }
}

/** Turns printing on new invoices on / off; on needs an uploaded stamp. */
function set_shop_stamp_enabled(array $account, bool $enabled): array
{
    $shop_id = (int) $account['shop_id'];
    if ($enabled && shop_stamp($shop_id) === null) {
        return ['error' => 'STAMP_MISSING'];
    }
    get_database_connection()->prepare('UPDATE shops SET stamp_enabled = :on WHERE id = :id')->execute(['on' => $enabled ? 'true' : 'false', 'id' => $shop_id]);
    log_activity($account, $enabled ? 'stamp_enabled' : 'stamp_disabled', 'shop', (string) $shop_id);
    return ['saved' => true];
}

/**
 * Copies the logo and (if on) the stamp for a new invoice, inside the sale's transaction ($database). A copy that
 * cannot be written is simply left out (the sale itself never fails because of a picture).
 */
function snapshot_invoice_identity(PDO $database, int $sale_id, int $shop_id, int $branch_id): void
{
    if (!invoice_identity_ready()) {
        return;
    }
    $folder = get_invoice_asset_folder();
    if (!is_dir($folder)) {
        @mkdir($folder, 0700, true);
    }
    $copy = function (?string $file, string $kind, string $name_kind) use ($folder, $sale_id): ?string {
        if ($file === null || !is_logo_file_name($file, $name_kind)) {
            return null;
        }
        $source = get_logo_folder() . '/' . $file;
        $ext = pathinfo($file, PATHINFO_EXTENSION);
        $target = 'sale-' . $sale_id . '-' . $kind . '.' . $ext;
        return is_file($source) && @copy($source, $folder . '/' . $target) ? $target : null;
    };
    $logo = resolve_logo($shop_id, $branch_id);
    $logo_copy = $logo === null ? null : $copy($logo['file'], 'logo', $logo['kind']);
    $stamp = shop_stamp($shop_id);
    $stamp_copy = $stamp !== null && $stamp['enabled'] ? $copy($stamp['file'], 'stamp', 'stamp') : null;
    $database->prepare('UPDATE sales SET invoice_logo_path = :logo, invoice_stamp_path = :stamp WHERE id = :id')
        ->execute(['logo' => $logo_copy, 'stamp' => $stamp_copy, 'id' => $sale_id]);
}

/** Bytes and type of an invoice's own copy, or null. */
function read_invoice_asset(?string $name): ?array
{
    if (!is_invoice_asset_name($name)) {
        return null;
    }
    $path = get_invoice_asset_folder() . '/' . $name;
    if (!is_file($path)) {
        return null;
    }
    $type = (new finfo(FILEINFO_MIME_TYPE))->file($path);
    return isset(LOGO_TYPES[$type]) ? ['bytes' => (string) file_get_contents($path), 'type' => $type] : null;
}
