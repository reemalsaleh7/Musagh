<?php
/*
 * Reading the activity log (FR25) for the shop manager: search, filters and pages.
 * Writing to the log stays in src/activity.php (log_activity), unchanged.
 *
 * Shop isolation: every query has "shop_id = the manager's shop". Branch and user filters are
 * only accepted when the branch / account belongs to that shop; anything else is ignored.
 */

require_once __DIR__ . '/database.php';

const ACTIVITY_PER_PAGE = 25;
const ACTIVITY_SEARCH_MAX_LENGTH = 80;

/** Every event type the application records, in the order shown in the filter. */
const ACTIVITY_ACTIONS = [
    'login_succeeded', 'logout', 'account_activated', 'activation_resent',
    'branch_created', 'branch_updated', 'branch_account_created', 'branch_account_updated', 'branch_password_reset',
    'item_registered', 'item_edited', 'item_photo_changed', 'item_type_created',
    'settings_changed', 'shop_registered',
    'discount_approved', 'discount_rejected', 'return_approved', 'return_rejected', 'transfer_resolved', 'item_released',
    'sale_completed', 'item_sold', 'discount_requested', 'return_requested', 'item_return_requested', 'refund_completed', 'item_refunded',
    'transfer_dispatched', 'item_dispatched', 'transfer_received', 'item_received', 'ticket_created', 'customer_display_opened',
    'register_opened', 'register_cash_in', 'register_cash_out', 'register_closed', 'register_approved', 'register_returned',
    'password_reset_requested', 'password_reset_completed',
];

/** The shop's accounts (manager and branch accounts) for the user filter. */
function list_shop_accounts(int $shop_id): array
{
    $statement = get_database_connection()->prepare(
        "SELECT id, role, display_name_ar, display_name_en FROM accounts
          WHERE shop_id = :shop_id ORDER BY role = 'manager' DESC, display_name_en, id"
    );
    $statement->execute(['shop_id' => $shop_id]);
    return $statement->fetchAll();
}

/** Event types to offer: the known ones plus any other type already in this shop's log. */
function list_activity_actions(int $shop_id): array
{
    $statement = get_database_connection()->prepare('SELECT DISTINCT action FROM activity_log WHERE shop_id = :shop_id');
    $statement->execute(['shop_id' => $shop_id]);
    $found = $statement->fetchAll(PDO::FETCH_COLUMN);
    return array_values(array_unique(array_merge(ACTIVITY_ACTIONS, $found)));
}

/** A YYYY-MM-DD date, or null when empty or not a real date. */
function read_filter_date($value): ?string
{
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return null;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('Asia/Bahrain'));
    return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
}

/**
 * Reads the filter form (GET). Unknown or other-shop values are ignored.
 * $allowed: ['actions' => [...], 'branch_ids' => [...], 'account_ids' => [...]]
 */
function read_activity_filters(array $query, array $allowed): array
{
    $id_in = function ($value, array $ids): ?int {
        return is_string($value) && ctype_digit($value) && in_array((int) $value, $ids, true) ? (int) $value : null;
    };
    $action = $query['action'] ?? '';
    $from = read_filter_date($query['from'] ?? '');
    $to = read_filter_date($query['to'] ?? '');
    if ($from !== null && $to !== null && $from > $to) {
        [$from, $to] = [$to, $from];   // Accept the dates in either order
    }
    return [
        'search'     => mb_substr(trim((string) ($query['q'] ?? '')), 0, ACTIVITY_SEARCH_MAX_LENGTH),
        'action'     => is_string($action) && in_array($action, $allowed['actions'], true) ? $action : null,
        'branch_id'  => $id_in($query['branch'] ?? '', $allowed['branch_ids']),
        'account_id' => $id_in($query['account'] ?? '', $allowed['account_ids']),
        'from'       => $from,
        'to'         => $to,
        'page'       => max(1, min(10000, (int) ($query['page'] ?? 1))),
    ];
}

/** True when any filter (other than the page number) is set. */
function activity_filters_active(array $filters): bool
{
    return $filters['search'] !== '' || $filters['action'] !== null || $filters['branch_id'] !== null
        || $filters['account_id'] !== null || $filters['from'] !== null || $filters['to'] !== null;
}

/** Escapes % and _ so a search for "50%" finds the text "50%". */
function escape_like(string $text): string
{
    return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $text);
}

/**
 * One page of the shop's activity, newest first.
 * Returns ['entries' => [...], 'total' => int, 'page' => int, 'page_count' => int].
 */
function list_activity(int $shop_id, array $filters): array
{
    $conditions = ['l.shop_id = :shop_id'];
    $params = ['shop_id' => $shop_id];

    if ($filters['search'] !== '') {
        $conditions[] = "(l.action ILIKE :q1 OR l.details ILIKE :q2 OR l.record_id ILIKE :q3 OR l.record_type ILIKE :q4
                          OR a.display_name_ar ILIKE :q5 OR a.display_name_en ILIKE :q6)";
        $pattern = '%' . escape_like($filters['search']) . '%';
        foreach (range(1, 6) as $n) {
            $params['q' . $n] = $pattern;
        }
    }
    if ($filters['action'] !== null) {
        $conditions[] = 'l.action = :action';
        $params['action'] = $filters['action'];
    }
    if ($filters['branch_id'] !== null) {
        $conditions[] = 'l.branch_id = :branch_id';
        $params['branch_id'] = $filters['branch_id'];
    }
    if ($filters['account_id'] !== null) {
        $conditions[] = 'l.account_id = :account_id';
        $params['account_id'] = $filters['account_id'];
    }
    $bahrain = new DateTimeZone('Asia/Bahrain');
    if ($filters['from'] !== null) {
        $conditions[] = 'l.created_at >= :from_time';
        $params['from_time'] = (new DateTimeImmutable($filters['from'], $bahrain))->format('c');
    }
    if ($filters['to'] !== null) {
        $conditions[] = 'l.created_at < :to_time';   // The whole "to" day is included
        $params['to_time'] = (new DateTimeImmutable($filters['to'] . ' +1 day', $bahrain))->format('c');
    }

    $from_sql = 'FROM activity_log l
                 LEFT JOIN accounts a ON a.id = l.account_id
                 LEFT JOIN branches b ON b.id = l.branch_id
                WHERE ' . implode(' AND ', $conditions);
    $database = get_database_connection();

    $count = $database->prepare("SELECT COUNT(*) {$from_sql}");
    $count->execute($params);
    $total = (int) $count->fetchColumn();
    $page_count = max(1, (int) ceil($total / ACTIVITY_PER_PAGE));
    $page = min($filters['page'], $page_count);

    $statement = $database->prepare(
        "SELECT l.id, l.action, l.record_type, l.record_id, l.details, l.created_at, l.branch_id,
                a.display_name_ar, a.display_name_en, a.role,
                b.name_ar AS branch_name_ar, b.name_en AS branch_name_en
           {$from_sql}
          ORDER BY l.created_at DESC, l.id DESC
          LIMIT " . ACTIVITY_PER_PAGE . ' OFFSET ' . (($page - 1) * ACTIVITY_PER_PAGE)
    );
    $statement->execute($params);
    return ['entries' => $statement->fetchAll(), 'total' => $total, 'page' => $page, 'page_count' => $page_count];
}

/** The latest entries for the dashboard. */
function list_recent_activity(int $shop_id, ?int $branch_id, int $limit): array
{
    $filters = ['search' => '', 'action' => null, 'branch_id' => $branch_id, 'account_id' => null, 'from' => null, 'to' => null, 'page' => 1];
    return array_slice(list_activity($shop_id, $filters)['entries'], 0, $limit);
}
