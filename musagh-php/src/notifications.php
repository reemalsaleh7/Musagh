<?php
/*
 * In-app notifications (database/migrations/013_notifications.sql): the bell in the top bar and the Support badge.
 *
 * - A row per recipient; read_at is stored per account. Opening the bell does NOT mark anything read: an item is read
 *   when it is opened, when "Mark all as read" is used, or (support) when that ticket's conversation is viewed.
 * - Recipients are chosen on the server by role and shop: shop managers of THAT shop, the platform administrators, or
 *   the account that made a request. The author of a reply or decision is never notified about it.
 * - Every function is a no-op until the migration is applied (notifications_ready), so nothing breaks before it.
 */

require_once __DIR__ . '/database.php';

const NOTIFICATIONS_LIST_LIMIT = 15;

function notifications_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        $ready = get_database_connection()->query("SELECT to_regclass('public.notifications') IS NOT NULL")->fetchColumn() === true;
    }
    return $ready;
}

/** One notification for one recipient (once per dedupe key). */
function notify_account(int $recipient, ?int $shop_id, string $kind, string $ref_type, int $ref_id, array $title, string $body, string $link, string $dedupe): void
{
    if (!notifications_ready()) {
        return;
    }
    get_database_connection()->prepare(
        'INSERT INTO notifications (account_id, shop_id, kind, ref_type, ref_id, title_ar, title_en, body, link, dedupe_key)
         VALUES (:account, :shop, :kind, :ref_type, :ref_id, :ar, :en, :body, :link, :dedupe) ON CONFLICT (dedupe_key) DO NOTHING'
    )->execute(['account' => $recipient, 'shop' => $shop_id, 'kind' => $kind, 'ref_type' => $ref_type, 'ref_id' => $ref_id,
        'ar' => $title[0], 'en' => $title[1], 'body' => mb_substr($body, 0, 160), 'link' => $link, 'dedupe' => $dedupe . ':' . $recipient]);
}

/** Active managers of a shop, except $except (the author). */
function notify_shop_managers(int $shop_id, ?int $except, string $kind, string $ref_type, int $ref_id, array $title, string $body, string $link, string $dedupe): void
{
    if (!notifications_ready()) {
        return;
    }
    $statement = get_database_connection()->prepare("SELECT id FROM accounts WHERE shop_id = :shop AND role = 'manager' AND status = 'active'");
    $statement->execute(['shop' => $shop_id]);
    foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $id) {
        if ((int) $id !== $except) {
            notify_account((int) $id, $shop_id, $kind, $ref_type, $ref_id, $title, $body, $link, $dedupe);
        }
    }
}

/** Active platform administrators, except $except. */
function notify_admins(?int $except, ?int $shop_id, string $kind, string $ref_type, int $ref_id, array $title, string $body, string $link, string $dedupe): void
{
    if (!notifications_ready()) {
        return;
    }
    foreach (get_database_connection()->query("SELECT id FROM accounts WHERE role = 'admin' AND status = 'active'")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        if ((int) $id !== $except) {
            notify_account((int) $id, $shop_id, $kind, $ref_type, $ref_id, $title, $body, $link, $dedupe);
        }
    }
}

/**
 * A reply was added to a support ticket by $author. Notifies the other side: platform support's reply goes to the shop's
 * managers and to the branch account that opened the ticket (if it may still use support); a shop reply goes to the
 * administrators. Never the author.
 */
function notify_support_reply(array $ticket, array $author, int $reply_id, string $message): void
{
    $ticket_id = (int) $ticket['id'];
    $shop_id = (int) $ticket['shop_id'];
    $author_id = (int) $author['id'];
    $dedupe = 'support_reply:' . $reply_id;
    $title = match ($author['role']) {
        'admin' => ['ردّ دعم المنصة على: ' . $ticket['subject'], 'Platform support replied: ' . $ticket['subject']],
        'branch' => ['ردّ الفرع على: ' . $ticket['subject'], 'The branch replied: ' . $ticket['subject']],
        default => ['ردّ مدير المحل على: ' . $ticket['subject'], 'The shop manager replied: ' . $ticket['subject']],
    };
    $shop_link = '/support.php?id=' . $ticket_id . '#reply-' . $reply_id;
    // Platform support (unless it wrote the reply)
    if ($author['role'] !== 'admin') {
        notify_admins($author_id, $shop_id, 'support_reply', 'support_ticket', $ticket_id, $title, $message,
            '/admin-support.php?ticket=' . $ticket_id . '#reply-' . $reply_id, $dedupe);
    }
    // The shop's managers (never the author)
    notify_shop_managers($shop_id, $author_id, 'support_reply', 'support_ticket', $ticket_id, $title, $message, $shop_link, $dedupe);
    // The branch account that opened the ticket, if it may still use support and did not write this reply
    $statement = get_database_connection()->prepare("SELECT id FROM accounts WHERE id = :id AND role = 'branch' AND status = 'active' AND can_use_support AND shop_id = :shop");
    $statement->execute(['id' => $ticket['account_id'], 'shop' => $shop_id]);
    $opener = $statement->fetchColumn();
    if ($opener !== false && (int) $opener !== $author_id) {
        notify_account((int) $opener, $shop_id, 'support_reply', 'support_ticket', $ticket_id, $title, $message, $shop_link, $dedupe);
    }
}

/** A new support ticket: the administrators, and the shop's managers when a branch opened it. */
function notify_support_ticket(array $ticket, array $author): void
{
    $ticket_id = (int) $ticket['id'];
    $dedupe = 'support_ticket:' . $ticket_id;
    notify_admins((int) $author['id'], (int) $ticket['shop_id'], 'support_ticket', 'support_ticket', $ticket_id,
        ['طلب دعم جديد: ' . $ticket['subject'], 'New support request: ' . $ticket['subject']], (string) $ticket['ticket_number'],
        '/admin-support.php?ticket=' . $ticket_id, $dedupe);
    if ($author['role'] === 'branch') {
        notify_shop_managers((int) $ticket['shop_id'], (int) $author['id'], 'support_ticket', 'support_ticket', $ticket_id,
            ['طلب دعم من فرع: ' . $ticket['subject'], 'Support request from a branch: ' . $ticket['subject']], (string) $ticket['ticket_number'],
            '/support.php?id=' . $ticket_id, $dedupe);
    }
}

/* ---------- Reading (always the signed-in account's own rows) ---------- */

function list_notifications(array $account, int $limit = NOTIFICATIONS_LIST_LIMIT): array
{
    if (!notifications_ready()) {
        return [];
    }
    $statement = get_database_connection()->prepare(
        'SELECT id, kind, title_ar, title_en, body, link, created_at, read_at FROM notifications
          WHERE account_id = :account ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min(50, $limit))
    );
    $statement->execute(['account' => $account['id']]);
    return $statement->fetchAll();
}

/** ['unread' => all unread, 'support' => conversations (tickets) with unread replies]. */
function notification_counts(array $account): array
{
    if (!notifications_ready()) {
        return ['unread' => 0, 'support' => 0];
    }
    $statement = get_database_connection()->prepare(
        "SELECT COUNT(*) AS unread,
                COUNT(DISTINCT ref_id) FILTER (WHERE kind = 'support_reply') AS support
           FROM notifications WHERE account_id = :account AND read_at IS NULL"
    );
    $statement->execute(['account' => $account['id']]);
    $row = $statement->fetch();
    return ['unread' => (int) $row['unread'], 'support' => (int) $row['support']];
}

function mark_notification_read(array $account, int $id): ?string
{
    if (!notifications_ready()) {
        return null;
    }
    $statement = get_database_connection()->prepare(
        'UPDATE notifications SET read_at = COALESCE(read_at, now()) WHERE id = :id AND account_id = :account RETURNING link'
    );
    $statement->execute(['id' => $id, 'account' => $account['id']]);
    $link = $statement->fetchColumn();
    return $link === false ? null : (string) $link;
}

function mark_all_notifications_read(array $account): void
{
    if (notifications_ready()) {
        get_database_connection()->prepare('UPDATE notifications SET read_at = now() WHERE account_id = :account AND read_at IS NULL')
            ->execute(['account' => $account['id']]);
    }
}

/** Viewing a ticket's conversation reads its support notifications (for this account only). */
function mark_ticket_notifications_read(array $account, int $ticket_id): void
{
    if (notifications_ready()) {
        get_database_connection()->prepare(
            "UPDATE notifications SET read_at = now()
              WHERE account_id = :account AND ref_type = 'support_ticket' AND ref_id = :ticket AND read_at IS NULL"
        )->execute(['account' => $account['id'], 'ticket' => $ticket_id]);
    }
}

/** A discount or return request from a branch: the shop's managers (the requester is a branch account, never notified). */
function notify_approval_request(int $shop_id, int $requester_id, string $type, int $request_id): void
{
    $title = $type === 'discount' ? ['طلب خصم ينتظر قرارك', 'A discount request is waiting for you'] : ['طلب إرجاع ينتظر قرارك', 'A return request is waiting for you'];
    notify_shop_managers($shop_id, $requester_id, 'approval_request', $type, $request_id, $title, '#' . $request_id,
        '/approvals.php?type=' . $type . '#request-' . $type . '-' . $request_id, 'approval_request:' . $type . ':' . $request_id);
}

/** The manager's decision on a request: the branch account that asked. */
function notify_approval_decision(int $shop_id, int $requester_id, int $decider_id, string $type, int $request_id, bool $approved, string $reason): void
{
    if ($requester_id === $decider_id) {
        return;
    }
    $what = $type === 'discount' ? ['طلب الخصم', 'Discount request'] : ['طلب الإرجاع', 'Return request'];
    $title = $approved ? [$what[0] . ' #' . $request_id . ': تمت الموافقة', $what[1] . ' #' . $request_id . ': approved']
                       : [$what[0] . ' #' . $request_id . ': مرفوض', $what[1] . ' #' . $request_id . ': rejected'];
    notify_account($requester_id, $shop_id, 'approval_decision', $type, $request_id, $title, $reason,
        $type === 'discount' ? '/sales.php' : '/returns.php', 'approval_decision:' . $type . ':' . $request_id);
}
