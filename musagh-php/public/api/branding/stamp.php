<?php
/*
 * POST /api/branding/stamp.php   (shop manager, Settings)
 *   multipart action=upload, stamp=<file>   -> stores the shop's real stamp (PNG / JPEG / WebP up to 10 MB, re-drawn)
 *             (&enable=1: "Approve and use on new invoices": stored and switched on together; used by the stamp designer)
 *   action=remove                           -> removes it (printing turns off)
 *   action=enable | disable                 -> prints it on NEW invoices, or not (issued invoices keep what they had)
 * CSRF required; the shop is always the manager's own.
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/invoice_identity.php';

require_post_method();
$account = require_capability_api('settings');
require_valid_csrf_token();
if ($account['role'] !== 'manager' || !invoice_identity_ready()) {
    send_json(['error' => $account['role'] !== 'manager' ? 'FORBIDDEN' : 'SERVICE_UNAVAILABLE'], $account['role'] !== 'manager' ? 403 : 503);
}
$action = (string) ($_POST['action'] ?? '');
if ($action === 'upload') {
    $result = store_shop_stamp($account, $_FILES['stamp'] ?? ['error' => UPLOAD_ERR_NO_FILE, 'size' => 0, 'tmp_name' => '']);
    if (!isset($result['error']) && ($_POST['enable'] ?? '') === '1') {
        $result = set_shop_stamp_enabled($account, true) + ['image' => $result['image'] ?? null];
    }
} elseif ($action === 'remove') {
    remove_shop_stamp($account);
    $result = ['saved' => true];
} elseif ($action === 'enable' || $action === 'disable') {
    $result = set_shop_stamp_enabled($account, $action === 'enable');
} else {
    send_json(['error' => 'VALIDATION'], 422);
}
if (isset($result['error'])) {
    send_json(['error' => $result['error']], $result['error'] === 'SERVER_ERROR' ? 500 : 422);
}
send_json($result + ['stamp' => shop_stamp((int) $account['shop_id'])]);
