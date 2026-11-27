<?php
/*
 * Manager review and monitoring of the branches' cash registers (migrations 015 + 016; see src/cash_register.php).
 *
 * Capability 'register_review' (shop managers only). Every query is limited to the manager's shop; the branch filter
 * comes from the top bar (src/branch_scope.php) and is checked against the shop.
 *
 * Review of a closing (register_review_decide):
 *   - only the CURRENT revision of a CLOSED session, still pending, can be decided (one decision, under a lock);
 *   - approve: allowed with a difference only with the manager's justification;
 *   - return for correction: a reason is required. The session becomes 'returned': it takes no sales (only an open
 *     session does), the branch submits a NEW revision; the returned revision keeps its count and its review;
 *   - the manager never changes counted cash or any figure (the database also refuses it: migration 016).
 * Every decision is written to the activity log, and a return notifies the branch account.
 *
 * Monitoring notifications (once each, dedupe keys): a register still open after its business day ("overnight") and a
 * closing whose difference is still not reviewed after 24 hours. They are created by register_monitor_sweep(), run
 * when a manager uses the app (no background job), at most every 5 minutes per session.
 * Amounts in fils; business days in Bahrain time.
 */

require_once __DIR__ . '/cash_register.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/activity.php';

const REGISTER_REVIEW_STATUSES = ['all', 'attention', 'open', 'pending', 'returned', 'approved', 'overnight', 'unresolved', 'shortage', 'surplus', 'balanced'];
const REGISTER_UNRESOLVED_REMINDER_HOURS = 24;
const REGISTER_REVIEW_PER_PAGE = 20;

final class RegisterReviewError extends RuntimeException
{
    public function __construct(string $code, public int $http_status = 409)
    {
        parent::__construct($code);
    }
}

function register_review_fail(string $code, int $status = 409): never
{
    throw new RegisterReviewError($code, $status);
}

/**
 * The manager's decision on a closing revision. $decision: 'approve' | 'return'. Returns the new state.
 * Locks the session, then the closing; refuses anything but the current pending revision of a closed session.
 */
function register_review_decide(array $manager, int $closing_id, string $decision, string $note): array
{
    if (($manager['role'] ?? '') !== 'manager' || !account_can($manager, 'register_review') || !register_schema_ready()) {
        register_review_fail('FORBIDDEN', 403);
    }
    if (!in_array($decision, ['approve', 'return'], true)) {
        register_review_fail('VALIDATION', 422);
    }
    $note = trim(preg_replace('/\s+/u', ' ', $note));
    if (mb_strlen($note) > REGISTER_NOTE_MAX) {
        register_review_fail('VALIDATION', 422);
    }
    $db = get_database_connection();
    $db->beginTransaction();
    try {
        $statement = $db->prepare('SELECT s.* FROM cash_register_sessions s JOIN cash_register_closings c ON c.session_id = s.id
                                    WHERE c.id = :closing AND s.shop_id = :shop FOR UPDATE OF s');
        $statement->execute(['closing' => $closing_id, 'shop' => $manager['shop_id']]);
        $session = $statement->fetch();
        if (!$session) {
            register_review_fail('NOT_FOUND', 404);
        }
        $statement = $db->prepare('SELECT * FROM cash_register_closings WHERE id = :id FOR UPDATE');
        $statement->execute(['id' => $closing_id]);
        $closing = $statement->fetch();
        if ((int) $session['current_closing_id'] !== $closing_id) {
            register_review_fail('REGISTER_STALE_CLOSING');      // a newer count exists for this session
        }
        if ($closing['review_status'] !== 'pending' || $session['status'] !== 'closed') {
            register_review_fail('REGISTER_ALREADY_REVIEWED');
        }
        if ($decision === 'return' && $note === '') {
            register_review_fail('REGISTER_RETURN_REASON_REQUIRED', 422);
        }
        if ($decision === 'approve' && (int) $closing['difference_fils'] !== 0 && $note === '') {
            register_review_fail('REGISTER_JUSTIFICATION_REQUIRED', 422);
        }
        $status = $decision === 'approve' ? 'approved' : 'returned';
        $db->prepare('UPDATE cash_register_closings SET review_status = :status, reviewed_by = :manager, reviewed_at = now(), review_note = :note WHERE id = :id')
            ->execute(['status' => $status, 'manager' => $manager['id'], 'note' => $note, 'id' => $closing_id]);
        $db->prepare('UPDATE cash_register_sessions SET status = :status WHERE id = :id')->execute(['status' => $status, 'id' => $session['id']]);
        $actor = $manager;
        $actor['branch_id'] = (int) $session['branch_id'];   // the decision belongs to the session's branch in the log
        log_activity($actor, $decision === 'approve' ? 'register_approved' : 'register_returned', 'register_session', (string) $session['id'],
            'r' . $closing['revision'] . ' · ' . $closing['result'] . ' ' . format_fils_as_bhd((int) $closing['difference_fils']) . ($note !== '' ? ' · ' . $note : ''));
        if ($decision === 'return') {
            register_notify_branch($session, 'register_returned', ['أُعيد إقفال الصندوق للتصحيح', 'A register closing was returned for correction'],
                $note, '/register.php?session=' . (int) $session['id'] . '#close', 'register_returned:' . $closing_id);
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
    return ['session_id' => (int) $session['id'], 'closing_id' => $closing_id, 'status' => $status];
}

/** The branch account(s) of a session's branch (shared account), once per dedupe key. */
function register_notify_branch(array $session, string $kind, array $title, string $body, string $link, string $dedupe): void
{
    $statement = get_database_connection()->prepare("SELECT id FROM accounts WHERE shop_id = :shop AND branch_id = :branch AND role = 'branch' AND status = 'active'");
    $statement->execute(['shop' => $session['shop_id'], 'branch' => $session['branch_id']]);
    foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $id) {
        notify_account((int) $id, (int) $session['shop_id'], $kind, 'register_session', (int) $session['id'], $title, $body, $link, $dedupe);
    }
}

/** Called right after a closing revision is saved (same transaction): one notification to each manager. */
function register_notify_closing(array $session, array $closing_result, int $closing_id, int $revision): void
{
    $difference = (int) $closing_result['difference_fils'];
    $title = match (register_result($difference)) {
        'shortage' => ['إقفال صندوق بعجز ' . format_fils_as_bhd(-$difference) . ' د.ب ينتظر مراجعتك', 'Register closing with a ' . format_fils_as_bhd(-$difference) . ' BHD shortage is waiting for you'],
        'surplus' => ['إقفال صندوق بزيادة ' . format_fils_as_bhd($difference) . ' د.ب ينتظر مراجعتك', 'Register closing with a ' . format_fils_as_bhd($difference) . ' BHD surplus is waiting for you'],
        default => ['إقفال صندوق مطابق ينتظر مراجعتك', 'A balanced register closing is waiting for you'],
    };
    if ($revision > 1) {
        $title = [$title[0] . ' (عدّ مصحّح)', $title[1] . ' (corrected count)'];
    }
    notify_shop_managers((int) $session['shop_id'], null, $difference === 0 ? 'register_closing' : 'register_discrepancy', 'register_session',
        (int) $session['id'], $title, '#' . (int) $session['id'], '/register-review.php?session=' . (int) $session['id'], 'register_closing:' . $closing_id);
}

/**
 * Monitoring notifications for a shop (once each): registers open past their business day, and differences not
 * reviewed after 24 hours. Cheap queries; called when a manager uses the app, at most every 5 minutes per session.
 */
function register_monitor_sweep(int $shop_id, bool $force = false, int $reminder_hours = REGISTER_UNRESOLVED_REMINDER_HOURS): void
{
    if (!register_schema_ready() || !notifications_ready()) {
        return;
    }
    $session_key = 'register_sweep_' . $shop_id;
    if (!$force && isset($_SESSION[$session_key]) && time() - (int) $_SESSION[$session_key] < 300) {
        return;
    }
    $_SESSION[$session_key] = time();
    $db = get_database_connection();
    $statement = $db->prepare("SELECT s.*, b.name_ar AS branch_name_ar, b.name_en AS branch_name_en FROM cash_register_sessions s JOIN branches b ON b.id = s.branch_id
                                WHERE s.shop_id = :shop AND s.status = 'open' AND s.business_date < :today");
    $statement->execute(['shop' => $shop_id, 'today' => register_business_date()]);
    foreach ($statement->fetchAll() as $session) {
        $title = ['صندوق ' . $session['branch_name_ar'] . ' مفتوح منذ ' . $session['business_date'], 'The ' . $session['branch_name_en'] . ' register has been open since ' . $session['business_date']];
        notify_shop_managers($shop_id, null, 'register_overnight', 'register_session', (int) $session['id'], $title, '#' . (int) $session['id'],
            '/register-review.php?session=' . (int) $session['id'], 'register_overnight:' . (int) $session['id']);
        register_notify_branch($session, 'register_overnight', ['الصندوق ما زال مفتوحًا من يوم سابق', 'The register is still open from an earlier day'],
            $session['business_date'], '/register.php', 'register_overnight:' . (int) $session['id']);
    }
    $statement = $db->prepare("SELECT s.id, s.shop_id, s.branch_id, c.id AS closing_id, c.difference_fils FROM cash_register_sessions s
                                 JOIN cash_register_closings c ON c.id = s.current_closing_id
                                WHERE s.shop_id = :shop AND s.status = 'closed' AND c.review_status = 'pending' AND c.difference_fils <> 0
                                  AND c.submitted_at <= now() - make_interval(hours => " . max(0, $reminder_hours) . ')');
    $statement->execute(['shop' => $shop_id]);
    foreach ($statement->fetchAll() as $row) {
        $amount = format_fils_as_bhd(abs((int) $row['difference_fils']));
        notify_shop_managers($shop_id, null, 'register_discrepancy', 'register_session', (int) $row['id'],
            ['فرق صندوق ' . $amount . ' د.ب لم يُراجع بعد', 'A register difference of ' . $amount . ' BHD is still not reviewed'], '#' . (int) $row['id'],
            '/register-review.php?session=' . (int) $row['id'], 'register_unresolved:' . (int) $row['closing_id']);
    }
}

/* ---------- Monitoring figures and the list ---------- */

/** [where SQL, params] for the shop (and branch) with alias s = session, c = current closing. */
function register_scope_sql(int $shop_id, ?int $branch_id): array
{
    $sql = 's.shop_id = :shop';
    $params = ['shop' => $shop_id];
    if ($branch_id !== null) {
        $sql .= ' AND s.branch_id = :branch';
        $params['branch'] = $branch_id;
    }
    return [$sql, $params];
}

/**
 * Overview for the manager. 'now' = current state (any date); 'period' = closings of sessions whose business day is in
 * [from, to] (the latest count of each session; opening balances are never added up as money received).
 */
function register_monitor_overview(int $shop_id, ?int $branch_id, string $from, string $to): array
{
    [$scope, $params] = register_scope_sql($shop_id, $branch_id);
    $db = get_database_connection();
    $statement = $db->prepare("SELECT
            COUNT(*) FILTER (WHERE s.status = 'open') AS open_now,
            COUNT(*) FILTER (WHERE s.status = 'open' AND s.business_date < :today) AS overnight,
            COUNT(*) FILTER (WHERE s.status = 'closed' AND c.review_status = 'pending') AS pending,
            COUNT(*) FILTER (WHERE s.status = 'returned') AS returned,
            COUNT(*) FILTER (WHERE s.status IN ('closed', 'returned') AND c.difference_fils <> 0) AS unresolved,
            COALESCE(SUM(-c.difference_fils) FILTER (WHERE s.status IN ('closed', 'returned') AND c.difference_fils < 0), 0) AS unresolved_shortage_fils,
            COALESCE(SUM(c.difference_fils) FILTER (WHERE s.status IN ('closed', 'returned') AND c.difference_fils > 0), 0) AS unresolved_surplus_fils
          FROM cash_register_sessions s LEFT JOIN cash_register_closings c ON c.id = s.current_closing_id WHERE {$scope}");
    $statement->execute($params + ['today' => register_business_date()]);
    $now = array_map('intval', $statement->fetch());
    $statement = $db->prepare("SELECT
            COUNT(c.id) AS closed,
            COUNT(c.id) FILTER (WHERE c.result = 'balanced') AS balanced,
            COUNT(c.id) FILTER (WHERE c.result = 'shortage') AS shortage,
            COALESCE(SUM(-c.difference_fils) FILTER (WHERE c.result = 'shortage'), 0) AS shortage_fils,
            COUNT(c.id) FILTER (WHERE c.result = 'surplus') AS surplus,
            COALESCE(SUM(c.difference_fils) FILTER (WHERE c.result = 'surplus'), 0) AS surplus_fils,
            COUNT(c.id) FILTER (WHERE s.status = 'approved') AS approved
          FROM cash_register_sessions s LEFT JOIN cash_register_closings c ON c.id = s.current_closing_id
         WHERE {$scope} AND s.business_date BETWEEN :from AND :to");
    $statement->execute($params + ['from' => $from, 'to' => $to]);
    return ['now' => $now, 'period' => array_map('intval', $statement->fetch())];
}

/** A page of sessions for the filters. $status: one of REGISTER_REVIEW_STATUSES. Dates filter the business day. */
function register_review_list(int $shop_id, ?int $branch_id, string $from, string $to, string $status, int $page): array
{
    [$scope, $params] = register_scope_sql($shop_id, $branch_id);
    $conditions = [$scope];
    $now_states = ['open', 'pending', 'returned', 'overnight', 'unresolved', 'attention'];
    if (!in_array($status, $now_states, true)) {   // the current-state filters are not limited to the period
        $conditions[] = 's.business_date BETWEEN :from AND :to';
        $params += ['from' => $from, 'to' => $to];
    }
    $conditions[] = match ($status) {
        'open' => "s.status = 'open'",
        'pending' => "s.status = 'closed' AND c.review_status = 'pending'",
        'returned' => "s.status = 'returned'",
        'approved' => "s.status = 'approved'",
        'overnight' => "s.status = 'open' AND s.business_date < :today",
        'unresolved' => "s.status IN ('closed', 'returned') AND c.difference_fils <> 0",
        'attention' => "(s.status IN ('closed', 'returned') OR (s.status = 'open' AND s.business_date < :today))",
        'shortage', 'surplus', 'balanced' => 'c.result = :result',
        default => 'TRUE',
    };
    if (in_array($status, ['overnight', 'attention'], true)) {
        $params['today'] = register_business_date();
    }
    if (in_array($status, ['shortage', 'surplus', 'balanced'], true)) {
        $params['result'] = $status;
    }
    $where = implode(' AND ', $conditions);
    $db = get_database_connection();
    $statement = $db->prepare("SELECT COUNT(*) FROM cash_register_sessions s LEFT JOIN cash_register_closings c ON c.id = s.current_closing_id WHERE {$where}");
    $statement->execute($params);
    $total = (int) $statement->fetchColumn();
    $pages = max(1, (int) ceil($total / REGISTER_REVIEW_PER_PAGE));
    $page = min(max(1, $page), $pages);
    $statement = $db->prepare("SELECT s.id, s.status, s.business_date, s.opening_cash_fils, s.opened_at, s.closed_at, s.opened_by_name,
                                      b.name_ar AS branch_name_ar, b.name_en AS branch_name_en,
                                      c.id AS closing_id, c.revision, c.expected_cash_fils, c.counted_cash_fils, c.difference_fils, c.result, c.review_status
                                 FROM cash_register_sessions s JOIN branches b ON b.id = s.branch_id
                                 LEFT JOIN cash_register_closings c ON c.id = s.current_closing_id
                                WHERE {$where}
                                ORDER BY (s.status = 'closed' AND c.review_status = 'pending') DESC, s.opened_at DESC, s.id DESC
                                LIMIT " . REGISTER_REVIEW_PER_PAGE . ' OFFSET ' . (($page - 1) * REGISTER_REVIEW_PER_PAGE));
    $statement->execute($params);
    return ['rows' => $statement->fetchAll(), 'total' => $total, 'page' => $page, 'pages' => $pages];
}

/** The invoices and completed refunds linked to a session (for the manager's review). */
function register_session_transactions(PDO $db, int $session_id): array
{
    $statement = $db->prepare('SELECT id, invoice_no, created_at, payment_method, payment_reference, total_fils, discount_fils, vat_fils
                                 FROM sales WHERE register_session_id = :id ORDER BY created_at, id');
    $statement->execute(['id' => $session_id]);
    $sales = $statement->fetchAll();
    $statement = $db->prepare("SELECT r.id, r.refunded_at, r.refund_fils, r.refund_method, r.reason, r.item_condition, s.invoice_no, l.item_code
                                 FROM return_requests r JOIN sales s ON s.id = r.sale_id JOIN sale_lines l ON l.id = r.sale_line_id
                                WHERE r.register_session_id = :id AND r.status = 'refunded' ORDER BY r.refunded_at, r.id");
    $statement->execute(['id' => $session_id]);
    return ['sales' => $sales, 'refunds' => $statement->fetchAll()];
}
