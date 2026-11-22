<?php
/*
 * POST /api/customer-display/heartbeat.php   (cashier: signed in, "sell" permission, CSRF token)
 * Headers: X-Cashier-Context, X-Cashier-Nonce (only THIS tab's display is changed)
 * Sent every few seconds while the cashier page is open. Without it for 45 seconds, the display shows
 * "not connected" instead of an old quotation. Answers DISPLAY_NOT_OPEN when the display was closed or revoked.
 * "device": "waiting" (QR link not used yet), "expired" (QR link unused and too old) or "ready".
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/customer_display.php';

require_post_method();
[$account, $display] = require_cashier_display_api();

touch_cashier_display($display);
send_json(['open' => true, 'version' => (int) $display['state_version'], 'device' => display_device_status($display)]);
