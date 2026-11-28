<?php
/*
 * Cash register sessions and closing (reconciliation) for a branch (migration 015).
 *
 * The branch account is shared by the branch's employees, so a session, its cash movements and its closings belong to
 * the BRANCH ACCOUNT. A typed name ("opened by", "counted by") is kept only as an unverified reference.
 *
 *   open session  ->  sales / refunds / cash in / cash out are linked to it  ->  closing count (revision 1)
 *   -> manager approves, or returns it for a corrected count (revision 2, ...; earlier revisions are never edited)
 *
 * One OPEN session per branch at a time (unique index); several sessions per day are allowed.
 * Every sale and refund is linked to the branch's open session INSIDE its own transaction (register_session_for_write),
 * so each amount belongs to exactly one session: no double counting and no guessing by time.
 *
 *   Expected cash   = opening cash + cash sales + cash in − cash refunds − cash out
 *   Cash difference = counted cash − expected cash      (0 balanced, < 0 shortage, > 0 surplus)
 * Card payments and bank transfers are reported, never counted as cash in the drawer.
 *
 * Concurrency: a sale or refund locks the open session FOR SHARE; a cash movement or a closing locks it FOR UPDATE, so a
 * closing waits for sales in progress. The closing also re-checks the figures against the summary the employee
 * reviewed (summary_key): if anything was added meanwhile it is refused (REGISTER_CHANGED) and must be reviewed again.
 *
 * Without migration 015 (register_schema_ready() false) nothing here runs and sales / refunds work exactly as before.
 * Amounts in fils; business dates in Bahrain time.
 */

require_once __DIR__ . '/employee_common.php';
require_once __DIR__ . '/money.php';

/** Bahraini notes and coins, in fils (0.5 BHD note = 500 fils). */
const REGISTER_DENOMINATIONS = [20000, 10000, 5000, 1000, 500, 100, 50, 25, 10, 5];
const REGISTER_MAX_AMOUNT_FILS = 1000000000;   // 1,000,000 BHD: a typing guard, not a business limit
const REGISTER_MAX_PIECES = 100000;
const REGISTER_NAME_MAX = 80;
const REGISTER_REASON_MAX = 200;
const REGISTER_NOTE_MAX = 500;

/** True once migration 017 added return_requests.kind (sale cancellation without money); before that only returns exist. */
function sale_void_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        $ready = get_database_connection()->query(
            "SELECT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'return_requests' AND column_name = 'kind')"
        )->fetchColumn() === true;
    }
    return $ready;
}

function register_schema_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        $ready = get_database_connection()->query("SELECT to_regclass('public.cash_register_sessions') IS NOT NULL")->fetchColumn() === true;
    }
    return $ready;
}

function register_business_date(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('Asia/Bahrain')))->format('Y-m-d');
}

/** The branch's open session (optionally locked), or null. */
function register_open_session(PDO $db, int $shop_id, int $branch_id, string $lock = ''): ?array
{
    $statement = $db->prepare("SELECT * FROM cash_register_sessions WHERE shop_id = :shop AND branch_id = :branch AND status = 'open'"
        . ($lock === 'update' ? ' FOR UPDATE' : ($lock === 'share' ? ' FOR SHARE' : '')));
    $statement->execute(['shop' => $shop_id, 'branch' => $branch_id]);
    $row = $statement->fetch();
    return $row === false ? null : $row;
}

function register_required(PDO $db, int $shop_id): bool
{
    $statement = $db->prepare('SELECT require_open_register FROM shop_settings WHERE shop_id = :shop');
    $statement->execute(['shop' => $shop_id]);
    return $statement->fetchColumn() === true;
}

/**
 * The manager turns "require an open register to sell" on or off (Settings; /api/register/setting.php). Off by default.
 * On: sales and refunds of every branch of the shop are refused while that branch has no open register (REGISTER_CLOSED).
 * Logged as a settings change.
 */
function register_set_required(array $manager, bool $required): void
{
    $db = get_database_connection();
    $statement = $db->prepare('UPDATE shop_settings SET require_open_register = :on WHERE shop_id = :shop');
    $statement->execute(['on' => $required ? 't' : 'f', 'shop' => (int) $manager['shop_id']]);
    if ($statement->rowCount() === 0) {
        $db->prepare("INSERT INTO shop_settings (shop_id, require_open_register) VALUES (:shop, :on)")->execute(['shop' => (int) $manager['shop_id'], 'on' => $required ? 't' : 'f']);
    }
    log_activity($manager, 'settings_changed', 'shop_settings', (string) $manager['shop_id'], 'require open register: ' . ($required ? 'on' : 'off'));
}

/**
 * Called inside the transaction of a sale or a refund: the id of the branch's open session (locked FOR SHARE so a
 * closing cannot finish in the middle), or null when there is none. Refuses (REGISTER_CLOSED) when the shop requires
 * an open register. Null as well when migration 015 is not applied.
 */
function register_session_for_write(PDO $db, array $actor): ?int
{
    if (!register_schema_ready()) {
        return null;
    }
    $session = register_open_session($db, (int) $actor['shop_id'], (int) $actor['branch_id'], 'share');
    if ($session === null && register_required($db, (int) $actor['shop_id'])) {
        employee_fail('REGISTER_CLOSED', 409);
    }
    return $session === null ? null : (int) $session['id'];
}

/**
 * The session's figures from the records linked to it (sales, completed refunds, movements), plus expected cash and a
 * key that changes whenever anything is added. Amounts in fils.
 */
function register_session_summary(PDO $db, array $session): array
{
    $id = (int) $session['id'];
    $s = [
        'opening_cash_fils' => (int) $session['opening_cash_fils'],
        'cash_sales_fils' => 0, 'cash_sales_count' => 0, 'card_sales_fils' => 0, 'card_sales_count' => 0,
        'bank_sales_fils' => 0, 'bank_sales_count' => 0, 'gross_sales_fils' => 0, 'discount_fils' => 0, 'vat_fils' => 0,
        'cash_refunds_fils' => 0, 'card_refunds_fils' => 0, 'bank_refunds_fils' => 0, 'refunds_count' => 0,
        'cash_in_fils' => 0, 'cash_in_count' => 0, 'cash_out_fils' => 0, 'cash_out_count' => 0,
        'voided_sales_fils' => 0, 'voided_count' => 0,
    ];
    // Migration 017: a cancelled sale (kind 'void', no money received) is NOT a refund and not a payout
    $void_ready = sale_void_ready();
    $keys = ['cash' => 'cash', 'card' => 'card', 'bank_transfer' => 'bank'];
    $statement = $db->prepare('SELECT payment_method, COUNT(*) AS n, COALESCE(SUM(total_fils), 0) AS total, COALESCE(SUM(discount_fils), 0) AS discount,
                                      COALESCE(SUM(vat_fils), 0) AS vat, MAX(id) AS last_id
                                 FROM sales WHERE register_session_id = :id GROUP BY payment_method');
    $statement->execute(['id' => $id]);
    $last = ['sale' => 0, 'refund' => 0, 'movement' => 0];
    foreach ($statement->fetchAll() as $row) {
        $k = $keys[$row['payment_method']];
        $s[$k . '_sales_fils'] = (int) $row['total'];
        $s[$k . '_sales_count'] = (int) $row['n'];
        $s['gross_sales_fils'] += (int) $row['total'];
        $s['discount_fils'] += (int) $row['discount'];
        $s['vat_fils'] += (int) $row['vat'];
        $last['sale'] = max($last['sale'], (int) $row['last_id']);
    }
    $statement = $db->prepare("SELECT refund_method, COUNT(*) AS n, COALESCE(SUM(refund_fils), 0) AS total, MAX(id) AS last_id
                                 FROM return_requests WHERE register_session_id = :id AND status = 'refunded'"
                                 . ($void_ready ? " AND kind = 'return'" : '') . ' GROUP BY refund_method');
    $statement->execute(['id' => $id]);
    foreach ($statement->fetchAll() as $row) {
        $s[$keys[$row['refund_method']] . '_refunds_fils'] = (int) $row['total'];
        $s['refunds_count'] += (int) $row['n'];
        $last['refund'] = max($last['refund'], (int) $row['last_id']);
    }
    // Cancelled sales of this shift: taken off the shift's own sales (by how they were recorded), never paid out
    if ($void_ready) {
        $statement = $db->prepare("SELECT s.payment_method, COUNT(*) AS n, COALESCE(SUM(l.total_fils), 0) AS total, COALESCE(SUM(l.discount_fils), 0) AS discount,
                                          COALESCE(SUM(l.vat_fils), 0) AS vat, MAX(r.id) AS last_id
                                     FROM return_requests r JOIN sales s ON s.id = r.sale_id JOIN sale_lines l ON l.id = r.sale_line_id
                                    WHERE r.register_session_id = :id AND r.status = 'refunded' AND r.kind = 'void' AND s.register_session_id = :id
                                    GROUP BY s.payment_method");
        $statement->execute(['id' => $id]);
        foreach ($statement->fetchAll() as $row) {
            $k = $keys[$row['payment_method']];
            $s[$k . '_sales_fils'] -= (int) $row['total'];
            $s['gross_sales_fils'] -= (int) $row['total'];
            $s['discount_fils'] -= (int) $row['discount'];
            $s['vat_fils'] -= (int) $row['vat'];
            $s['voided_sales_fils'] += (int) $row['total'];
            $s['voided_count'] += (int) $row['n'];
            $last['refund'] = max($last['refund'], (int) $row['last_id']);
        }
    }
    $statement = $db->prepare('SELECT kind, COUNT(*) AS n, COALESCE(SUM(amount_fils), 0) AS total, MAX(id) AS last_id
                                 FROM cash_register_movements WHERE session_id = :id GROUP BY kind');
    $statement->execute(['id' => $id]);
    foreach ($statement->fetchAll() as $row) {
        $s[$row['kind'] . '_fils'] = (int) $row['total'];
        $s[$row['kind'] . '_count'] = (int) $row['n'];
        $last['movement'] = max($last['movement'], (int) $row['last_id']);
    }
    $s['expected_cash_fils'] = $s['opening_cash_fils'] + $s['cash_sales_fils'] + $s['cash_in_fils'] - $s['cash_refunds_fils'] - $s['cash_out_fils'];
    $s['net_sales_fils'] = $s['gross_sales_fils'] - $s['cash_refunds_fils'] - $s['card_refunds_fils'] - $s['bank_refunds_fils'];
    $s['summary_key'] = hash('sha256', json_encode([$id, $s, $last], JSON_THROW_ON_ERROR));
    return $s;
}

function register_result(int $difference_fils): string
{
    return $difference_fils === 0 ? 'balanced' : ($difference_fils < 0 ? 'shortage' : 'surplus');
}

/** A BHD amount from the request (decimal string, up to 3 decimals), in fils. */
function register_amount(array $data, string $field, bool $allow_zero): int
{
    $text = employee_text($data, $field, 20, true);
    $fils = parse_bhd_to_fils($text);
    if ($fils === null || $fils < 0 || $fils > REGISTER_MAX_AMOUNT_FILS || (!$allow_zero && $fils === 0)) {
        employee_fail('VALIDATION');
    }
    return $fils;
}

/** Optional count per note / coin: ['20000' => 3, '500' => 2, ...] -> [normalized, total fils], or [null, null]. */
function register_denominations(array $data): array
{
    if (!array_key_exists('denominations', $data) || $data['denominations'] === null || $data['denominations'] === []) {
        return [null, null];
    }
    if (!is_array($data['denominations'])) {
        employee_fail('VALIDATION');
    }
    $counts = [];
    $total = 0;
    foreach ($data['denominations'] as $value => $pieces) {
        if (!in_array((int) $value, REGISTER_DENOMINATIONS, true) || (string) (int) $value !== (string) $value
            || !is_int($pieces) || $pieces < 0 || $pieces > REGISTER_MAX_PIECES) {
            employee_fail('VALIDATION');
        }
        if ($pieces > 0) {
            $counts[(string) $value] = $pieces;
            $total += (int) $value * $pieces;
        }
    }
    krsort($counts, SORT_NUMERIC);
    return [$counts, $total];
}

function register_name(array $data, string $field): string
{
    return preg_replace('/\s+/u', ' ', employee_text($data, $field, REGISTER_NAME_MAX));
}

function register_fail_if_unavailable(): void
{
    if (!register_schema_ready()) {
        employee_fail('REGISTER_UNAVAILABLE', 409);
    }
}

/* ---------- Branch account operations (capability 'sell', through /api/employee.php) ---------- */

/** Read only: the branch's open session with its live summary, the latest session, and the shop setting. */
function employee_register_status(array $account): array
{
    register_fail_if_unavailable();
    $actor = employee_actor($account, 'sell');
    $db = get_database_connection();
    $open = register_open_session($db, (int) $actor['shop_id'], (int) $actor['branch_id']);
    $statement = $db->prepare("SELECT id, status, business_date, opened_at, closed_at FROM cash_register_sessions
                                WHERE shop_id = :shop AND branch_id = :branch ORDER BY id DESC LIMIT 1");
    $statement->execute(['shop' => $actor['shop_id'], 'branch' => $actor['branch_id']]);
    return [
        'required' => register_required($db, (int) $actor['shop_id']),
        'session' => $open === null ? null : register_session_view($open) + ['summary' => register_session_summary($db, $open)],
        'latest' => $statement->fetch() ?: null,
    ];
}

function register_session_view(array $session): array
{
    return array_intersect_key($session, array_flip(['id', 'status', 'business_date', 'opening_cash_fils', 'opened_by_name', 'opened_at', 'closed_at']));
}

function employee_register_open(array $account, array $input): array
{
    register_fail_if_unavailable();
    return employee_mutation($account, 'sell', 'register_open', $input, function ($db, $actor, $data) {
        $opening = register_amount($data, 'opening_cash_bhd', true);
        $name = register_name($data, 'opened_by_name');
        if (register_open_session($db, (int) $actor['shop_id'], (int) $actor['branch_id'], 'update') !== null) {
            employee_fail('REGISTER_ALREADY_OPEN', 409);
        }
        try {
            $id = employee_insert($db, 'cash_register_sessions', ['shop_id' => $actor['shop_id'], 'branch_id' => $actor['branch_id'],
                'business_date' => register_business_date(), 'opening_cash_fils' => $opening, 'opened_by' => $actor['id'], 'opened_by_name' => $name]);
        } catch (PDOException $error) {
            if ($error->getCode() === '23505') {   // Another tab opened the register at the same moment (one open per branch)
                employee_fail('REGISTER_ALREADY_OPEN', 409);
            }
            throw $error;
        }
        log_activity($actor, 'register_opened', 'register_session', (string) $id,
            format_fils_as_bhd($opening) . ($name !== '' ? ' · ' . $name : ''));
        return ['session_id' => $id, 'status' => 'open', 'opening_cash_fils' => $opening];
    });
}

/** Cash in / cash out with a required reason. Cash out cannot take the drawer below zero. */
function employee_register_movement(array $account, array $input): array
{
    register_fail_if_unavailable();
    return employee_mutation($account, 'sell', 'register_movement', $input, function ($db, $actor, $data) {
        $kind = employee_text($data, 'kind', 10, true);
        if (!in_array($kind, ['cash_in', 'cash_out'], true)) {
            employee_fail('VALIDATION');
        }
        $amount = register_amount($data, 'amount_bhd', false);
        $reason = trim(preg_replace('/\s+/u', ' ', employee_text($data, 'reason', REGISTER_REASON_MAX, true)));
        if ($reason === '') {
            employee_fail('VALIDATION');
        }
        $session = register_open_session($db, (int) $actor['shop_id'], (int) $actor['branch_id'], 'update');
        if ($session === null) {
            employee_fail('REGISTER_CLOSED', 409);
        }
        if ($kind === 'cash_out' && register_session_summary($db, $session)['expected_cash_fils'] - $amount < 0) {
            employee_fail('REGISTER_NOT_ENOUGH_CASH', 409);
        }
        $id = employee_insert($db, 'cash_register_movements', ['session_id' => $session['id'], 'shop_id' => $actor['shop_id'],
            'branch_id' => $actor['branch_id'], 'kind' => $kind, 'amount_fils' => $amount, 'reason' => $reason,
            'entered_by_name' => register_name($data, 'entered_by_name'), 'account_id' => $actor['id']]);
        log_activity($actor, 'register_' . $kind, 'register_session', (string) $session['id'], format_fils_as_bhd($amount) . ' · ' . $reason);
        return ['movement_id' => $id, 'session_id' => (int) $session['id']];
    });
}

/**
 * Submits a closing count for the open session (revision 1) or for a session the manager returned (next revision).
 * summary_key must equal the figures the employee reviewed; a note is required when the count differs.
 */
function employee_register_close(array $account, array $input): array
{
    register_fail_if_unavailable();
    return employee_mutation($account, 'sell', 'register_close', $input, function ($db, $actor, $data) {
        $statement = $db->prepare('SELECT * FROM cash_register_sessions WHERE id = :id AND shop_id = :shop AND branch_id = :branch FOR UPDATE');
        $statement->execute(['id' => employee_id($data['session_id'] ?? 0), 'shop' => $actor['shop_id'], 'branch' => $actor['branch_id']]);
        $session = $statement->fetch();
        if (!$session) {
            employee_fail('NOT_FOUND', 404);
        }
        if (!in_array($session['status'], ['open', 'returned'], true)) {
            employee_fail('REGISTER_ALREADY_CLOSED', 409);
        }
        $summary = register_session_summary($db, $session);
        if (get_string_field($data, 'summary_key') !== $summary['summary_key']) {
            employee_fail('REGISTER_CHANGED', 409);   // Something was added after the summary was reviewed
        }
        [$denominations, $counted_from_pieces] = register_denominations($data);
        $counted = array_key_exists('counted_cash_bhd', $data) ? register_amount($data, 'counted_cash_bhd', true) : $counted_from_pieces;
        if ($counted === null || ($counted_from_pieces !== null && $counted_from_pieces !== $counted)) {
            employee_fail('VALIDATION');   // A count is required; when notes / coins are given they must add up to it
        }
        $difference = $counted - $summary['expected_cash_fils'];
        $note = trim(preg_replace('/\s+/u', ' ', employee_text($data, 'note', REGISTER_NOTE_MAX)));
        if ($difference !== 0 && $note === '') {
            employee_fail('REGISTER_NOTE_REQUIRED');
        }
        $revision = (int) $db->query('SELECT COALESCE(MAX(revision), 0) + 1 FROM cash_register_closings WHERE session_id = ' . (int) $session['id'])->fetchColumn();
        $closing = ['session_id' => $session['id'], 'shop_id' => $actor['shop_id'], 'branch_id' => $actor['branch_id'], 'revision' => $revision];
        foreach (['opening_cash_fils', 'cash_sales_fils', 'cash_sales_count', 'card_sales_fils', 'card_sales_count', 'bank_sales_fils', 'bank_sales_count',
                  'gross_sales_fils', 'discount_fils', 'vat_fils', 'cash_refunds_fils', 'card_refunds_fils', 'bank_refunds_fils', 'refunds_count',
                  'cash_in_fils', 'cash_out_fils', 'expected_cash_fils'] as $field) {
            $closing[$field] = $summary[$field];
        }
        $closing += ['counted_cash_fils' => $counted, 'denominations' => $denominations === null ? null : json_encode($denominations, JSON_THROW_ON_ERROR),
            'difference_fils' => $difference, 'result' => register_result($difference), 'note' => $note,
            'counted_by_name' => register_name($data, 'counted_by_name'), 'submitted_by' => $actor['id']];
        $closing_id = employee_insert($db, 'cash_register_closings', $closing);
        $db->prepare("UPDATE cash_register_sessions SET status = 'closed', closed_at = COALESCE(closed_at, now()), current_closing_id = :closing WHERE id = :id")
            ->execute(['closing' => $closing_id, 'id' => $session['id']]);
        // One notification to each manager for this revision (inside the same transaction)
        require_once __DIR__ . '/cash_register_review.php';
        register_notify_closing($session, ['difference_fils' => $difference], $closing_id, $revision);
        log_activity($actor, 'register_closed', 'register_session', (string) $session['id'],
            'r' . $revision . ' · ' . register_result($difference) . ' ' . format_fils_as_bhd($difference));
        return ['session_id' => (int) $session['id'], 'closing_id' => $closing_id, 'revision' => $revision, 'expected_cash_fils' => $summary['expected_cash_fils'],
                'counted_cash_fils' => $counted, 'difference_fils' => $difference, 'result' => register_result($difference)];
    });
}

/* ---------- Read helpers for the register pages ---------- */

/** One session of the shop (optionally limited to a branch) with its closings (newest first), movements and figures. */
function register_session_detail(PDO $db, int $shop_id, ?int $branch_id, int $session_id): ?array
{
    $statement = $db->prepare('SELECT s.*, b.name_ar AS branch_name_ar, b.name_en AS branch_name_en FROM cash_register_sessions s
                                 JOIN branches b ON b.id = s.branch_id WHERE s.id = :id AND s.shop_id = :shop'
        . ($branch_id === null ? '' : ' AND s.branch_id = :branch'));
    $statement->execute(['id' => $session_id, 'shop' => $shop_id] + ($branch_id === null ? [] : ['branch' => $branch_id]));
    $session = $statement->fetch();
    if (!$session) {
        return null;
    }
    $statement = $db->prepare('SELECT c.*, r.display_name_ar AS reviewer_name_ar, r.display_name_en AS reviewer_name_en
                                 FROM cash_register_closings c LEFT JOIN accounts r ON r.id = c.reviewed_by
                                WHERE c.session_id = :id ORDER BY c.revision DESC');
    $statement->execute(['id' => $session_id]);
    $closings = $statement->fetchAll();
    $statement = $db->prepare('SELECT * FROM cash_register_movements WHERE session_id = :id ORDER BY created_at, id');
    $statement->execute(['id' => $session_id]);
    // Figures: live while the session can still change; otherwise the snapshot saved with the latest count
    $figures = $session['status'] === 'open' || $closings === [] ? register_session_summary($db, $session) : register_closing_figures($closings[0]);
    return ['session' => $session, 'closings' => $closings, 'movements' => $statement->fetchAll(), 'figures' => $figures];
}

/** The figures saved with a closing, in the same shape as register_session_summary(). */
function register_closing_figures(array $closing): array
{
    $f = [];
    foreach (['opening_cash_fils', 'cash_sales_fils', 'cash_sales_count', 'card_sales_fils', 'card_sales_count', 'bank_sales_fils', 'bank_sales_count',
              'gross_sales_fils', 'discount_fils', 'vat_fils', 'cash_refunds_fils', 'card_refunds_fils', 'bank_refunds_fils', 'refunds_count',
              'cash_in_fils', 'cash_out_fils', 'expected_cash_fils'] as $field) {
        $f[$field] = (int) $closing[$field];
    }
    $f['net_sales_fils'] = $f['gross_sales_fils'] - $f['cash_refunds_fils'] - $f['card_refunds_fils'] - $f['bank_refunds_fils'];
    return $f;
}

/** A page of the branch's sessions, newest first, with the latest count of each. */
function register_branch_sessions(PDO $db, int $shop_id, int $branch_id, int $page, int $per_page = 15): array
{
    $statement = $db->prepare('SELECT COUNT(*) FROM cash_register_sessions WHERE shop_id = :shop AND branch_id = :branch');
    $statement->execute(['shop' => $shop_id, 'branch' => $branch_id]);
    $total = (int) $statement->fetchColumn();
    $pages = max(1, (int) ceil($total / $per_page));
    $page = min(max(1, $page), $pages);
    $statement = $db->prepare('SELECT s.id, s.status, s.business_date, s.opening_cash_fils, s.opened_at, s.closed_at, s.opened_by_name,
                                      c.revision, c.expected_cash_fils, c.counted_cash_fils, c.difference_fils, c.result, c.review_status, c.counted_by_name
                                 FROM cash_register_sessions s LEFT JOIN cash_register_closings c ON c.id = s.current_closing_id
                                WHERE s.shop_id = :shop AND s.branch_id = :branch
                                ORDER BY s.opened_at DESC, s.id DESC LIMIT ' . $per_page . ' OFFSET ' . (($page - 1) * $per_page));
    $statement->execute(['shop' => $shop_id, 'branch' => $branch_id]);
    return ['rows' => $statement->fetchAll(), 'total' => $total, 'page' => $page, 'pages' => $pages];
}

/** Sessions of the branch the manager returned for a corrected count (newest first). */
function register_returned_sessions(PDO $db, int $shop_id, int $branch_id): array
{
    $statement = $db->prepare("SELECT s.id, s.business_date, s.opened_at, c.review_note, c.reviewed_at FROM cash_register_sessions s
                                 LEFT JOIN cash_register_closings c ON c.id = s.current_closing_id
                                WHERE s.shop_id = :shop AND s.branch_id = :branch AND s.status = 'returned' ORDER BY s.id DESC");
    $statement->execute(['shop' => $shop_id, 'branch' => $branch_id]);
    return $statement->fetchAll();
}

/** The cash counted at the branch's last closing (a hint for the next opening balance), or null. */
function register_last_counted(PDO $db, int $shop_id, int $branch_id): ?array
{
    $statement = $db->prepare('SELECT c.counted_cash_fils, c.submitted_at FROM cash_register_closings c
                                WHERE c.shop_id = :shop AND c.branch_id = :branch ORDER BY c.submitted_at DESC, c.id DESC LIMIT 1');
    $statement->execute(['shop' => $shop_id, 'branch' => $branch_id]);
    $row = $statement->fetch();
    return $row === false ? null : $row;
}
