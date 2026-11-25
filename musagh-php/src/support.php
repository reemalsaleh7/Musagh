<?php
/*
 * Technical support tickets: the platform administrator's side (FR28).
 *
 * Shops (managers and branch accounts) create tickets; the administrator reads them, replies and
 * changes their status. Creating tickets is the shop side and is not part of this file.
 *
 * Tables: support_tickets (the ticket and its first description), support_replies (the conversation).
 *
 * Ticket statuses and the changes the administrator may make ("open" is shown as "New / جديد"):
 *   open (New)   -> in_progress, resolved, closed
 *   in_progress  -> resolved, closed
 *   resolved     -> in_progress (the problem came back), closed
 *   closed       -> nothing: a closed ticket is final and cannot get new replies
 * Only an explicit status action changes the status: sending a reply never does.
 * Every reply and status change is written to the activity log. No emails are sent.
 *
 * Tickets are shown with a short reference made from their ID (TKT-000014). The stored ticket_number
 * is kept unchanged in the database and can still be searched.
 */

require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/activity.php';

const TICKET_STATUSES = ['open', 'in_progress', 'resolved', 'closed'];
const ADMIN_TICKET_STATUS_CHANGES = [
    'open'        => ['in_progress', 'resolved', 'closed'],
    'in_progress' => ['resolved', 'closed'],
    'resolved'    => ['in_progress', 'closed'],
    'closed'      => [],
];
const MAX_SUPPORT_REPLY_LENGTH = 2000;

/** The short reference shown for a ticket, e.g. 14 -> "TKT-000014". */
function ticket_reference(int $ticket_id): string
{
    return sprintf('TKT-%06d', $ticket_id);
}

/** "TKT-000014", "tkt-14" or "TKT14" -> 14; anything else -> null. */
function read_ticket_reference(string $text): ?int
{
    return preg_match('/^tkt-?0*([1-9][0-9]{0,17})$/i', trim($text), $match) === 1 ? (int) $match[1] : null;
}

/** The ticket columns plus its shop, branch and the account that opened it. */
const TICKET_SELECT_SQL = "
    SELECT t.id, t.ticket_number, t.shop_id, t.branch_id, t.account_id, t.subject, t.description, t.status,
           t.created_at, t.updated_at,
           s.name_ar AS shop_name_ar, s.name_en AS shop_name_en, s.cr_number,
           b.name_ar AS branch_name_ar, b.name_en AS branch_name_en,
           a.display_name_ar AS opened_by_name_ar, a.display_name_en AS opened_by_name_en, a.role AS opened_by_role
      FROM support_tickets t
      JOIN shops s ON s.id = t.shop_id
      LEFT JOIN branches b ON b.id = t.branch_id
      JOIN accounts a ON a.id = t.account_id";

/**
 * All tickets for the administrator, most recently updated first.
 * $filters: 'search' (ticket number, subject, shop name or CR number) and 'status' (or null for all).
 */
function list_tickets_for_admin(array $filters): array
{
    $conditions = [];
    $params = [];
    if (($filters['status'] ?? null) !== null) {
        $conditions[] = 't.status = :status';
        $params['status'] = $filters['status'];
    }
    $search = trim($filters['search'] ?? '');
    if ($search !== '') {
        // ILIKE = case-insensitive LIKE. % and _ typed by the user are searched as normal characters.
        $conditions[] = '(t.ticket_number ILIKE :s1 OR t.subject ILIKE :s2
                          OR s.name_ar ILIKE :s3 OR s.name_en ILIKE :s4 OR s.cr_number ILIKE :s5)';
        $pattern = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
        foreach (['s1', 's2', 's3', 's4', 's5'] as $name) {
            $params[$name] = $pattern;   // PDO needs a separate name for each place the value is used
        }
    }
    $reference_id = read_ticket_reference($search);
    if ($reference_id !== null) {
        // A short reference such as TKT-000014 finds ticket 14 (as well as any text match above)
        $conditions[count($conditions) - 1] = '(' . end($conditions) . ' OR t.id = :reference_id)';
        $params['reference_id'] = $reference_id;
    }
    $where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
    $statement = get_database_connection()->prepare(TICKET_SELECT_SQL . $where . ' ORDER BY t.updated_at DESC, t.id DESC');
    $statement->execute($params);
    return $statement->fetchAll();
}

function find_ticket_for_admin(int $ticket_id): ?array
{
    $statement = get_database_connection()->prepare(TICKET_SELECT_SQL . ' WHERE t.id = :id');
    $statement->execute(['id' => $ticket_id]);
    $row = $statement->fetch();
    return $row === false ? null : $row;
}

/**
 * The conversation, oldest first. The ticket's description is the first message,
 * followed by every reply. Each message: sender names, sender role, time and text.
 */
function list_ticket_messages(array $ticket): array
{
    $messages = [[
        'sender_name_ar' => $ticket['opened_by_name_ar'], 'sender_name_en' => $ticket['opened_by_name_en'],
        'sender_role' => $ticket['opened_by_role'], 'created_at' => $ticket['created_at'], 'message' => $ticket['description'],
    ]];
    $statement = get_database_connection()->prepare(
        'SELECT r.id, r.message, r.created_at, a.display_name_ar AS sender_name_ar, a.display_name_en AS sender_name_en, a.role AS sender_role
           FROM support_replies r JOIN accounts a ON a.id = r.account_id
          WHERE r.ticket_id = :id
          ORDER BY r.created_at, r.id'
    );
    $statement->execute(['id' => $ticket['id']]);
    return array_merge($messages, $statement->fetchAll());
}

function count_ticket_screenshots(int $ticket_id): int
{
    $statement = get_database_connection()->prepare('SELECT COUNT(*) FROM support_screenshots WHERE ticket_id = :id');
    $statement->execute(['id' => $ticket_id]);
    return (int) $statement->fetchColumn();
}

/** Tickets waiting for the administrator (New or In progress), for the dashboard. */
function count_open_tickets(): int
{
    return (int) get_database_connection()->query(
        "SELECT COUNT(*) FROM support_tickets WHERE status IN ('open', 'in_progress')"
    )->fetchColumn();
}

/** How many tickets have each status (for the page's summary). */
function count_tickets_by_status(): array
{
    $counts = array_fill_keys(TICKET_STATUSES, 0);
    foreach (get_database_connection()->query('SELECT status, COUNT(*) AS n FROM support_tickets GROUP BY status') as $row) {
        $counts[$row['status']] = (int) $row['n'];
    }
    return $counts;
}

/* ---------- Changing a ticket ---------- */

/** Runs $work with the ticket row locked, inside one transaction. Returns $work's result or ['error' => code]. */
function with_locked_ticket(int $ticket_id, callable $work): array
{
    $database = get_database_connection();
    $database->beginTransaction();
    try {
        $statement = $database->prepare('SELECT * FROM support_tickets WHERE id = :id FOR UPDATE');
        $statement->execute(['id' => $ticket_id]);
        $ticket = $statement->fetch();
        $result = $ticket === false ? ['error' => 'NOT_FOUND'] : $work($database, $ticket);
        if (isset($result['error'])) {
            $database->rollBack();
        } else {
            $database->commit();
        }
        return $result;
    } catch (Throwable $error) {
        $database->rollBack();
        throw $error;
    }
}

function log_ticket_action(array $admin, array $ticket, string $action, string $details): void
{
    log_activity(['shop_id' => $ticket['shop_id'], 'branch_id' => $ticket['branch_id']] + $admin,
        $action, 'support_ticket', (string) $ticket['id'], $details);
}

/** Saves the new status (the caller has already checked it is allowed). */
function set_ticket_status(PDO $database, array $admin, array $ticket, string $new_status): void
{
    $database->prepare('UPDATE support_tickets SET status = :status, updated_at = now() WHERE id = :id')
        ->execute(['status' => $new_status, 'id' => $ticket['id']]);
    require_once __DIR__ . '/notifications.php';
    notify_support_status($ticket, $admin, $new_status);
    log_ticket_action($admin, $ticket, 'support_status_changed',
        ticket_reference((int) $ticket['id']) . ' · ' . $ticket['ticket_number'] . ' · ' . $ticket['status'] . ' → ' . $new_status);
}

/**
 * Adds an administrator reply. $message has already been validated (not empty, not too long).
 * The ticket status does NOT change. Returns ['status' => the ticket status] or ['error' => code].
 */
function add_admin_reply(array $admin, int $ticket_id, string $message): array
{
    return with_locked_ticket($ticket_id, function (PDO $database, array $ticket) use ($admin, $message): array {
        if ($ticket['status'] === 'closed') {
            return ['error' => 'TICKET_CLOSED'];
        }
        $insert = $database->prepare('INSERT INTO support_replies (ticket_id, account_id, message) VALUES (:ticket_id, :account_id, :message) RETURNING id');
        $insert->execute(['ticket_id' => $ticket['id'], 'account_id' => $admin['id'], 'message' => $message]);
        notify_support_reply($ticket, $admin, (int) $insert->fetchColumn(), $message);
        $database->prepare('UPDATE support_tickets SET updated_at = now() WHERE id = :id')->execute(['id' => $ticket['id']]);
        log_ticket_action($admin, $ticket, 'support_reply_added', ticket_reference((int) $ticket['id']) . ' · ' . $ticket['ticket_number']);
        return ['status' => $ticket['status']];
    });
}

/** Changes a ticket's status if the change is allowed. Returns ['status' => new status] or ['error' => code]. */
function change_ticket_status(array $admin, int $ticket_id, string $new_status): array
{
    return with_locked_ticket($ticket_id, function (PDO $database, array $ticket) use ($admin, $new_status): array {
        if (!in_array($new_status, ADMIN_TICKET_STATUS_CHANGES[$ticket['status']] ?? [], true)) {
            return ['error' => $ticket['status'] === 'closed' ? 'TICKET_CLOSED' : 'TICKET_STATUS_NOT_ALLOWED'];
        }
        set_ticket_status($database, $admin, $ticket, $new_status);
        return ['status' => $new_status];
    });
}
