<?php
/*
 * Support tickets of a SHOP MANAGER, on the existing ticket tables (support_tickets, support_replies).
 * Scope (server side, every query): tickets whose shop_id is the manager's own shop (from the signed-in account, never
 * from the request) - the manager's own tickets and those of the shop's branches. The manager can open a ticket (for
 * the whole shop or for one of its branches), read every ticket of the shop and reply to any ticket that is not closed.
 * The status stays with platform support (admin-support.php). Branch accounts keep their own scope (support_shop.php).
 * The system stores no attachments for tickets (support_screenshots is never written), so there are none to serve.
 */

require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/support.php';
require_once __DIR__ . '/activity.php';

const MANAGER_TICKETS_PER_PAGE = 20;
const SUPPORT_SUBJECT_MAX = 200;
const SUPPORT_TEXT_MAX = 5000;

function require_manager_support(array $account): int
{
    if ($account['role'] !== 'manager' || !account_can($account, 'use_support') || empty($account['shop_id'])) {
        throw new RuntimeException('FORBIDDEN');
    }
    return (int) $account['shop_id'];
}

/** Counts per status for the shop (optionally one branch: 0 = the shop's own tickets, without a branch). */
function count_manager_tickets(array $account, ?int $branch): array
{
    $shop = require_manager_support($account);
    [$where, $params] = manager_ticket_scope($shop, $branch);
    $statement = get_database_connection()->prepare("SELECT status, COUNT(*) AS n FROM support_tickets t WHERE {$where} GROUP BY status");
    $statement->execute($params);
    $counts = array_fill_keys(TICKET_STATUSES, 0);
    foreach ($statement->fetchAll() as $row) {
        if (isset($counts[$row['status']])) {
            $counts[$row['status']] = (int) $row['n'];
        }
    }
    return $counts;
}

function manager_ticket_scope(int $shop, ?int $branch): array
{
    $where = 't.shop_id = :shop';
    $params = ['shop' => $shop];
    if ($branch === 0) {
        $where .= ' AND t.branch_id IS NULL';
    } elseif ($branch !== null) {
        $where .= ' AND t.branch_id = :branch';
        $params['branch'] = $branch;
    }
    return [$where, $params];
}

/** One page of the shop's tickets, latest update first, with the branch name and who opened it. */
function list_manager_tickets(array $account, ?string $status, ?int $branch, int $page): array
{
    $shop = require_manager_support($account);
    [$where, $params] = manager_ticket_scope($shop, $branch);
    if ($status !== null) {
        $where .= ' AND t.status = :status';
        $params['status'] = $status;
    }
    $statement = get_database_connection()->prepare(
        "SELECT t.id, t.ticket_number, t.subject, t.status, t.created_at, t.updated_at, t.branch_id,
                b.name_ar AS branch_name_ar, b.name_en AS branch_name_en
           FROM support_tickets t LEFT JOIN branches b ON b.id = t.branch_id AND b.shop_id = t.shop_id
          WHERE {$where} ORDER BY t.updated_at DESC, t.id DESC LIMIT " . MANAGER_TICKETS_PER_PAGE . ' OFFSET ' . (max(0, $page - 1) * MANAGER_TICKETS_PER_PAGE)
    );
    $statement->execute($params);
    return $statement->fetchAll();
}

/** One ticket of the shop with its conversation, or null when it is not the shop's. */
function find_manager_ticket(array $account, int $ticket_id): ?array
{
    $shop = require_manager_support($account);
    $statement = get_database_connection()->prepare(
        'SELECT t.*, a.display_name_ar AS opened_by_name_ar, a.display_name_en AS opened_by_name_en, a.role AS opened_by_role,
                b.name_ar AS branch_name_ar, b.name_en AS branch_name_en
           FROM support_tickets t JOIN accounts a ON a.id = t.account_id
           LEFT JOIN branches b ON b.id = t.branch_id AND b.shop_id = t.shop_id
          WHERE t.id = :id AND t.shop_id = :shop'
    );
    $statement->execute(['id' => $ticket_id, 'shop' => $shop]);
    $ticket = $statement->fetch();
    if ($ticket === false) {
        return null;
    }
    // Replies from platform support and from this shop's accounts only
    $statement = get_database_connection()->prepare(
        "SELECT r.id, r.message, r.created_at, a.role AS sender_role, a.display_name_ar AS sender_name_ar, a.display_name_en AS sender_name_en
           FROM support_replies r JOIN accounts a ON a.id = r.account_id
          WHERE r.ticket_id = :id AND (a.role = 'admin' OR a.shop_id = :shop) ORDER BY r.created_at, r.id"
    );
    $statement->execute(['id' => $ticket_id, 'shop' => $shop]);
    return ['ticket' => $ticket, 'replies' => $statement->fetchAll()];
}

/** Opens a ticket for the shop, or for one of its branches. Returns ['ticket_id', 'ticket_number'] or ['error', 'fields']. */
function create_manager_ticket(array $account, array $input): array
{
    $shop = require_manager_support($account);
    $subject = trim((string) ($input['subject'] ?? ''));
    $description = trim((string) ($input['description'] ?? ''));
    $fields = [];
    if ($subject === '') { $fields['subject'] = 'required'; } elseif (mb_strlen($subject) > SUPPORT_SUBJECT_MAX) { $fields['subject'] = 'too_long'; }
    if ($description === '') { $fields['description'] = 'required'; } elseif (mb_strlen($description) > SUPPORT_TEXT_MAX) { $fields['description'] = 'too_long'; }
    $branch = null;
    if (($input['branch_id'] ?? '') !== '' && ($input['branch_id'] ?? null) !== null) {
        $branch = ctype_digit((string) $input['branch_id']) ? (int) $input['branch_id'] : -1;
        $check = get_database_connection()->prepare('SELECT 1 FROM branches WHERE id = :id AND shop_id = :shop');
        $check->execute(['id' => $branch, 'shop' => $shop]);
        if ($check->fetchColumn() === false) {
            $fields['branch_id'] = 'invalid_choice';   // Another shop's branch (or nonsense) is refused
        }
    }
    if ($fields !== []) {
        return ['error' => 'VALIDATION', 'fields' => $fields];
    }
    $number = 'T-' . bin2hex(random_bytes(8));
    $statement = get_database_connection()->prepare(
        'INSERT INTO support_tickets (ticket_number, shop_id, branch_id, account_id, subject, description)
         VALUES (:number, :shop, :branch, :account, :subject, :description) RETURNING id'
    );
    $statement->execute(['number' => $number, 'shop' => $shop, 'branch' => $branch, 'account' => $account['id'], 'subject' => $subject, 'description' => $description]);
    $id = (int) $statement->fetchColumn();
    log_activity($account, 'ticket_created', 'support_ticket', (string) $id, $number);
    notify_support_ticket(['id' => $id, 'shop_id' => $shop, 'subject' => $subject, 'ticket_number' => $number], $account);
    return ['ticket_id' => $id, 'ticket_number' => $number];
}

/** Adds the manager's reply to a ticket of the shop that is not closed. Returns ['status'] or ['error']. */
function add_manager_reply(array $account, int $ticket_id, string $message): array
{
    $shop = require_manager_support($account);
    $message = trim($message);
    if ($message === '') {
        return ['error' => 'VALIDATION', 'fields' => ['message' => 'required']];
    }
    if (mb_strlen($message) > SUPPORT_TEXT_MAX) {
        return ['error' => 'VALIDATION', 'fields' => ['message' => 'too_long']];
    }
    $database = get_database_connection();
    $database->beginTransaction();
    try {
        $statement = $database->prepare('SELECT * FROM support_tickets WHERE id = :id AND shop_id = :shop FOR UPDATE');
        $statement->execute(['id' => $ticket_id, 'shop' => $shop]);
        $ticket = $statement->fetch();
        if ($ticket === false) {
            $database->rollBack();
            return ['error' => 'NOT_FOUND'];
        }
        if ($ticket['status'] === 'closed') {
            $database->rollBack();
            return ['error' => 'TICKET_CLOSED'];
        }
        $insert = $database->prepare('INSERT INTO support_replies (ticket_id, account_id, message) VALUES (:t, :a, :m) RETURNING id');
        $insert->execute(['t' => $ticket_id, 'a' => $account['id'], 'm' => $message]);
        notify_support_reply($ticket, $account, (int) $insert->fetchColumn(), $message);
        $database->prepare('UPDATE support_tickets SET updated_at = now() WHERE id = :id')->execute(['id' => $ticket_id]);
        $database->commit();
    } catch (Throwable $error) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $error;
    }
    log_activity($account, 'support_reply_added', 'support_ticket', (string) $ticket_id, $ticket['ticket_number']);
    return ['status' => $ticket['status']];
}
