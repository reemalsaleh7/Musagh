<?php
/*
 * POST /api/customer-display/publish.php   (cashier: signed in, "sell" permission, CSRF token)
 * Headers: X-Cashier-Context, X-Cashier-Nonce (only THIS tab's display is changed)
 * body: { "seq": 1731712345000123, "item_codes": ["MS-10001", ...], "discount_bhd": "5.000" }
 *
 * Prices the current cart on the server and shows it on THIS cashier's display. The answer contains the
 * same quotation the display shows, so the cashier and the customer always see identical numbers.
 * An empty cart shows the welcome screen. An update older than the last one applied is ignored (STALE_UPDATE).
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/customer_display.php';

require_post_method();
[$account, $display] = require_cashier_display_api();

$data = read_json_body();
$seq = read_display_seq($data);
$codes = $data['item_codes'] ?? [];
if (!is_array($codes) || array_filter($codes, fn ($code) => !is_string($code)) !== []) {
    send_json(['error' => 'VALIDATION'], 422);
}
$discount_text = trim((string) ($data['discount_bhd'] ?? ''));
$discount_fils = $discount_text === '' ? 0 : parse_bhd_to_fils($discount_text);
if ($discount_fils === null) {
    send_json(['error' => 'VALIDATION', 'fields' => ['discount_bhd' => 'invalid_amount']], 422);
}

if ($codes === []) {
    $version = clear_customer_display($display, $seq);
    $quotation = null;
} else {
    $result = build_sale_quotation($account, (int) $display['branch_id'], $codes, $discount_fils);
    if (isset($result['error'])) {
        send_json(['error' => $result['error'], 'code' => $result['code'] ?? null], 422);   // The display keeps its last state
    }
    $published = publish_customer_display_quotation($display, $seq, $result['quotation'], $result['items']);
    $version = $published['version'];
    $quotation = $published['quotation'];
}

if ($version === null) {
    send_json(['error' => 'STALE_UPDATE'], 409);
}
send_json(['version' => $version, 'quotation' => $quotation]);
