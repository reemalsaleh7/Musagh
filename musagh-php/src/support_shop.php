<?php
/*
 * Support tickets of a BRANCH account (support.php), in the shared inbox look.
 * Scope is exactly the existing one (employee_records 'support' / employee_support_detail): the account's own
 * tickets of its own shop and branch. The actor comes from employee_actor (branch account with "use_support").
 * Branch accounts create tickets, read the conversation and reply on their own open tickets (employee_support_reply).
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/support.php';

const SHOP_TICKETS_PER_PAGE = 20;

/** Counts per status of the actor's own tickets. */
function count_branch_tickets(array $actor): array
{
    $counts = array_fill_keys(TICKET_STATUSES, 0);
    $statement = get_database_connection()->prepare(
        'SELECT status, COUNT(*) AS n FROM support_tickets WHERE shop_id = :shop AND branch_id = :branch AND account_id = :actor GROUP BY status'
    );
    $statement->execute(['shop' => $actor['shop_id'], 'branch' => $actor['branch_id'], 'actor' => $actor['id']]);
    foreach ($statement->fetchAll() as $row) {
        if (isset($counts[$row['status']])) {
            $counts[$row['status']] = (int) $row['n'];
        }
    }
    return $counts;
}

/** One page of the actor's own tickets (optionally of one status), latest update first. */
function list_branch_tickets(array $actor, ?string $status, int $page): array
{
    $params = ['shop' => $actor['shop_id'], 'branch' => $actor['branch_id'], 'actor' => $actor['id']];
    $where = 'shop_id = :shop AND branch_id = :branch AND account_id = :actor';
    if ($status !== null) {
        $where .= ' AND status = :status';
        $params['status'] = $status;
    }
    $statement = get_database_connection()->prepare(
        "SELECT id, ticket_number, subject, status, created_at, updated_at FROM support_tickets WHERE {$where}
          ORDER BY updated_at DESC, id DESC LIMIT " . SHOP_TICKETS_PER_PAGE . ' OFFSET ' . (max(0, $page - 1) * SHOP_TICKETS_PER_PAGE)
    );
    $statement->execute($params);
    return $statement->fetchAll();
}
