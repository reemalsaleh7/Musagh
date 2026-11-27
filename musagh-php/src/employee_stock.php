<?php
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/employee_sales.php';

function employee_dispatch(array $account, array $input): array
{
    return employee_mutation($account, 'transfer', 'dispatch', $input, function ($db, $actor, $data) {
        $item = employee_item($db, $actor, employee_id($data['item_id'] ?? 0), true);
        if ($item['status'] !== 'available') {
            employee_fail('ITEM_NOT_AVAILABLE', 409);
        }
        $destination = employee_id($data['to_branch_id'] ?? 0);
        if ($destination === (int) $actor['branch_id']) {
            employee_fail('SAME_BRANCH');
        }
        $statement = $db->prepare('SELECT id FROM branches WHERE id = :id AND shop_id = :shop AND is_active FOR SHARE');
        $statement->execute(['id' => $destination, 'shop' => $actor['shop_id']]);
        if (!$statement->fetchColumn()) {
            employee_fail('NOT_FOUND', 404);
        }
        $id = employee_insert($db, 'transfers', ['shop_id' => $actor['shop_id'], 'item_id' => $item['id'],
            'from_branch_id' => $actor['branch_id'], 'to_branch_id' => $destination, 'dispatched_by' => $actor['id'],
            'note' => employee_text($data, 'note', 1000)]);
        $db->prepare("UPDATE items SET status = 'in_transit' WHERE id = :id")->execute(['id' => $item['id']]);
        employee_item_event($actor, $item, 'item_dispatched');
        log_activity($actor, 'transfer_dispatched', 'transfer', (string) $id);
        return ['transfer_id' => $id, 'status' => 'in_transit'];
    });
}

function employee_receive(array $account, array $input): array
{
    return employee_mutation($account, 'transfer', 'receive', $input, function ($db, $actor, $data) {
        $statement = $db->prepare('SELECT * FROM transfers WHERE id = :id AND shop_id = :shop AND to_branch_id = :branch FOR UPDATE');
        $statement->execute(['id' => employee_id($data['transfer_id'] ?? 0), 'shop' => $actor['shop_id'], 'branch' => $actor['branch_id']]);
        $transfer = $statement->fetch();
        if (!$transfer) {
            employee_fail('NOT_FOUND', 404);
        }
        if ($transfer['status'] !== 'in_transit') {
            employee_fail('TRANSFER_NOT_PENDING', 409);
        }
        $statement = $db->prepare('SELECT * FROM items WHERE id = :id AND shop_id = :shop FOR UPDATE');
        $statement->execute(['id' => $transfer['item_id'], 'shop' => $actor['shop_id']]);
        $item = $statement->fetch();
        if (!$item || $item['status'] !== 'in_transit' || (int) $item['branch_id'] !== (int) $transfer['from_branch_id']) {
            employee_fail('TRANSFER_NOT_PENDING', 409);
        }
        $db->prepare("UPDATE transfers SET status = 'received', received_by = :actor, received_at = now() WHERE id = :id")
            ->execute(['actor' => $actor['id'], 'id' => $transfer['id']]);
        $db->prepare("UPDATE items SET status = 'available', branch_id = :branch WHERE id = :id")
            ->execute(['branch' => $actor['branch_id'], 'id' => $item['id']]);
        employee_item_event($actor, $item, 'item_received');
        log_activity($actor, 'transfer_received', 'transfer', (string) $transfer['id']);
        return ['transfer_id' => (int) $transfer['id'], 'status' => 'received'];
    });
}

/** Only the receiving branch reports problems; the manager resolves them through approvals.php. */
function employee_report_transfer_issue(array $account, array $input): array
{
    return employee_mutation($account, 'transfer', 'transfer_issue', $input, function ($db, $actor, $data) {
        $reason = employee_text($data, 'reason', 500, true);
        $statement = $db->prepare('SELECT * FROM transfers WHERE id = :id AND shop_id = :shop AND to_branch_id = :branch FOR UPDATE');
        $statement->execute(['id' => employee_id($data['transfer_id'] ?? null), 'shop' => $actor['shop_id'], 'branch' => $actor['branch_id']]);
        $transfer = $statement->fetch();
        if (!$transfer) {
            employee_fail('NOT_FOUND', 404);
        }
        if ($transfer['status'] !== 'in_transit') {
            employee_fail('TRANSFER_NOT_PENDING', 409);
        }
        $statement = $db->prepare('SELECT * FROM items WHERE id = :id AND shop_id = :shop FOR UPDATE');
        $statement->execute(['id' => $transfer['item_id'], 'shop' => $actor['shop_id']]);
        $item = $statement->fetch();
        if (!$item || $item['status'] !== 'in_transit' || (int) $item['branch_id'] !== (int) $transfer['from_branch_id']) {
            employee_fail('TRANSFER_NOT_PENDING', 409);
        }
        $db->prepare("UPDATE transfers SET status = 'issue_reported', issue_reason = :reason,
            issue_reported_by = :actor, issue_reported_at = now() WHERE id = :id")
            ->execute(['reason' => $reason, 'actor' => $actor['id'], 'id' => $transfer['id']]);
        employee_item_event($actor, $item, 'item_transfer_issue_reported');
        log_activity($actor, 'transfer_issue_reported', 'transfer', (string) $transfer['id'], $reason);
        return ['transfer_id' => (int) $transfer['id'], 'status' => 'issue_reported'];
    });
}

function employee_support_ticket(PDO $db, array $actor, int $id, bool $lock = false): array
{
    $statement = $db->prepare('SELECT * FROM support_tickets WHERE id = :id AND shop_id = :shop AND branch_id = :branch AND account_id = :actor'
        . ($lock ? ' FOR UPDATE' : ''));
    $statement->execute(['id' => $id, 'shop' => $actor['shop_id'], 'branch' => $actor['branch_id'], 'actor' => $actor['id']]);
    $ticket = $statement->fetch();
    if (!$ticket) {
        employee_fail('NOT_FOUND', 404);
    }
    return $ticket;
}

function employee_reply_support(array $account, array $input): array
{
    return employee_mutation($account, 'use_support', 'support_reply', $input, function ($db, $actor, $data) {
        $ticket = employee_support_ticket($db, $actor, employee_id($data['ticket_id'] ?? null), true);
        if ($ticket['status'] === 'closed') {
            employee_fail('TICKET_CLOSED', 409);
        }
        $message = employee_text($data, 'message', 2000, true);
        $id = employee_insert($db, 'support_replies', ['ticket_id' => $ticket['id'], 'account_id' => $actor['id'],
            'message' => $message]);
        $db->prepare('UPDATE support_tickets SET updated_at = now() WHERE id = :id')->execute(['id' => $ticket['id']]);
        // Like administrator replies: a reply does not silently change the ticket status.
        log_activity($actor, 'support_reply_added', 'support_ticket', (string) $ticket['id'], $ticket['ticket_number']);
        notify_support_reply($ticket, $actor, $id, $message);
        return ['ticket_id' => (int) $ticket['id'], 'reply_id' => $id, 'status' => $ticket['status']];
    });
}

function employee_request_return(array $account, array $input): array
{
    return employee_mutation($account, 'sell', 'return_request', $input, function ($db, $actor, $data) {
        $statement = $db->prepare('SELECT l.*, s.created_at AS sold_at, s.branch_id, s.shop_id
            FROM sale_lines l JOIN sales s ON s.id = l.sale_id
            WHERE l.id = :id AND s.shop_id = :shop AND s.branch_id = :branch FOR UPDATE OF l');
        $statement->execute(['id' => employee_id($data['sale_line_id'] ?? 0), 'shop' => $actor['shop_id'], 'branch' => $actor['branch_id']]);
        $line = $statement->fetch();
        if (!$line) {
            employee_fail('NOT_FOUND', 404);
        }
        $statement = $db->prepare("SELECT id FROM return_requests WHERE sale_line_id = :line AND status IN ('pending', 'approved', 'refunded')");
        $statement->execute(['line' => $line['id']]);
        if ($statement->fetchColumn()) {
            employee_fail('RETURN_EXISTS', 409);
        }
        // Authoritative policy: fixed 72 hours, checked at submission, not at later refund.
        $statement = $db->prepare("SELECT :sold_at::timestamptz + interval '72 hours' >= clock_timestamp()");
        $statement->execute(['sold_at' => $line['sold_at']]);
        if (!$statement->fetchColumn()) {
            employee_fail('RETURN_WINDOW_EXPIRED', 409);
        }
        $item = employee_item($db, $actor, (int) $line['item_id'], true);
        if ($item['status'] !== 'sold') {
            employee_fail('ITEM_NOT_SOLD', 409);
        }
        $id = employee_insert($db, 'return_requests', ['shop_id' => $actor['shop_id'], 'branch_id' => $actor['branch_id'],
            'sale_id' => $line['sale_id'], 'sale_line_id' => $line['id'], 'item_id' => $line['item_id'],
            'reason' => employee_text($data, 'reason', 2000, true), 'paid_fils' => $line['total_fils'], 'requested_by' => $actor['id']]);
        employee_item_event($actor, $item, 'item_return_requested');
        log_activity($actor, 'return_requested', 'return', (string) $id);
        notify_approval_request((int) $actor['shop_id'], (int) $actor['id'], 'return', (int) $id);
        return ['return_id' => $id, 'status' => 'pending', 'paid_fils' => (int) $line['total_fils']];
    });
}

function employee_refund(array $account, array $input): array
{
    return employee_mutation($account, 'sell', 'refund', $input, function ($db, $actor, $data) {
        // The branch's open register session takes this refund (see src/cash_register.php)
        $register_session_id = register_session_for_write($db, $actor);
        $statement = $db->prepare('SELECT * FROM return_requests WHERE id = :id AND shop_id = :shop AND branch_id = :branch FOR UPDATE');
        $statement->execute(['id' => employee_id($data['return_id'] ?? 0), 'shop' => $actor['shop_id'], 'branch' => $actor['branch_id']]);
        $request = $statement->fetch();
        if (!$request) {
            employee_fail('NOT_FOUND', 404);
        }
        if ($request['status'] !== 'approved' || $request['decided_at'] === null
            || !employee_valid_manager($db, $request['decided_by'], (int) $actor['shop_id'])) {
            employee_fail('RETURN_NOT_APPROVED', 409);
        }
        $statement = $db->prepare('SELECT l.*, s.payment_method, s.created_at AS sold_at FROM sale_lines l JOIN sales s ON s.id = l.sale_id
            WHERE l.id = :line AND s.id = :sale AND s.shop_id = :shop AND s.branch_id = :branch FOR UPDATE OF l');
        $statement->execute(['line' => $request['sale_line_id'], 'sale' => $request['sale_id'], 'shop' => $actor['shop_id'], 'branch' => $actor['branch_id']]);
        $line = $statement->fetch();
        if (!$line || (int) $line['item_id'] !== (int) $request['item_id']
            || (int) $line['total_fils'] !== (int) $request['paid_fils']
            || strtotime($request['requested_at']) < strtotime($line['sold_at'])
            || strtotime($request['requested_at']) > strtotime($line['sold_at']) + 72 * 3600) {
            employee_fail('RETURN_INVALID', 409);
        }
        $condition = employee_text($data, 'condition', 30, true);
        if (!in_array($condition, ['good', 'damaged', 'needs_inspection'], true) || ($data['condition_confirmed'] ?? false) !== true) {
            employee_fail('CONDITION_REQUIRED');
        }
        $item = employee_item($db, $actor, (int) $line['item_id'], true);
        if ($item['status'] !== 'sold') {
            employee_fail('ITEM_NOT_SOLD', 409);
        }
        $available = $condition === 'good';
        $db->prepare("UPDATE return_requests SET status = 'refunded', refund_fils = :amount, refund_method = :method,
            item_condition = :condition, restocked = :restocked, refunded_by = :actor, refunded_at = now()"
            . ($register_session_id !== null ? ', register_session_id = :session' : '') . " WHERE id = :id")
            ->execute(['amount' => $line['total_fils'], 'method' => $line['payment_method'], 'condition' => $condition,
                'restocked' => $available ? 't' : 'f', 'actor' => $actor['id'], 'id' => $request['id']]
                + ($register_session_id !== null ? ['session' => $register_session_id] : []));
        $db->prepare('UPDATE items SET status = :status WHERE id = :id')->execute([
            'status' => $available ? 'available' : 'pending_inspection', 'id' => $item['id']]);
        employee_item_event($actor, $item, 'item_refunded');
        log_activity($actor, 'refund_completed', 'return', (string) $request['id']);
        return ['return_id' => (int) $request['id'], 'status' => 'refunded', 'refund_fils' => (int) $line['total_fils']];
    });
}

function employee_create_support(array $account, array $input): array
{
    return employee_mutation($account, 'use_support', 'support_create', $input, function ($db, $actor, $data) {
        $number = 'T-' . bin2hex(random_bytes(8));
        $id = employee_insert($db, 'support_tickets', ['ticket_number' => $number, 'shop_id' => $actor['shop_id'],
            'branch_id' => $actor['branch_id'], 'account_id' => $actor['id'],
            'subject' => employee_text($data, 'subject', 200, true), 'description' => employee_text($data, 'description', 5000, true)]);
        log_activity($actor, 'ticket_created', 'support_ticket', (string) $id, $number);
        notify_support_ticket(['id' => $id, 'shop_id' => $actor['shop_id'], 'subject' => employee_text($data, 'subject', 200, true), 'ticket_number' => $number], $actor);
        return ['ticket_id' => $id, 'ticket_number' => $number, 'status' => 'open'];
    });
}

/** The branch account answers on ITS OWN ticket (not closed). Platform support and the shop's managers are notified. */
function employee_support_reply(array $account, array $input): array
{
    // Keep existing callers compatible; both names share validation, idempotency and notifications.
    return employee_reply_support($account, $input);
}

function employee_support_detail(array $account, int $id): array
{
    $actor = employee_actor($account, 'use_support');
    $db = get_database_connection();
    $statement = $db->prepare('SELECT * FROM support_tickets WHERE id = :id AND shop_id = :shop AND branch_id = :branch AND account_id = :actor');
    $statement->execute(['id' => $id, 'shop' => $actor['shop_id'], 'branch' => $actor['branch_id'], 'actor' => $actor['id']]);
    $ticket = $statement->fetch();
    if (!$ticket) {
        employee_fail('NOT_FOUND', 404);
    }
    $statement = $db->prepare("SELECT r.id, r.message, r.created_at, a.role FROM support_replies r JOIN accounts a ON a.id = r.account_id
        WHERE r.ticket_id = :id AND (a.role = 'admin' OR a.shop_id = :shop) ORDER BY r.created_at, r.id");
    $statement->execute(['id' => $id, 'shop' => $actor['shop_id']]);
    return ['ticket' => $ticket, 'replies' => $statement->fetchAll()];
}

/** Fixed projections and scope for the employee lists; never expose item purchase costs. */
function employee_records(array $account, string $kind, int $page = 1): array
{
    $definitions = [
        'sales' => ['view_invoices', 'sales r', 'r.id, r.invoice_no, r.created_at, r.total_fils', 'r.branch_id = :branch'],
        'returns' => ['sell', 'return_requests r JOIN sales s ON s.id = r.sale_id AND s.shop_id = r.shop_id AND s.branch_id = r.branch_id
            JOIN items i ON i.id = r.item_id AND i.shop_id = r.shop_id',
            'r.*, s.invoice_no, i.code', 'r.branch_id = :branch'],
        'transfers' => ['transfer', 'transfers r JOIN items i ON i.id = r.item_id AND i.shop_id = r.shop_id JOIN branches f ON f.id = r.from_branch_id JOIN branches t ON t.id = r.to_branch_id',
            'r.*, i.code, f.name_ar AS from_name_ar, f.name_en AS from_name_en, t.name_ar AS to_name_ar, t.name_en AS to_name_en',
            '(r.from_branch_id = :branch OR r.to_branch_id = :destination) AND f.shop_id = r.shop_id AND t.shop_id = r.shop_id'],
        'support' => ['use_support', 'support_tickets r', 'r.*', 'r.branch_id = :branch AND r.account_id = :actor'],
    ];
    [$capability, $from, $columns, $scope] = $definitions[$kind] ?? throw new InvalidArgumentException('Unknown employee list');
    $actor = employee_actor($account, $capability);
    $params = ['shop' => $actor['shop_id'], 'branch' => $actor['branch_id']];
    if ($kind === 'transfers') {
        $params['destination'] = $actor['branch_id'];
    }
    if ($kind === 'support') {
        $params['actor'] = $actor['id'];
    }
    $where = 'r.shop_id = :shop AND ' . $scope;
    $count = get_database_connection()->prepare("SELECT count(*) FROM {$from} WHERE {$where}");
    $count->execute($params);
    $pages = max(1, (int) ceil((int) $count->fetchColumn() / 25));
    $page = max(1, min($pages, $page));
    $order = match ($kind) { 'transfers' => 'r.dispatched_at', 'returns' => 'r.requested_at', default => 'r.created_at' };
    $statement = get_database_connection()->prepare("SELECT {$columns} FROM {$from} WHERE {$where} ORDER BY {$order} DESC, r.id DESC LIMIT 25 OFFSET " . (($page - 1) * 25));
    $statement->execute($params);
    return ['rows' => $statement->fetchAll(), 'page' => $page, 'pages' => $pages];
}
