<?php
/*
 * A shop or branch logo, for signed-in accounts of THAT shop only (src/branding.php: read_logo_for_account).
 * GET ?shop=<id> or ?branch=<id> (&v=<cache key>; &original=1 for the kept original, manager only).
 * Anything else, or another shop's logo, answers 404.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/branding.php';

$account = require_signed_in_page();
$kind = isset($_GET['branch']) ? 'branch' : 'shop';
$id = (string) ($_GET[$kind] ?? '');
$logo = ctype_digit($id) && strlen($id) <= 18 ? read_logo_for_account($account, $kind, (int) $id) : null;
// &original=1: the kept original upload (for the manager's logo editor only), same shop rules
if ($logo !== null && ($_GET['original'] ?? '') === '1') {
    require_once __DIR__ . '/../src/logo_edit.php';
    $logo = $account['role'] === 'manager' ? read_logo_file(logo_edit_state($logo['file_name'])['original'], $kind) : null;
}

header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; sandbox");
header('Cross-Origin-Resource-Policy: same-origin');
if ($logo === null) {
    http_response_code(404);
    header('Cache-Control: no-store');
    exit;
}
header('Content-Type: ' . $logo['type']);
header('Content-Length: ' . strlen($logo['bytes']));
header('Cache-Control: private, max-age=86400');   // The URL changes (?v=) when the logo changes
echo $logo['bytes'];
