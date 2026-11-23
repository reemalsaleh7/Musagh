<?php
/*
 * Shop manager: read-only views of records the branches create (invoices, transfers).
 * Every query is limited to the manager's own shop (shop_id from the signed-in account, never from the request).
 * Nothing here changes data: transfers are dispatched / received by branch accounts, and transfer issues are
 * resolved on the Returns & approvals page.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/employee_common.php';

const MANAGER_TRANSFERS_PER_PAGE = 25;
const TRANSFER_STATUSES = ['in_transit', 'issue_reported', 'received', 'resolved'];

/** One invoice of the manager's shop (any branch) with its lines, or EmployeeWorkflowError NOT_FOUND. */
function manager_invoice(array $account, int $id): array
{
    if ($account['role'] !== 'manager' || !account_can($account, 'view_invoices')) {
        throw new EmployeeWorkflowError('FORBIDDEN', 403);
    }
    $database = get_database_connection();
    $statement = $database->prepare('SELECT * FROM sales WHERE id = :id AND shop_id = :shop');
    $statement->execute(['id' => $id, 'shop' => (int) $account['shop_id']]);
    $sale = $statement->fetch();
    if (!$sale) {
        throw new EmployeeWorkflowError('NOT_FOUND', 404);
    }
    $statement = $database->prepare('SELECT id, item_id, item_code, item_type, description_ar, description_en, karat, weight_mg,
        gold_rate_id, rate_source, rate_fetched_at, karat_rate_fils, making_fils, fees_fils, gold_fils, subtotal_fils, discount_fils, taxable_fils, vat_fils, total_fils
        FROM sale_lines WHERE sale_id = :id ORDER BY id');
    $statement->execute(['id' => $id]);
    return ['sale' => $sale, 'lines' => $statement->fetchAll()];
}

/** Filters of the transfers list: status, branch (from or to), item code search, page. Unknown values are ignored. */
function read_manager_transfer_filters(array $query, array $branch_ids): array
{
    $status = in_array($query['status'] ?? '', TRANSFER_STATUSES, true) ? $query['status'] : null;
    $branch = ctype_digit((string) ($query['branch'] ?? '')) && in_array((int) $query['branch'], $branch_ids, true) ? (int) $query['branch'] : null;
    $search = mb_substr(trim((string) ($query['q'] ?? '')), 0, 60);
    $page = ctype_digit((string) ($query['page'] ?? '')) ? max(1, (int) $query['page']) : 1;
    return ['status' => $status, 'branch' => $branch, 'q' => $search, 'page' => $page];
}

/** Transfers of the shop (newest first) with counts per status (for the same branch / search filter). */
function list_manager_transfers(int $shop_id, array $filters): array
{
    $database = get_database_connection();
    $where = ['r.shop_id = :shop', 'f.shop_id = r.shop_id', 't.shop_id = r.shop_id'];
    $params = ['shop' => $shop_id];
    if ($filters['branch'] !== null) {
        $where[] = '(r.from_branch_id = :branch OR r.to_branch_id = :branch2)';
        $params['branch'] = $filters['branch'];
        $params['branch2'] = $filters['branch'];
    }
    if ($filters['q'] !== '') {
        $where[] = "i.code ILIKE :q ESCAPE '\\'";
        $params['q'] = '%' . addcslashes($filters['q'], '%_\\') . '%';
    }
    $from = 'transfers r JOIN items i ON i.id = r.item_id AND i.shop_id = r.shop_id
             JOIN branches f ON f.id = r.from_branch_id JOIN branches t ON t.id = r.to_branch_id';
    $statement = $database->prepare('SELECT r.status, count(*) AS n FROM ' . $from . ' WHERE ' . implode(' AND ', $where) . ' GROUP BY r.status');
    $statement->execute($params);
    $counts = array_fill_keys(TRANSFER_STATUSES, 0);
    foreach ($statement->fetchAll() as $row) {
        $counts[$row['status']] = (int) $row['n'];
    }
    if ($filters['status'] !== null) {
        $where[] = 'r.status = :status';
        $params['status'] = $filters['status'];
    }
    $total = $filters['status'] !== null ? $counts[$filters['status']] : array_sum($counts);
    $pages = max(1, (int) ceil($total / MANAGER_TRANSFERS_PER_PAGE));
    $page = min($filters['page'], $pages);
    $statement = $database->prepare(
        'SELECT r.*, i.code, i.karat, i.weight_mg, f.name_ar AS from_name_ar, f.name_en AS from_name_en, t.name_ar AS to_name_ar, t.name_en AS to_name_en,
                d.display_name_ar AS dispatched_by_ar, d.display_name_en AS dispatched_by_en
           FROM ' . $from . ' LEFT JOIN accounts d ON d.id = r.dispatched_by
          WHERE ' . implode(' AND ', $where) . '
          ORDER BY r.dispatched_at DESC, r.id DESC LIMIT ' . MANAGER_TRANSFERS_PER_PAGE . ' OFFSET ' . (($page - 1) * MANAGER_TRANSFERS_PER_PAGE));
    $statement->execute($params);
    return ['rows' => $statement->fetchAll(), 'counts' => $counts, 'total' => $total, 'page' => $page, 'pages' => $pages];
}
