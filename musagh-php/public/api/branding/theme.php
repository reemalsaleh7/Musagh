<?php
/*
 * Save or reset the shop's colour theme (shop manager only, always the manager's own shop).
 * POST JSON: { action: "save", primary: "#rrggbb", accent: "#rrggbb" | null }  or  { action: "reset" } (back to Musagh).
 * The colours are checked again here (src/theme.php). A colour that fails WCAG AA is refused (422 THEME_CONTRAST)
 * with the nearest accessible suggestion for each failing colour, so the manager can choose it.
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/theme.php';

require_post_method();
$account = require_capability_api('settings');
require_valid_csrf_token();
if ($account['role'] !== 'manager' || $account['shop_id'] === null) {
    send_json(['error' => 'FORBIDDEN'], 403);
}
if (!theme_schema_ready()) {
    send_json(['error' => 'SERVICE_UNAVAILABLE'], 503);   // Migration 012 not applied yet
}
$data = read_json_body();
$action = ($data['action'] ?? '') === 'reset' ? 'reset' : 'save';
$primary = null;
$accent = null;
if ($action === 'save') {
    $primary = strtolower(trim((string) ($data['primary'] ?? '')));
    $accent_raw = $data['accent'] ?? null;
    $accent = $accent_raw === null || $accent_raw === '' ? null : strtolower(trim((string) $accent_raw));
    if (!theme_hex_ok($primary) || ($accent !== null && !theme_hex_ok($accent))) {
        send_json(['error' => 'VALIDATION', 'fields' => ['primary' => theme_hex_ok($primary) ? null : 'invalid', 'accent' => $accent === null || theme_hex_ok($accent) ? null : 'invalid']], 422);
    }
    $problems = theme_problems($primary, $accent);
    if ($problems !== []) {
        send_json(['error' => 'THEME_CONTRAST', 'suggestions' => $problems], 422);
    }
}
$database = get_database_connection();
$database->prepare('UPDATE shops SET theme_primary = :p, theme_accent = :a WHERE id = :id')
    ->execute(['p' => $primary, 'a' => $accent, 'id' => (int) $account['shop_id']]);
log_activity($account, $action === 'reset' ? 'theme_reset' : 'theme_saved', 'shop', (string) $account['shop_id'],
    $action === 'reset' ? 'Musagh colours' : ($primary . ($accent ? ' / ' . $accent : '')));
send_json(['saved' => true, 'tokens' => $action === 'reset' ? [] : theme_tokens($primary, $accent)]);
