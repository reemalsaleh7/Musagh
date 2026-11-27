<?php
/*
 * /api/notifications.php - the signed-in account's own notifications (src/notifications.php).
 *   GET  ?list=1  -> {unread, support, items: [...]}     GET (no list) -> {unread, support} (light polling)
 *   POST {action: "read", id}  -> {link}   (opening one item)      POST {action: "read_all"} -> {}
 * Opening the bell lists items without changing their read state. CSRF on POST; never another account's rows.
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';
require_once __DIR__ . '/../../src/notifications.php';

$account = require_signed_in_api();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // Register monitoring (open overnight, differences not reviewed): created once each, at most every 5 minutes
    if ($account['role'] === 'manager' && $account['shop_id'] !== null) {
        require_once __DIR__ . '/../../src/cash_register_review.php';
        register_monitor_sweep((int) $account['shop_id']);
    }
    $out = notification_counts($account);
    if (($_GET['list'] ?? '') === '1') {
        $out['items'] = array_map(fn ($row) => [
            'id' => (int) $row['id'], 'kind' => $row['kind'], 'title_ar' => $row['title_ar'], 'title_en' => $row['title_en'],
            'body' => $row['body'], 'created_at' => gmdate('c', strtotime($row['created_at'])), 'read' => $row['read_at'] !== null,
            'branch' => $row['branch_name_ar'] === null ? null : [$row['branch_name_ar'], $row['branch_name_en'] ?: $row['branch_name_ar']],
            'shop' => $account['role'] === 'admin' && $row['shop_name_ar'] !== null ? [$row['shop_name_ar'], $row['shop_name_en'] ?: $row['shop_name_ar']] : null,
        ], list_notifications($account));
    }
    send_json($out);
}

require_post_method();
require_valid_csrf_token();
$data = read_json_body();
$action = (string) ($data['action'] ?? '');
if ($action === 'read') {
    $id = ctype_digit((string) ($data['id'] ?? '')) ? (int) $data['id'] : 0;
    $link = mark_notification_read($account, $id);
    if ($link === null) {
        send_json(['error' => 'NOT_FOUND'], 404);
    }
    // Only local pages are ever stored; checked again before it is handed to the browser
    send_json(['link' => preg_match('#^/[A-Za-z0-9_\-./?=&\#]*$#', $link) === 1 ? $link : '/'] + notification_counts($account));
}
if ($action === 'read_all') {
    mark_all_notifications_read($account);
    send_json(notification_counts($account));
}
send_json(['error' => 'VALIDATION'], 422);
