<?php
/*
 * Platform administrator support tests: ticket list, search and filter, conversation, replies,
 * status changes, audit records, dashboard count and who may do what.
 *
 * Shops cannot create tickets yet (their support page is a later stage), so this test creates
 * isolated tickets directly in the database. Everything it creates (CR numbers TEST-..., emails
 * @musagh-test.invalid, ticket numbers TKT-TEST-...) is deleted at the end. No emails are sent.
 *
 * 1. Start the app:  musagh-php\scripts\start-app.cmd
 * 2. Run:            C:\xampp\php\php.exe musagh-php/tests/admin_support_test.php
 */

require_once __DIR__ . '/test_helpers.php';
require_once __DIR__ . '/../src/database.php';
require_once __DIR__ . '/../src/support.php';

$suffix = bin2hex(random_bytes(4));
$password = random_password();

/* ---------- Test data ---------- */

function new_id(PDO $database, string $sql, array $params): int
{
    $statement = $database->prepare($sql . ' RETURNING id');
    $statement->execute($params);
    return (int) $statement->fetchColumn();
}

function new_account(PDO $database, string $role, ?int $shop_id, ?int $branch_id, string $email, string $name, string $password): int
{
    return new_id($database,
        "INSERT INTO accounts (role, shop_id, branch_id, display_name_ar, display_name_en, email, password_hash, status, can_use_support)
         VALUES (:role, :shop, :branch, :name, :name, :email, :hash, 'active', TRUE)",
        ['role' => $role, 'shop' => $shop_id, 'branch' => $branch_id, 'name' => $name, 'email' => $email,
         'hash' => password_hash($password, PASSWORD_DEFAULT)]);
}

function new_shop(PDO $database, string $label, string $suffix, string $password): array
{
    $shop = ['cr' => 'TEST-' . $label . '-' . $suffix];
    $shop['id'] = new_id($database, "INSERT INTO shops (name_ar, name_en, cr_number, status) VALUES (:ar, :en, :cr, 'active')",
        ['ar' => 'محل ' . $label, 'en' => 'Shop ' . $label . ' ' . $suffix, 'cr' => $shop['cr']]);
    $shop['branch_id'] = new_id($database, "INSERT INTO branches (shop_id, name_ar, name_en) VALUES (:id, 'فرع الرفاع', 'Riffa branch')", ['id' => $shop['id']]);
    $shop['manager_email'] = 'manager-' . $label . '-' . $suffix . TEST_EMAIL_DOMAIN;
    $shop['manager_id'] = new_account($database, 'manager', $shop['id'], null, $shop['manager_email'], 'Manager ' . $label, $password);
    $shop['branch_email'] = 'branch-' . $label . '-' . $suffix . TEST_EMAIL_DOMAIN;
    $shop['branch_account_id'] = new_account($database, 'branch', $shop['id'], $shop['branch_id'], $shop['branch_email'], 'Branch ' . $label, $password);
    return $shop;
}

function new_ticket(PDO $database, array $shop, bool $from_branch, string $number, string $subject, string $status, string $minutes_ago): int
{
    return new_id($database,
        "INSERT INTO support_tickets (ticket_number, shop_id, branch_id, account_id, subject, description, status, created_at, updated_at)
         VALUES (:number, :shop, :branch, :account, :subject, :description, :status,
                 now() - make_interval(mins => :ago), now() - make_interval(mins => :ago))",
        ['number' => $number, 'shop' => $shop['id'], 'branch' => $from_branch ? $shop['branch_id'] : null,
         'account' => $from_branch ? $shop['branch_account_id'] : $shop['manager_id'],
         'subject' => $subject, 'description' => 'Description of ' . $subject, 'status' => $status, 'ago' => (int) $minutes_ago]);
}

function remove_test_data(PDO $database, string $suffix): void
{
    $shops = implode(',', array_map('intval', $database->query("SELECT id FROM shops WHERE cr_number LIKE 'TEST-%-{$suffix}'")->fetchAll(PDO::FETCH_COLUMN))) ?: '0';
    $accounts = implode(',', array_map('intval', $database->query("SELECT id FROM accounts WHERE email LIKE '%{$suffix}" . TEST_EMAIL_DOMAIN . "'")->fetchAll(PDO::FETCH_COLUMN))) ?: '0';
    $database->exec("DELETE FROM support_replies WHERE ticket_id IN (SELECT id FROM support_tickets WHERE shop_id IN ({$shops}))");
    $database->exec("DELETE FROM support_screenshots WHERE ticket_id IN (SELECT id FROM support_tickets WHERE shop_id IN ({$shops}))");
    $database->exec("DELETE FROM support_tickets WHERE shop_id IN ({$shops})");
    $database->exec("DELETE FROM activity_log WHERE shop_id IN ({$shops}) OR account_id IN ({$accounts})");
    $database->exec("DELETE FROM accounts WHERE id IN ({$accounts})");
    $database->exec("DELETE FROM branches WHERE shop_id IN ({$shops})");
    $database->exec("DELETE FROM shops WHERE id IN ({$shops})");
    $database->prepare('DELETE FROM login_attempts WHERE email LIKE :pattern')->execute(['pattern' => '%' . TEST_EMAIL_DOMAIN]);
}

function ticket_row(PDO $database, int $ticket_id): array
{
    $statement = $database->prepare('SELECT * FROM support_tickets WHERE id = :id');
    $statement->execute(['id' => $ticket_id]);
    return $statement->fetch();
}

function count_where(PDO $database, string $sql, array $params): int
{
    $statement = $database->prepare($sql);
    $statement->execute($params);
    return (int) $statement->fetchColumn();
}

function rows_shown(string $html): int
{
    return substr_count($html, 'data-ticket-row=');
}

/* ---------- Tests ---------- */

function test_access(array $admin, array $shop, int $ticket_id, string $password): void
{
    echo "\nOnly the platform administrator can use the admin support pages\n";
    $manager = new_browser();
    log_in($manager, $shop['manager_email'], $password);
    $branch = new_browser();
    log_in($branch, $shop['branch_email'], $password);
    $visitor = new_browser();
    check('a shop manager cannot open the ticket list (403)', http_request($manager, 'GET', '/admin-support.php', null, false)['status'] === 403);
    check('a shop manager cannot open a ticket (403)', http_request($manager, 'GET', '/admin-ticket.php?id=' . $ticket_id, null, false)['status'] === 403);
    check('a shop manager cannot reply as administrator (403)', post_api($manager, '/api/admin/support-reply.php', ['ticket_id' => $ticket_id, 'message' => 'x'])['status'] === 403);
    check('a branch account cannot change a status (403)', post_api($branch, '/api/admin/support-status.php', ['ticket_id' => $ticket_id, 'status' => 'closed'])['status'] === 403);
    check('visitors are refused (401)', post_api($visitor, '/api/admin/support-reply.php', ['ticket_id' => $ticket_id, 'message' => 'x'])['status'] === 401);
    $wrong = $admin;
    $wrong['csrf'] = 'wrong';
    check('the administrator needs a valid CSRF token (403)', post_api($wrong, '/api/admin/support-reply.php', ['ticket_id' => $ticket_id, 'message' => 'x'])['status'] === 403);

    $admin_page = http_request($admin, 'GET', '/admin.php', null, false)['body'];
    $manager_page = http_request($manager, 'GET', '/overview.php', null, false)['body'];
    check("the administrator's menu opens the admin support page", str_contains($admin_page, 'href="/admin-support.php"'));
    check("the manager's menu still opens the shop support page (not changed)", str_contains($manager_page, 'href="/support.php"') && !str_contains($manager_page, 'admin-support'));
}

function test_list(array $admin, string $suffix, array $shop_a, array $shop_b, array $tickets): void
{
    echo "\nTicket list, search and status filter\n";
    $page = http_request($admin, 'GET', '/admin-support.php?q=' . urlencode($suffix), null, false)['body'];
    check('searching by the subject text finds all 5 test tickets', rows_shown($page) === 5);
    check('the most recently updated ticket is first', strpos($page, 'data-ticket-row="' . $tickets['open_branch'] . '"') < strpos($page, 'data-ticket-row="' . $tickets['closed'] . '"'));
    $start = strpos($page, 'data-ticket-row="' . $tickets['open_branch'] . '"');
    // The inbox list item is compact (subject, shop, ticket number, status, last update); the CR number and the branch
    // are in the selected ticket's "Ticket details"
    $row = substr($page, $start, (int) strpos($page, '</li>', $start) - $start);
    check('a list item shows the ticket number, shop, subject, status and last update',
        str_contains($row, ticket_reference($tickets['open_branch'])) && str_contains($row, 'Shop A')
        && str_contains($row, 'Printer') && str_contains($row, 'data-en="New"') && str_contains($row, 'data-ar="جديد"') && preg_match('/\d{4}-\d{2}-\d{2} \d{2}:\d{2}/', $row) === 1);
    $details_of = function (int $id) use ($admin): string {
        $body = http_request($admin, 'GET', '/admin-support.php?ticket=' . $id, null, false)['body'];
        $start = (int) strpos($body, 'class="ticket-details-list"');
        return substr($body, $start, (int) strpos($body, '</dl>', $start) - $start);
    };
    $details = $details_of($tickets['open_branch']);
    check('the ticket details show the CR number and the branch', str_contains($details, $shop_a['cr']) && str_contains($details, 'Riffa branch'));
    $details = $details_of($tickets['in_progress']);
    check('a ticket sent by the manager (no branch) shows "—" for the branch', !str_contains($details, 'Riffa branch') && str_contains($details, '—'));
    check('subjects are shown as text, never run as HTML (XSS)', !str_contains($page, '<script>alert') && str_contains($page, '&lt;script&gt;alert'));

    $page = http_request($admin, 'GET', '/admin-support.php?status=open&q=' . urlencode($suffix), null, false)['body'];
    check('the "Open" filter shows only the 2 open test tickets', rows_shown($page) === 2);
    $page = http_request($admin, 'GET', '/admin-support.php?status=closed&q=' . urlencode($suffix), null, false)['body'];
    check('the "Closed" filter shows only the closed test ticket', rows_shown($page) === 1 && str_contains($page, 'data-ticket-row="' . $tickets['closed'] . '"'));
    $page = http_request($admin, 'GET', '/admin-support.php?q=' . urlencode('TKT-TEST-' . $suffix . '-5'), null, false)['body'];
    check('searching by ticket number finds that ticket', rows_shown($page) === 1);
    $page = http_request($admin, 'GET', '/admin-support.php?q=' . urlencode(ticket_reference($tickets['shop_b'])), null, false)['body'];
    check('searching by the short reference (TKT-000…) finds that ticket', rows_shown($page) === 1 && str_contains($page, 'data-ticket-row="' . $tickets['shop_b'] . '"'));
    $page = http_request($admin, 'GET', '/admin-support.php?q=' . urlencode('tkt-' . $tickets['shop_b']), null, false)['body'];
    check('the reference also works without zeros or capitals (tkt-14)', str_contains($page, 'data-ticket-row="' . $tickets['shop_b'] . '"'));
    $page = http_request($admin, 'GET', '/admin-support.php?q=' . urlencode($shop_b['cr']), null, false)['body'];
    check('searching by CR number finds that shop\'s ticket', rows_shown($page) === 1 && str_contains($page, 'data-ticket-row="' . $tickets['shop_b'] . '"'));
    $page = http_request($admin, 'GET', '/admin-support.php?q=' . urlencode('no-such-ticket-' . $suffix), null, false)['body'];
    check('no match shows a clear empty message', rows_shown($page) === 0 && str_contains($page, 'No matching tickets'));
    check('searching with % does not match everything', rows_shown(http_request($admin, 'GET', '/admin-support.php?q=%25%25' . $suffix, null, false)['body']) === 0);
}

function test_details_and_replies(PDO $database, array $admin, string $suffix, array $tickets): void
{
    echo "\nTicket details and replies\n";
    $page = http_request($admin, 'GET', '/admin-ticket.php?id=' . $tickets['open_branch'], null, false);
    check('the ticket page shows the description as the first message with sender and role',
        $page['status'] === 200 && str_contains($page['body'], 'Description of Printer') && str_contains($page['body'], 'Branch A') && str_contains($page['body'], 'Branch account'));
    check('an unknown ticket shows "not found" (404)', http_request($admin, 'GET', '/admin-ticket.php?id=999999999', null, false)['status'] === 404);

    $response = post_api($admin, '/api/admin/support-reply.php', ['ticket_id' => $tickets['open_branch'], 'message' => '   ']);
    check('an empty reply is refused', $response['status'] === 422 && ($response['json']['fields']['message'] ?? '') === 'required');
    $response = post_api($admin, '/api/admin/support-reply.php', ['ticket_id' => $tickets['open_branch'], 'message' => str_repeat('a', MAX_SUPPORT_REPLY_LENGTH + 1)]);
    check('a reply longer than 2000 characters is refused', $response['status'] === 422 && ($response['json']['fields']['message'] ?? '') === 'too_long');
    check('refused replies saved nothing', count_where($database, 'SELECT COUNT(*) FROM support_replies WHERE ticket_id = ?', [$tickets['open_branch']]) === 0);

    $before = ticket_row($database, $tickets['open_branch']);
    $reply = "Please restart the printer.\nسنتابع معك.";
    $response = post_api($admin, '/api/admin/support-reply.php', ['ticket_id' => $tickets['open_branch'], 'message' => $reply]);
    $after = ticket_row($database, $tickets['open_branch']);
    check('a valid reply is saved', $response['status'] === 200
        && count_where($database, 'SELECT COUNT(*) FROM support_replies WHERE ticket_id = ? AND message = ?', [$tickets['open_branch'], $reply]) === 1);
    check('replying does NOT change the status (the New ticket stays New)', ($response['json']['status'] ?? '') === 'open' && $after['status'] === 'open');
    check("the ticket's last update time moves forward", $after['updated_at'] > $before['updated_at']);
    check('the reply is in the audit log, and no status change was logged',
        count_where($database, "SELECT COUNT(*) FROM activity_log WHERE record_type = 'support_ticket' AND record_id = ? AND action = 'support_reply_added'", [(string) $tickets['open_branch']]) === 1
        && count_where($database, "SELECT COUNT(*) FROM activity_log WHERE record_type = 'support_ticket' AND record_id = ? AND action = 'support_status_changed'", [(string) $tickets['open_branch']]) === 0);

    $page = http_request($admin, 'GET', '/admin-ticket.php?id=' . $tickets['open_branch'] . '&saved=reply', null, false)['body'];
    check('after reloading, the reply is in the conversation with the administrator as sender',
        str_contains($page, 'Please restart the printer.') && str_contains($page, 'message-admin') && str_contains($page, 'Platform administrator'));
    check('the success message is shown', str_contains($page, 'The reply was sent and saved.'));
    $list = http_request($admin, 'GET', '/admin-support.php?q=' . urlencode($suffix), null, false)['body'];
    check('the replied ticket moves to the top of the list (latest update)', strpos($list, 'data-ticket-row=') === strpos($list, 'data-ticket-row="' . $tickets['open_branch'] . '"'));

    $response = post_api($admin, '/api/admin/support-reply.php', ['ticket_id' => $tickets['closed'], 'message' => 'Hello?']);
    check('a closed ticket cannot get replies', $response['status'] === 409 && ($response['json']['error'] ?? '') === 'TICKET_CLOSED'
        && count_where($database, 'SELECT COUNT(*) FROM support_replies WHERE ticket_id = ?', [$tickets['closed']]) === 0);
    $page = http_request($admin, 'GET', '/admin-ticket.php?id=' . $tickets['closed'], null, false)['body'];
    check('a closed ticket page has no reply form and explains why', !str_contains($page, 'id="reply-form"') && str_contains($page, 'This ticket is closed'));
    check('replying to a ticket that does not exist answers 404', post_api($admin, '/api/admin/support-reply.php', ['ticket_id' => 999999999, 'message' => 'x'])['status'] === 404);
}

function test_status_changes(PDO $database, array $admin, array $tickets): void
{
    echo "\nStatus changes\n";
    $id = $tickets['in_progress'];
    $change = fn (string $status) => post_api($admin, '/api/admin/support-status.php', ['ticket_id' => $id, 'status' => $status]);

    check('an unknown status is refused', ($change('deleted')['json']['fields']['status'] ?? '') === 'invalid_choice');
    check('in progress -> open is not allowed', $change('open')['status'] === 409 && ticket_row($database, $id)['status'] === 'in_progress');
    check('in progress -> resolved', $change('resolved')['status'] === 200 && ticket_row($database, $id)['status'] === 'resolved');
    check('resolved -> in progress (the problem came back)', $change('in_progress')['status'] === 200 && ticket_row($database, $id)['status'] === 'in_progress');
    check('in progress -> closed', $change('closed')['status'] === 200 && ticket_row($database, $id)['status'] === 'closed');
    $response = $change('in_progress');
    check('a closed ticket cannot change status', $response['status'] === 409 && ($response['json']['error'] ?? '') === 'TICKET_CLOSED' && ticket_row($database, $id)['status'] === 'closed');
    $statement = $database->prepare("SELECT details FROM activity_log WHERE record_type = 'support_ticket' AND record_id = ? AND action = 'support_status_changed' ORDER BY id");
    $statement->execute([(string) $id]);
    $details = $statement->fetchAll(PDO::FETCH_COLUMN);
    check('each status change is in the audit log with old and new status (3 changes)', count($details) === 3
        && str_ends_with($details[0], 'in_progress → resolved') && str_ends_with($details[2], 'in_progress → closed'));

    $page = http_request($admin, 'GET', '/admin-ticket.php?id=' . $tickets['resolved'], null, false)['body'];
    check('the status menu offers only the allowed changes (resolved: in progress, closed)',
        str_contains($page, '<option value="in_progress"') && str_contains($page, '<option value="closed"') && !str_contains($page, '<option value="open"'));
    $response = post_api($admin, '/api/admin/support-status.php', ['ticket_id' => $tickets['shop_b'], 'status' => 'in_progress']);
    check('an explicit action moves a New ticket to In progress', $response['status'] === 200 && ticket_row($database, $tickets['shop_b'])['status'] === 'in_progress');
    post_api($admin, '/api/admin/support-status.php', ['ticket_id' => $tickets['shop_b'], 'status' => 'resolved']);
    $database->prepare("UPDATE support_tickets SET status = 'open' WHERE id = ?")->execute([$tickets['shop_b']]);   // Back to New for the count below
    check('a resolved ticket can be closed directly', post_api($admin, '/api/admin/support-status.php', ['ticket_id' => $tickets['resolved'], 'status' => 'closed'])['status'] === 200);
}

/* ---------- Run ---------- */

$database = get_database_connection();
$outbox_before = count(glob(__DIR__ . '/../storage/outbox/*') ?: []);
$real_tickets = $database->query("SELECT t.id, t.status, t.updated_at FROM support_tickets t JOIN shops s ON s.id = t.shop_id WHERE s.cr_number NOT LIKE 'TEST-%' ORDER BY t.id")->fetchAll();
$open_before = count_open_tickets();

try {
    $admin_email = 'admin-' . $suffix . TEST_EMAIL_DOMAIN;
    new_account($database, 'admin', null, null, $admin_email, 'Test administrator', $password);
    $admin = new_browser('musagh_lang=en');
    log_in($admin, $admin_email, $password);

    $shop_a = new_shop($database, 'A', $suffix, $password);
    $shop_b = new_shop($database, 'B', $suffix, $password);
    $number = fn (int $n) => 'TKT-TEST-' . $suffix . '-' . $n;
    $tickets = [
        'open_branch' => new_ticket($database, $shop_a, true, $number(1), 'Printer not working ' . $suffix, 'open', '5'),
        'in_progress' => new_ticket($database, $shop_a, false, $number(2), 'Invoice question ' . $suffix, 'in_progress', '60'),
        'resolved'    => new_ticket($database, $shop_a, true, $number(3), '<script>alert(1)</script> ' . $suffix, 'resolved', '120'),
        'closed'      => new_ticket($database, $shop_a, false, $number(4), 'Old request ' . $suffix, 'closed', '600'),
        'shop_b'      => new_ticket($database, $shop_b, true, $number(5), 'Scanner setup ' . $suffix, 'open', '30'),
    ];

    echo "\nDashboard count\n";
    check('the dashboard counts the 3 new open / in-progress test tickets (resolved and closed are not counted)', count_open_tickets() === $open_before + 3);
    check('the dashboard page shows that number', str_contains(http_request($admin, 'GET', '/admin.php', null, false)['body'], 'data-count="' . ($open_before + 3) . '"'));

    test_access($admin, $shop_a, $tickets['open_branch'], $password);
    test_list($admin, $suffix, $shop_a, $shop_b, $tickets);
    test_details_and_replies($database, $admin, $suffix, $tickets);
    test_status_changes($database, $admin, $tickets);

    echo "\nDashboard count after the changes\n";
    // open_branch still New (counted), in_progress -> closed, shop_b still New: 2 counted
    check('closing tickets lowers the count of New + In progress (now 2 of the test tickets)', count_open_tickets() === $open_before + 2);
} finally {
    remove_test_data($database, $suffix);
}

echo "\nCleanup\n";
check('all test tickets, shops and accounts were removed', (int) $database->query("SELECT COUNT(*) FROM support_tickets WHERE ticket_number LIKE 'TKT-TEST-{$suffix}-%'")->fetchColumn() === 0
    && (int) $database->query("SELECT COUNT(*) FROM shops WHERE cr_number LIKE 'TEST-%-{$suffix}'")->fetchColumn() === 0);
check('real tickets are untouched', $database->query("SELECT t.id, t.status, t.updated_at FROM support_tickets t JOIN shops s ON s.id = t.shop_id WHERE s.cr_number NOT LIKE 'TEST-%' ORDER BY t.id")->fetchAll() === $real_tickets);
check('no email or notification was written to the outbox', count(glob(__DIR__ . '/../storage/outbox/*') ?: []) === $outbox_before);
check('the dashboard count is back to its value before the test', count_open_tickets() === $open_before);

print_summary_and_exit();
