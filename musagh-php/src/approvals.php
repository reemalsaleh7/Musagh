<?php
/*
 * Shop manager approvals (FR08, FR14, FR15, FR22, DR07, DR08): the requests waiting for the
 * manager, and the manager's decisions on them.
 *
 *   discount_approvals  pending -> approved | rejected   (the sale later marks an approval "used")
 *   return_requests     pending -> approved | rejected   (the branch later completes the refund)
 *   transfers           issue_reported -> resolved       (returned to the sending branch, or received)
 *   items               pending_inspection -> available  (after a refunded item was inspected)
 *
 * Requests are CREATED by the branch modules (sales, returns, transfers); this file only reads
 * them and records the manager's decisions.
 *
 * Every decision:
 *   - is limited to the manager's own shop (anything else is "not found"),
 *   - runs in one transaction with the request row locked (SELECT ... FOR UPDATE), and the update
 *     itself is conditional on the state that was checked, so two clicks or two managers can never
 *     decide the same request twice,
 *   - is only allowed on a request that is still waiting,
 *   - is written to the activity log.
 * A discount approval only approves that exact request (its own quote_key, items and amount); the
 * sales module still checks the quote, the items and every sale rule when the sale is completed.
 */

require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/activity.php';
require_once __DIR__ . '/money.php';
require_once __DIR__ . '/cash_register.php';   // sale_void_ready(), the shifts

const APPROVAL_TYPES = ['discount', 'return', 'transfer', 'inspection'];
const APPROVAL_STATUS_FILTERS = ['pending', 'decided', 'all'];
const APPROVAL_LIST_LIMIT = 50;
const APPROVAL_REASON_MAX_LENGTH = 500;

/** A refused decision: an error code for the browser and an HTTP status. */
class ApprovalError extends RuntimeException
{
    public string $error_code;
    public int $http_status;

    public function __construct(string $error_code, int $http_status)
    {
        parent::__construct($error_code);
        $this->error_code = $error_code;
        $this->http_status = $http_status;
    }
}

/* ---------- Reading ---------- */

/** Filters (GET): type, branch (the shop's own only), status (pending by default). */
function read_approval_filters(array $query, array $branches): array
{
    $text = fn ($value) => is_string($value) ? $value : '';
    $branch_id = null;
    $branch = $text($query['branch'] ?? '');
    foreach ($branches as $row) {
        if (ctype_digit($branch) && (int) $row['id'] === (int) $branch) {
            $branch_id = (int) $branch;
        }
    }
    $type = $text($query['type'] ?? '');
    $status = $text($query['status'] ?? '');
    return [
        'type'      => in_array($type, APPROVAL_TYPES, true) ? $type : null,
        'branch_id' => $branch_id,
        'status'    => in_array($status, APPROVAL_STATUS_FILTERS, true) ? $status : 'pending',
    ];
}

/** Requests of each type that wait for the manager (optionally for one branch). */
function count_pending_approvals(int $shop_id, ?int $branch_id = null): array
{
    $params = ['shop_id' => $shop_id];
    $branch = '';
    $transfer_branch = '';
    if ($branch_id !== null) {
        $params['branch_id'] = $branch_id;
        $branch = ' AND branch_id = :branch_id';
        $transfer_branch = ' AND (from_branch_id = :branch_id OR to_branch_id = :branch_id)';
    }
    $statement = get_database_connection()->prepare(
        "SELECT (SELECT COUNT(*) FROM discount_approvals WHERE shop_id = :shop_id AND status = 'pending'{$branch}) AS \"discount\",
                (SELECT COUNT(*) FROM return_requests WHERE shop_id = :shop_id AND status = 'pending'{$branch}) AS \"return\",
                (SELECT COUNT(*) FROM transfers WHERE shop_id = :shop_id AND status = 'issue_reported'{$transfer_branch}) AS \"transfer\",
                (SELECT COUNT(*) FROM items WHERE shop_id = :shop_id AND status = 'pending_inspection'{$branch}) AS \"inspection\""
    );
    $statement->execute($params);
    return array_map('intval', $statement->fetch());
}

/** SQL piece and parameters for the status filter (pending vs. decided states of one type). */
function approval_status_condition(string $column, string $status_filter, array $pending, array $decided): string
{
    $quote = fn (array $values) => implode(', ', array_map(fn ($value) => "'{$value}'", $values));
    if ($status_filter === 'pending') {
        return " AND {$column} IN (" . $quote($pending) . ')';
    }
    if ($status_filter === 'decided') {
        return " AND {$column} IN (" . $quote($decided) . ')';
    }
    return " AND {$column} IN (" . $quote(array_merge($pending, $decided)) . ')';
}

function fetch_approval_rows(string $sql, array $params): array
{
    $statement = get_database_connection()->prepare($sql);
    $statement->execute($params);
    return $statement->fetchAll();
}

/** Discount requests, with the branch limit, the people involved and the requested items. */
function list_discount_requests(int $shop_id, array $filters): array
{
    $params = ['shop_id' => $shop_id];
    $where = 'd.shop_id = :shop_id' . approval_status_condition('d.status', $filters['status'], ['pending'], ['approved', 'rejected', 'used', 'superseded']);
    if ($filters['branch_id'] !== null) {
        $where .= ' AND d.branch_id = :branch_id';
        $params['branch_id'] = $filters['branch_id'];
    }
    $rows = fetch_approval_rows(
        "SELECT d.id, d.branch_id, d.item_ids, d.subtotal_fils, d.discount_fils, d.note, d.status, d.requested_at,
                d.decided_at, d.decision_reason, b.name_ar AS branch_name_ar, b.name_en AS branch_name_en,
                b.discount_limit_bp, b.is_active AS branch_is_active,
                r.display_name_ar AS requester_name_ar, r.display_name_en AS requester_name_en,
                m.display_name_ar AS decider_name_ar, m.display_name_en AS decider_name_en
           FROM discount_approvals d
           JOIN branches b ON b.id = d.branch_id
           LEFT JOIN accounts r ON r.id = d.requested_by
           LEFT JOIN accounts m ON m.id = d.decided_by
          WHERE {$where}
          ORDER BY CASE WHEN d.status = 'pending' THEN 0 ELSE 1 END, d.requested_at DESC, d.id DESC
          LIMIT " . APPROVAL_LIST_LIMIT,
        $params
    );

    // The requested items, read in one query (only items of this shop)
    $ids = [];
    foreach ($rows as $index => $row) {
        $rows[$index]['item_id_list'] = array_map('intval', array_filter(explode(',', trim((string) $row['item_ids'], '{}')), 'strlen'));
        $ids = array_merge($ids, $rows[$index]['item_id_list']);
    }
    $items = [];
    if ($ids !== []) {
        foreach (fetch_approval_rows(
            'SELECT id, code, karat, weight_mg, status, branch_id, photo_path, description_ar, description_en FROM items WHERE shop_id = :shop_id AND id = ANY(CAST(:ids AS bigint[]))',
            ['shop_id' => $shop_id, 'ids' => '{' . implode(',', array_unique($ids)) . '}']
        ) as $item) {
            $items[(int) $item['id']] = $item;
        }
    }
    foreach ($rows as $index => $row) {
        $rows[$index]['items'] = array_values(array_filter(array_map(fn ($id) => $items[$id] ?? null, $row['item_id_list'])));
        $rows[$index]['items_ready'] = count($rows[$index]['items']) === count($row['item_id_list'])
            && array_reduce($rows[$index]['items'], fn ($ok, $item) => $ok && $item['status'] === 'available'
                && (int) $item['branch_id'] === (int) $row['branch_id'], true);
    }
    return $rows;
}

/** Return requests with their invoice, sold line and the item's current state. */
function list_return_requests(int $shop_id, array $filters): array
{
    $params = ['shop_id' => $shop_id];
    $where = 'r.shop_id = :shop_id' . approval_status_condition('r.status', $filters['status'], ['pending'], ['approved', 'rejected', 'refunded']);
    if ($filters['branch_id'] !== null) {
        $where .= ' AND r.branch_id = :branch_id';
        $params['branch_id'] = $filters['branch_id'];
    }
    return fetch_approval_rows(
        "SELECT r.id, r.branch_id, r.reason, r.paid_fils, r.status, r.requested_at, r.decided_at, r.decision_reason,
                r.refund_fils, r.refunded_at, r.item_condition,
                s.invoice_no, s.created_at AS sold_at, l.item_code, l.karat, l.weight_mg,
                i.status AS item_status, i.id AS item_id, i.photo_path, l.description_ar AS item_description_ar, l.description_en AS item_description_en,
                b.name_ar AS branch_name_ar, b.name_en AS branch_name_en,
                q.display_name_ar AS requester_name_ar, q.display_name_en AS requester_name_en,
                m.display_name_ar AS decider_name_ar, m.display_name_en AS decider_name_en
           FROM return_requests r
           JOIN sales s ON s.id = r.sale_id
           JOIN sale_lines l ON l.id = r.sale_line_id
           JOIN items i ON i.id = r.item_id
           JOIN branches b ON b.id = r.branch_id
           LEFT JOIN accounts q ON q.id = r.requested_by
           LEFT JOIN accounts m ON m.id = r.decided_by
          WHERE {$where}
          ORDER BY CASE WHEN r.status = 'pending' THEN 0 ELSE 1 END, r.requested_at DESC, r.id DESC
          LIMIT " . APPROVAL_LIST_LIMIT,
        $params
    );
}

/** Transfers with a reported issue (waiting) or already resolved (history). */
function list_transfer_issues(int $shop_id, array $filters): array
{
    $params = ['shop_id' => $shop_id];
    $where = 't.shop_id = :shop_id' . approval_status_condition('t.status', $filters['status'], ['issue_reported'], ['resolved']);
    if ($filters['branch_id'] !== null) {
        $where .= ' AND (t.from_branch_id = :branch_id OR t.to_branch_id = :branch_id)';
        $params['branch_id'] = $filters['branch_id'];
    }
    return fetch_approval_rows(
        "SELECT t.id, t.status, t.note, t.dispatched_at, t.issue_reason, t.issue_reported_at, t.resolution_outcome,
                t.resolution_note, t.resolved_at, i.code AS item_code, i.karat, i.weight_mg, i.status AS item_status,
                i.id AS item_id, i.photo_path, i.description_ar AS item_description_ar, i.description_en AS item_description_en,
                fb.name_ar AS from_name_ar, fb.name_en AS from_name_en, fb.is_active AS from_is_active,
                tb.name_ar AS to_name_ar, tb.name_en AS to_name_en, tb.is_active AS to_is_active,
                d.display_name_ar AS dispatcher_name_ar, d.display_name_en AS dispatcher_name_en,
                ir.display_name_ar AS reporter_name_ar, ir.display_name_en AS reporter_name_en,
                m.display_name_ar AS decider_name_ar, m.display_name_en AS decider_name_en
           FROM transfers t
           JOIN items i ON i.id = t.item_id
           JOIN branches fb ON fb.id = t.from_branch_id
           JOIN branches tb ON tb.id = t.to_branch_id
           LEFT JOIN accounts d ON d.id = t.dispatched_by
           LEFT JOIN accounts ir ON ir.id = t.issue_reported_by
           LEFT JOIN accounts m ON m.id = t.resolved_by
          WHERE {$where}
          ORDER BY CASE WHEN t.status = 'issue_reported' THEN 0 ELSE 1 END, COALESCE(t.issue_reported_at, t.dispatched_at) DESC, t.id DESC
          LIMIT " . APPROVAL_LIST_LIMIT,
        $params
    );
}

/** Items waiting for inspection (with their latest refund), or released ones (from the activity log). */
function list_inspection_items(int $shop_id, array $filters): array
{
    $rows = [];
    $params = ['shop_id' => $shop_id];
    $branch = '';
    if ($filters['branch_id'] !== null) {
        $branch = ' AND i.branch_id = :branch_id';
        $params['branch_id'] = $filters['branch_id'];
    }
    if ($filters['status'] !== 'decided') {
        $rows = fetch_approval_rows(
            "SELECT i.id, i.code, i.karat, i.weight_mg, i.status, i.photo_path, i.description_ar, i.description_en, 'pending' AS state, NULL AS released_at, NULL AS release_note,
                    b.name_ar AS branch_name_ar, b.name_en AS branch_name_en, b.is_active AS branch_is_active,
                    rr.reason AS return_reason, rr.item_condition, rr.refunded_at,
                    NULL AS decider_name_ar, NULL AS decider_name_en
               FROM items i
               JOIN branches b ON b.id = i.branch_id
               LEFT JOIN LATERAL (SELECT reason, item_condition, refunded_at FROM return_requests
                                   WHERE item_id = i.id AND status = 'refunded' ORDER BY refunded_at DESC NULLS LAST, id DESC LIMIT 1) rr ON true
              WHERE i.shop_id = :shop_id AND i.status = 'pending_inspection'{$branch}
              ORDER BY rr.refunded_at ASC NULLS LAST, i.id
              LIMIT " . APPROVAL_LIST_LIMIT,
            $params
        );
    }
    if ($filters['status'] !== 'pending') {
        $log_branch = $filters['branch_id'] === null ? '' : ' AND l.branch_id = :branch_id';
        $rows = array_merge($rows, fetch_approval_rows(
            "SELECT i.id, i.code, i.karat, i.weight_mg, i.status, i.photo_path, i.description_ar, i.description_en, 'released' AS state, l.created_at AS released_at, l.details AS release_note,
                    b.name_ar AS branch_name_ar, b.name_en AS branch_name_en, b.is_active AS branch_is_active,
                    NULL AS return_reason, NULL AS item_condition, NULL AS refunded_at,
                    m.display_name_ar AS decider_name_ar, m.display_name_en AS decider_name_en
               FROM activity_log l
               JOIN items i ON i.id::text = l.record_id AND i.shop_id = l.shop_id   -- text compare: other events use non-numeric ids
               JOIN branches b ON b.id = i.branch_id
               LEFT JOIN accounts m ON m.id = l.account_id
              WHERE l.shop_id = :shop_id AND l.action = 'item_released' AND l.record_type = 'item'{$log_branch}
              ORDER BY l.created_at DESC, l.id DESC
              LIMIT " . APPROVAL_LIST_LIMIT,
            $params
        ));
    }
    return $rows;
}

/* ---------- Deciding ---------- */

/** Runs a decision in one transaction; any ApprovalError rolls everything back. */
function run_approval_transaction(callable $work)
{
    $database = get_database_connection();
    $database->beginTransaction();
    try {
        $result = $work($database);
        $database->commit();
        return $result;
    } catch (Throwable $error) {
        $database->rollBack();
        throw $error;
    }
}

/** Locks one row of the manager's shop, or refuses with NOT_FOUND (also for other shops' rows). */
function lock_shop_row(PDO $database, string $sql, int $id, int $shop_id): array
{
    $statement = $database->prepare($sql);
    $statement->execute(['id' => $id, 'shop_id' => $shop_id]);
    $row = $statement->fetch();
    if ($row === false) {
        throw new ApprovalError('NOT_FOUND', 404);
    }
    return $row;
}

/** Runs an UPDATE that must change exactly one row (the state it checks was locked above). */
function update_exactly_one(PDO $database, string $sql, array $params): void
{
    $statement = $database->prepare($sql);
    $statement->execute($params);
    if ($statement->rowCount() !== 1) {
        throw new ApprovalError('ALREADY_DECIDED', 409);
    }
}

/**
 * Approves or rejects a discount request. A reason is required to reject.
 * Approving checks the request still makes sense: a positive discount not above the subtotal,
 * an active branch, and every requested item still available in that branch.
 */
/** True once migration 011 allows the 'superseded' status (before that, nothing is marked). */
function discount_superseded_ready(PDO $database): bool
{
    static $ready = null;
    if ($ready === null) {
        $ready = str_contains((string) $database->query(
            "SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname = 'discount_approvals_status_check'")->fetchColumn(), 'superseded');
    }
    return $ready;
}

/**
 * Marks the PENDING discount requests for one item of one branch as replaced (the item was scanned again, or a newer
 * request for it was sent): the manager can no longer act on them. $keep_id: a request that must stay as it is.
 * Returns how many were replaced.
 */
function supersede_discount_requests(PDO $database, int $shop_id, int $branch_id, int $item_id, ?int $keep_id = null): int
{
    if (!discount_superseded_ready($database)) {
        return 0;
    }
    $statement = $database->prepare("UPDATE discount_approvals SET status = 'superseded', superseded_at = now()
        WHERE shop_id = :shop AND branch_id = :branch AND status = 'pending' AND :item = ANY(item_ids) AND id <> :keep");
    $statement->execute(['shop' => $shop_id, 'branch' => $branch_id, 'item' => $item_id, 'keep' => $keep_id ?? 0]);
    return $statement->rowCount();
}

function decide_discount_request(array $manager, int $request_id, bool $approve, string $reason): array
{
    if (!$approve && $reason === '') {
        throw new ApprovalError('REASON_REQUIRED', 422);
    }
    return run_approval_transaction(function (PDO $database) use ($manager, $request_id, $approve, $reason) {
        $request = lock_shop_row($database,
            'SELECT d.*, b.is_active AS branch_is_active, b.discount_limit_bp FROM discount_approvals d JOIN branches b ON b.id = d.branch_id
              WHERE d.id = :id AND d.shop_id = :shop_id FOR UPDATE OF d', $request_id, (int) $manager['shop_id']);
        if ($request['status'] === 'superseded') {
            throw new ApprovalError('REQUEST_REPLACED', 409);   // The item was scanned again or a newer request replaced it
        }
        if ($request['status'] !== 'pending') {
            throw new ApprovalError('ALREADY_DECIDED', 409);
        }
        if ($approve) {
            if ((int) $request['discount_fils'] <= 0 || (int) $request['discount_fils'] > (int) $request['subtotal_fils']) {
                throw new ApprovalError('DISCOUNT_EXCEEDS_SUBTOTAL', 409);
            }
            if (!$request['branch_is_active']) {
                throw new ApprovalError('BRANCH_INACTIVE', 409);
            }
            $ids = array_map('intval', array_filter(explode(',', trim((string) $request['item_ids'], '{}')), 'strlen'));
            $ready = $database->prepare(
                "SELECT COUNT(*) FROM items WHERE id = ANY(CAST(:ids AS bigint[])) AND shop_id = :shop_id
                    AND branch_id = :branch_id AND status = 'available'"
            );
            $ready->execute(['ids' => '{' . implode(',', $ids) . '}', 'shop_id' => $manager['shop_id'], 'branch_id' => $request['branch_id']]);
            if ($ids === [] || (int) $ready->fetchColumn() !== count(array_unique($ids))) {
                throw new ApprovalError('ITEM_NOT_AVAILABLE', 409);
            }
        }
        $status = $approve ? 'approved' : 'rejected';
        update_exactly_one($database,
            "UPDATE discount_approvals SET status = :status, decided_by = :by, decided_at = now(), decision_reason = :reason
              WHERE id = :id AND status = 'pending'",
            ['status' => $status, 'by' => $manager['id'], 'reason' => $reason === '' ? null : $reason, 'id' => $request_id]);

        $percent = (int) $request['subtotal_fils'] > 0
            ? number_format((int) $request['discount_fils'] * 100 / (int) $request['subtotal_fils'], 2, '.', '') : '0';
        notify_approval_decision((int) $manager['shop_id'], (int) $request['requested_by'], (int) $manager['id'], 'discount', $request_id, $approve, $reason);
        log_activity(['branch_id' => (int) $request['branch_id']] + $manager, 'discount_' . $status, 'discount', (string) $request_id,
            format_fils_as_bhd((int) $request['discount_fils']) . ' BHD (' . $percent . '%)' . ($reason === '' ? '' : ' · ' . $reason));
        return ['id' => $request_id, 'status' => $status];
    });
}

/**
 * Approves or rejects a return request. A reason is required either way.
 * Approving requires the sold item to still be sold (not already back in stock).
 */
function decide_return_request(array $manager, int $request_id, bool $approve, string $reason): array
{
    if ($reason === '') {
        throw new ApprovalError('REASON_REQUIRED', 422);
    }
    return run_approval_transaction(function (PDO $database) use ($manager, $request_id, $approve, $reason) {
        $request = lock_shop_row($database,
            'SELECT r.*, s.invoice_no, s.shop_id AS sale_shop_id, l.item_code FROM return_requests r
               JOIN sales s ON s.id = r.sale_id JOIN sale_lines l ON l.id = r.sale_line_id
              WHERE r.id = :id AND r.shop_id = :shop_id FOR UPDATE OF r', $request_id, (int) $manager['shop_id']);
        if ($request['status'] !== 'pending') {
            throw new ApprovalError('ALREADY_DECIDED', 409);
        }
        if ($approve) {
            $item = $database->prepare('SELECT status FROM items WHERE id = :id AND shop_id = :shop_id FOR UPDATE');
            $item->execute(['id' => $request['item_id'], 'shop_id' => $manager['shop_id']]);
            if ((int) $request['sale_shop_id'] !== (int) $manager['shop_id'] || $item->fetchColumn() !== 'sold') {
                throw new ApprovalError('ITEM_NOT_SOLD', 409);
            }
        }
        $status = $approve ? 'approved' : 'rejected';
        update_exactly_one($database,
            "UPDATE return_requests SET status = :status, decided_by = :by, decided_at = now(), decision_reason = :reason
              WHERE id = :id AND status = 'pending'",
            ['status' => $status, 'by' => $manager['id'], 'reason' => $reason, 'id' => $request_id]);
        notify_approval_decision((int) $manager['shop_id'], (int) $request['requested_by'], (int) $manager['id'], 'return', $request_id, $approve, $reason);
        log_activity(['branch_id' => (int) $request['branch_id']] + $manager, 'return_' . $status, 'return', (string) $request_id,
            $request['invoice_no'] . ' · ' . $request['item_code'] . ' · ' . $reason);
        return ['id' => $request_id, 'status' => $status];
    });
}

/**
 * Resolves a transfer with a reported issue. A note is required.
 *   returned_to_source: the item goes back to the sending branch, available.
 *   received:           the item is accepted by the receiving branch, available there.
 */
function resolve_transfer_issue(array $manager, int $transfer_id, string $outcome, string $note): array
{
    if (!in_array($outcome, ['returned_to_source', 'received'], true)) {
        throw new ApprovalError('VALIDATION', 422);
    }
    if ($note === '') {
        throw new ApprovalError('REASON_REQUIRED', 422);
    }
    return run_approval_transaction(function (PDO $database) use ($manager, $transfer_id, $outcome, $note) {
        $transfer = lock_shop_row($database,
            'SELECT t.*, i.code AS item_code, fb.is_active AS from_is_active, tb.is_active AS to_is_active
               FROM transfers t JOIN items i ON i.id = t.item_id
               JOIN branches fb ON fb.id = t.from_branch_id JOIN branches tb ON tb.id = t.to_branch_id
              WHERE t.id = :id AND t.shop_id = :shop_id FOR UPDATE OF t', $transfer_id, (int) $manager['shop_id']);
        if ($transfer['status'] !== 'issue_reported') {
            throw new ApprovalError('TRANSFER_NOT_PENDING', 409);
        }
        $item = $database->prepare('SELECT status FROM items WHERE id = :id AND shop_id = :shop_id FOR UPDATE');
        $item->execute(['id' => $transfer['item_id'], 'shop_id' => $manager['shop_id']]);
        if ($item->fetchColumn() !== 'in_transit') {
            throw new ApprovalError('TRANSFER_STATE_MISMATCH', 409);
        }
        $destination = $outcome === 'returned_to_source' ? (int) $transfer['from_branch_id'] : (int) $transfer['to_branch_id'];
        if (!($outcome === 'returned_to_source' ? $transfer['from_is_active'] : $transfer['to_is_active'])) {
            throw new ApprovalError('BRANCH_INACTIVE', 409);
        }

        update_exactly_one($database,
            "UPDATE items SET status = 'available', branch_id = :branch_id WHERE id = :id AND status = 'in_transit'",
            ['branch_id' => $destination, 'id' => $transfer['item_id']]);
        update_exactly_one($database,
            "UPDATE transfers SET status = 'resolved', resolution_outcome = :outcome, resolution_note = :note,
                    resolved_by = :by, resolved_at = now()
              WHERE id = :id AND status = 'issue_reported'",
            ['outcome' => $outcome, 'note' => $note, 'by' => $manager['id'], 'id' => $transfer_id]);
        log_activity(['branch_id' => $destination] + $manager, 'transfer_resolved', 'transfer', (string) $transfer_id,
            $transfer['item_code'] . ' · ' . $outcome . ' · ' . $note);
        return ['id' => $transfer_id, 'status' => 'resolved', 'outcome' => $outcome];
    });
}

/**
 * Releases an inspected item back to available stock. A note (the inspection result) is required.
 * Only for an item waiting for inspection, in an active branch, and not part of an open transfer.
 */
function release_inspected_item(array $manager, int $item_id, string $note): array
{
    if ($note === '') {
        throw new ApprovalError('REASON_REQUIRED', 422);
    }
    return run_approval_transaction(function (PDO $database) use ($manager, $item_id, $note) {
        $item = lock_shop_row($database,
            'SELECT i.*, b.is_active AS branch_is_active FROM items i JOIN branches b ON b.id = i.branch_id
              WHERE i.id = :id AND i.shop_id = :shop_id FOR UPDATE OF i', $item_id, (int) $manager['shop_id']);
        if ($item['status'] !== 'pending_inspection') {
            throw new ApprovalError('ITEM_NOT_IN_INSPECTION', 409);
        }
        if (!$item['branch_is_active']) {
            throw new ApprovalError('BRANCH_INACTIVE', 409);
        }
        $open = $database->prepare("SELECT COUNT(*) FROM transfers WHERE item_id = :id AND status IN ('in_transit', 'issue_reported')");
        $open->execute(['id' => $item_id]);
        if ((int) $open->fetchColumn() > 0) {
            throw new ApprovalError('ITEM_IN_TRANSFER', 409);
        }
        update_exactly_one($database,
            "UPDATE items SET status = 'available' WHERE id = :id AND status = 'pending_inspection'", ['id' => $item_id]);
        log_activity(['branch_id' => (int) $item['branch_id']] + $manager, 'item_released', 'item', (string) $item_id,
            $item['code'] . ' · ' . $note);
        return ['id' => $item_id, 'status' => 'available'];
    });
}

/* ---------- Customer return, started by the manager from a sold item ---------- */

/** The return request of the item's last sale that is still open (pending / approved), or null. */
function open_return_for_item(int $shop_id, int $item_id): ?array
{
    $statement = get_database_connection()->prepare(
        "SELECT r.id, r.status, r.reason, r.requested_at, r.decided_at, r.branch_id FROM return_requests r
          WHERE r.shop_id = :shop AND r.item_id = :item AND r.status IN ('pending', 'approved') ORDER BY r.id DESC LIMIT 1");
    $statement->execute(['shop' => $shop_id, 'item' => $item_id]);
    return $statement->fetch() ?: null;
}

/**
 * A CUSTOMER RETURN of a sold item, started by the manager through the existing return path: the customer brings the
 * item back and the original amount is refunded (a real payout). The request is created already approved by this
 * manager with the reason; the sale's branch completes it (returns.php: refund from its open register, item condition;
 * a good item becomes available, any other goes to inspection). Same rules as a branch request: one open or completed
 * return per sold line, within 72 hours of the sale, the branch active. Logged and notified to the branch.
 * (An item marked sold BY MISTAKE is not a return: see "Correct the item status" below.)
 */
function manager_start_return(array $manager, int $item_id, string $reason): array
{
    if ($reason === '') {
        throw new ApprovalError('REASON_REQUIRED', 422);
    }
    $result = run_approval_transaction(function (PDO $database) use ($manager, $item_id, $reason) {
        $item = lock_shop_row($database, 'SELECT i.* FROM items i WHERE i.id = :id AND i.shop_id = :shop_id FOR UPDATE OF i', $item_id, (int) $manager['shop_id']);
        if ($item['status'] !== 'sold') {
            throw new ApprovalError('ITEM_NOT_SOLD', 409);
        }
        $line = item_open_sale_line($database, (int) $manager['shop_id'], $item_id, true);
        if ($line === null) {
            throw new ApprovalError('NO_SALE_LINKED', 409);   // nothing was sold: correct the status instead
        }
        $statement = $database->prepare("SELECT status FROM return_requests WHERE sale_line_id = :line AND status IN ('pending', 'approved', 'refunded')");
        $statement->execute(['line' => $line['id']]);
        $existing = $statement->fetchColumn();
        if ($existing === 'pending') {
            throw new ApprovalError('RETURN_PENDING', 409);     // the branch already asked: decide it in Approvals
        }
        if ($existing !== false) {
            throw new ApprovalError('RETURN_EXISTS', 409);
        }
        if (!$line['in_window']) {
            throw new ApprovalError('RETURN_WINDOW_EXPIRED', 409);
        }
        if (!$line['branch_is_active']) {
            throw new ApprovalError('BRANCH_INACTIVE', 409);
        }
        $text = 'مرتجع من العميل / Customer return: ' . $reason;
        $statement = $database->prepare(
            "INSERT INTO return_requests (shop_id, branch_id, sale_id, sale_line_id, item_id, reason, paid_fils, status,
                    requested_by, decided_by, decided_at, decision_reason)
             VALUES (:shop, :branch, :sale, :line, :item, :reason, :paid, 'approved', :by, :by, now(), :decision) RETURNING id");
        $statement->execute(['shop' => $manager['shop_id'], 'branch' => $line['branch_id'], 'sale' => $line['sale_id'], 'line' => $line['id'],
            'item' => $item_id, 'reason' => $text, 'paid' => $line['total_fils'], 'by' => $manager['id'],
            'decision' => 'بدأه المدير من تفاصيل القطعة / Started by the manager from the item details · ' . $reason]);
        $request_id = (int) $statement->fetchColumn();
        $context = ['branch_id' => (int) $line['branch_id']] + $manager;
        log_activity($context, 'item_return_requested', 'item', (string) $item_id, $item['code']);   // the item's history
        log_activity($context, 'return_requested', 'return', (string) $request_id, $line['invoice_no'] . ' · ' . $line['item_code'] . ' · ' . $text);
        log_activity($context, 'return_approved', 'return', (string) $request_id, $line['invoice_no'] . ' · ' . $line['item_code'] . ' · ' . $reason);
        return ['id' => $request_id, 'status' => 'approved', 'branch_id' => (int) $line['branch_id'],
            'invoice_no' => $line['invoice_no'], 'item_code' => $line['item_code'], 'paid_fils' => (int) $line['total_fils']];
    });
    // The sale's branch completes it: its sellers are told (after the commit)
    $sellers = get_database_connection()->prepare(
        "SELECT id FROM accounts WHERE shop_id = :shop AND branch_id = :branch AND role = 'branch' AND status = 'active' AND can_sell");
    $sellers->execute(['shop' => $manager['shop_id'], 'branch' => $result['branch_id']]);
    foreach ($sellers->fetchAll(PDO::FETCH_COLUMN) as $seller) {
        notify_account((int) $seller, (int) $manager['shop_id'], 'approval_decision', 'return', $result['id'],
            ['إرجاع معتمد #' . $result['id'] . ': أكمل رد المبلغ', 'Approved return #' . $result['id'] . ': complete the refund'],
            $result['invoice_no'] . ' · ' . $result['item_code'], '/returns.php#return-' . $result['id'], 'manager_return:' . $result['id']);
    }
    return $result;
}

/* ---------- Correct the item status: an item marked "sold" by mistake (not a customer return) ---------- */

/**
 * The item's last sale line that is still in force (no completed return or cancellation of it), with its sale, or null.
 * in_window: within the 72 hours of the return policy (used by returns only, never by the status correction).
 */
function item_open_sale_line(PDO $database, int $shop_id, int $item_id, bool $lock = false): ?array
{
    $statement = $database->prepare(
        "SELECT l.id, l.sale_id, l.total_fils, l.item_code, s.invoice_no, s.branch_id, s.created_at AS sold_at, s.payment_method,
                s.register_session_id, b.is_active AS branch_is_active, b.name_ar AS branch_name_ar, b.name_en AS branch_name_en,
                s.created_at + interval '72 hours' >= clock_timestamp() AS in_window,
                rs.status AS shift_status
           FROM sale_lines l JOIN sales s ON s.id = l.sale_id JOIN branches b ON b.id = s.branch_id
           LEFT JOIN cash_register_sessions rs ON rs.id = s.register_session_id
          WHERE l.item_id = :item AND s.shop_id = :shop
            AND NOT EXISTS (SELECT 1 FROM return_requests r WHERE r.sale_line_id = l.id AND r.status = 'refunded')
          ORDER BY s.created_at DESC, l.id DESC LIMIT 1" . ($lock ? ' FOR UPDATE OF l' : ''));
    $statement->execute(['item' => $item_id, 'shop' => $shop_id]);
    $line = $statement->fetch();
    return $line ?: null;
}

/**
 * Corrects an item that is "sold" by mistake (manager only, reason optional, no 72-hour limit), after the manager
 * confirmed the item is physically in its branch. Two cases, never mixed:
 *   - no sale in force for the item (it was never really sold): it becomes available again. Nothing else changes:
 *     no return, no refund, no register movement.
 *   - a sale (invoice) in force: only by cancelling that sale record (the line in $sale_line_id must be the one shown to
 *     the manager). It is NOT a refund and no money is assumed to go back to anyone: a cancellation row (kind 'void',
 *     migration 017) takes the line off the sales; the invoice stays in the history, marked as cancelled. Register:
 *       sale in a shift that is still OPEN  -> taken off that shift's sales (expected cash right, no payout recorded);
 *       sale in a CLOSED shift or no shift  -> the register is not touched (a closed shift's count and review stay as
 *                                              recorded; its difference is explained in the closing review).
 *     A return or cancellation already waiting for the line must be finished (or rejected) first.
 * The old and new status, the reason (when given) and (for a sale) the invoice are written to the activity log.
 */
function correct_item_status(array $manager, int $item_id, string $reason, bool $confirmed_present, ?int $sale_line_id): array
{
    $note = $reason === '' ? '' : ' · ' . $reason;   // the reason is optional
    if (!$confirmed_present) {
        throw new ApprovalError('PRESENCE_NOT_CONFIRMED', 422);
    }
    return run_approval_transaction(function (PDO $database) use ($manager, $item_id, $reason, $note, $sale_line_id) {
        $item = lock_shop_row($database,
            'SELECT i.*, b.is_active AS branch_is_active FROM items i JOIN branches b ON b.id = i.branch_id
              WHERE i.id = :id AND i.shop_id = :shop_id FOR UPDATE OF i', $item_id, (int) $manager['shop_id']);
        if ($item['status'] !== 'sold') {
            throw new ApprovalError('ITEM_NOT_SOLD', 409);
        }
        if (!$item['branch_is_active']) {
            throw new ApprovalError('BRANCH_INACTIVE', 409);
        }
        $line = item_open_sale_line($database, (int) $manager['shop_id'], $item_id, true);
        $context = ['branch_id' => (int) $item['branch_id']] + $manager;
        if ($line === null) {
            if ($sale_line_id !== null) {
                throw new ApprovalError('SALE_CHANGED', 409);   // the page showed a sale that is no longer in force
            }
            update_exactly_one($database, "UPDATE items SET status = 'available' WHERE id = :id AND status = 'sold'", ['id' => $item_id]);
            log_activity($context, 'item_status_corrected', 'item', (string) $item_id, $item['code'] . ' · sold → available' . $note);
            return ['id' => $item_id, 'status' => 'available', 'sale_cancelled' => false];
        }
        // A sale in force: cancel that sale record (never just change the status)
        if ($sale_line_id === null || $sale_line_id !== (int) $line['id']) {
            throw new ApprovalError('SALE_LINKED', 409);
        }
        if (!sale_void_ready()) {
            throw new ApprovalError('VOID_UNAVAILABLE', 503);   // migration 017 not applied yet
        }
        $statement = $database->prepare("SELECT status FROM return_requests WHERE sale_line_id = :line AND status IN ('pending', 'approved') FOR UPDATE");
        $statement->execute(['line' => $line['id']]);
        if ($statement->fetchColumn() !== false) {
            throw new ApprovalError('RETURN_PENDING', 409);
        }
        $open_shift = $line['register_session_id'] !== null && $line['shift_status'] === 'open';
        $text = 'تصحيح حالة القطعة: إلغاء تسجيل بيع بالخطأ / Item status correction: sale recorded by mistake cancelled' . ($reason === '' ? '' : ': ' . $reason);
        $statement = $database->prepare(
            "INSERT INTO return_requests (shop_id, branch_id, sale_id, sale_line_id, item_id, reason, paid_fils, status, kind,
                    requested_by, decided_by, decided_at, decision_reason, refund_fils, refund_method, item_condition, restocked,
                    refunded_by, refunded_at, register_session_id)
             VALUES (:shop, :branch, :sale, :line, :item, :reason, :paid, 'refunded', 'void',
                    :by, :by, now(), :decision, :paid, NULL, 'good', TRUE, :by, now(), :session) RETURNING id");
        $statement->execute(['shop' => $manager['shop_id'], 'branch' => $line['branch_id'], 'sale' => $line['sale_id'], 'line' => $line['id'],
            'item' => $item_id, 'reason' => $text, 'paid' => $line['total_fils'], 'by' => $manager['id'],
            'decision' => 'تأكد المدير من وجود القطعة في الفرع / The manager confirmed the item is in the branch',
            'session' => $open_shift ? (int) $line['register_session_id'] : null]);
        $void_id = (int) $statement->fetchColumn();
        update_exactly_one($database, "UPDATE items SET status = 'available' WHERE id = :id AND status = 'sold'", ['id' => $item_id]);
        log_activity($context, 'item_status_corrected', 'item', (string) $item_id,
            $item['code'] . ' · sold → available · ' . $line['invoice_no'] . $note);
        log_activity(['branch_id' => (int) $line['branch_id']] + $manager, 'sale_voided', 'return', (string) $void_id,
            $line['invoice_no'] . ' · ' . $line['item_code'] . ' · ' . ($open_shift ? 'open shift' : 'register not changed') . $note);
        return ['id' => $item_id, 'status' => 'available', 'sale_cancelled' => true, 'invoice_no' => $line['invoice_no'],
            'register' => $open_shift ? 'open_shift' : 'not_changed', 'cancelled_fils' => (int) $line['total_fils']];
    });
}

/** Sends a refused decision as JSON (for the API endpoints). */
function send_approval_error(ApprovalError $error): void
{
    send_json(['error' => $error->error_code], $error->http_status);
}
