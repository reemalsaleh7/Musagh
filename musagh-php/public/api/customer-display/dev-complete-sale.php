<?php
/*
 * POST /api/customer-display/dev-complete-sale.php   DEVELOPMENT ONLY (server started with MUSAGH_DEV_TOOLS=1)
 * body: { "seq": ..., "outcome": "success" | "failure" }
 *
 * Headers: X-Cashier-Context, X-Cashier-Nonce (the tab whose sale ends)
 *
 * Simulates the END of a sale for the test harness. It does NOT save any sale, invoice or stock change.
 *   success -> what the real sales endpoint must do after its COMMIT: show_customer_display_thank_you()
 *   failure -> what it must do when saving fails: nothing on the display (the quotation stays), and an error
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/customer_display.php';

if (!dev_tools_enabled()) {
    send_json(['error' => 'NOT_FOUND'], 404);
}
require_post_method();
[$account, $display] = require_cashier_display_api();

$data = read_json_body();
$seq = read_display_seq($data);
if (($data['outcome'] ?? '') === 'failure') {
    send_json(['error' => 'SALE_SAVE_FAILED'], 500);   // The display is NOT changed
}
$version = show_customer_display_thank_you($display, $seq);   // The display of THIS tab only
if ($version === null) {
    send_json(['error' => 'STALE_UPDATE'], 409);
}
send_json(['version' => $version]);
