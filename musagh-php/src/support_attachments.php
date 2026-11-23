<?php
/* Private screenshots; the existing support_screenshots table stores server-generated names only. */
require_once __DIR__ . '/employee_stock.php';
require_once __DIR__ . '/item_photos.php';
require_once __DIR__ . '/image_metadata.php';

function support_screenshot_folder(): string
{
    return __DIR__ . '/../storage/uploads/support';
}

/** Caller must already have authorized the ticket. No filesystem paths are returned to the browser. */
function list_support_screenshots(int $ticket_id): array
{
    $statement = get_database_connection()->prepare('SELECT id, uploaded_at FROM support_screenshots WHERE ticket_id = :id ORDER BY uploaded_at, id');
    $statement->execute(['id' => $ticket_id]);
    return $statement->fetchAll();
}

function delete_unreferenced_support_screenshot(PDO $db, string $name): void
{
    if (!preg_match('/^s-[0-9a-f]{32}\.(jpg|png|webp)$/D', $name)) {
        return;
    }
    try {
        $statement = $db->prepare('SELECT 1 FROM support_screenshots WHERE file_path = :path');
        $statement->execute(['path' => $name]);
        if ($statement->fetchColumn() === false) {
            @unlink(support_screenshot_folder() . '/' . $name);
        }
    } catch (Throwable $error) {
        error_log('Support screenshot cleanup deferred: reference could not be checked');
    }
}

function employee_attach_support_screenshot(array $account, array $input, array $upload): array
{
    $actor = employee_actor($account, 'use_support');
    $ticket_id = employee_id($input['ticket_id'] ?? null);
    $ticket = employee_support_ticket(get_database_connection(), $actor, $ticket_id);
    if ($ticket['status'] === 'closed') {
        employee_fail('TICKET_CLOSED', 409);
    }
    $checked = validate_item_image_upload($upload);
    if (isset($checked['error'])) {
        employee_fail($checked['error']);
    }
    // Replay identity is the actual file content, not an untrusted filename or a new generated path.
    $data = ['ticket_id' => $ticket_id, 'file_hash' => hash_file('sha256', $upload['tmp_name']),
        'idempotency_key' => $input['idempotency_key'] ?? null];
    $folder = support_screenshot_folder();
    if (!is_dir($folder) && !mkdir($folder, 0700, true) && !is_dir($folder)) {
        throw new RuntimeException('Cannot create private screenshot storage');
    }
    $name = 's-' . bin2hex(random_bytes(16)) . '.' . $checked['extension'];
    if (!move_uploaded_file($upload['tmp_name'], $folder . '/' . $name)) {
        throw new RuntimeException('Cannot store screenshot');
    }
    try {
        return employee_mutation($account, 'use_support', 'support_attachment', $data, function ($db, $actor, $data) use ($name) {
            $ticket = employee_support_ticket($db, $actor, $data['ticket_id'], true);
            if ($ticket['status'] === 'closed') {
                employee_fail('TICKET_CLOSED', 409);
            }
            $id = employee_insert($db, 'support_screenshots', ['ticket_id' => $ticket['id'], 'file_path' => $name]);
            $db->prepare('UPDATE support_tickets SET updated_at = now() WHERE id = :id')->execute(['id' => $ticket['id']]);
            log_activity($actor, 'support_attachment_added', 'support_ticket', (string) $ticket['id']);
            return ['ticket_id' => (int) $ticket['id'], 'attachment_id' => $id];
        });
    } finally {
        // Removes failed/replayed uploads only; retain a file if COMMIT's outcome cannot be verified.
        delete_unreferenced_support_screenshot(get_database_connection(), $name);
    }
}

/** Admins may see all tickets; branch employees only their own account's branch tickets. */
function find_authorized_support_screenshot(array $account, int $id): ?array
{
    $db = get_database_connection();
    $params = ['id' => $id];
    if ($account['role'] === 'admin' && account_can($account, 'admin')) {
        $scope = '';
    } else {
        $actor = employee_actor($account, 'use_support');
        $scope = ' AND t.shop_id = :shop AND t.branch_id = :branch AND t.account_id = :actor';
        $params += ['shop' => $actor['shop_id'], 'branch' => $actor['branch_id'], 'actor' => $actor['id']];
    }
    $statement = $db->prepare('SELECT p.file_path FROM support_screenshots p JOIN support_tickets t ON t.id = p.ticket_id
        WHERE p.id = :id' . $scope);
    $statement->execute($params);
    $name = $statement->fetchColumn();
    if (!is_string($name) || !preg_match('/^s-[0-9a-f]{32}\.(jpg|png|webp)$/D', $name)) {
        return null;
    }
    $path = support_screenshot_folder() . '/' . $name;
    if (!is_file($path) || filesize($path) > MAX_PHOTO_BYTES) {
        return null;
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
    if (!isset(PHOTO_TYPES[$mime])) {
        return null;
    }
    $bytes = remove_image_metadata((string) file_get_contents($path), $mime);
    return $bytes === null ? null : ['bytes' => $bytes, 'mime' => $mime];
}
