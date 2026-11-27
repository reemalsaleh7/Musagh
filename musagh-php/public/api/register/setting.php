<?php
/*
 * POST /api/register/setting.php   body: { "require_open_register": true | false }
 * Turns "require an open register to sell" on or off for the manager's shop (src/cash_register.php,
 * register_set_required). Manager only (capability 'settings'), CSRF required. Logged as a settings change.
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/validation.php';
require_once __DIR__ . '/../../../src/activity.php';
require_once __DIR__ . '/../../../src/cash_register.php';

require_post_method();
$manager = require_capability_api('settings');
require_valid_csrf_token();
if (!register_schema_ready()) {
    send_json(['error' => 'REGISTER_UNAVAILABLE'], 503);
}
$body = read_json_body();
if (!is_bool($body['require_open_register'] ?? null)) {
    send_json(['error' => 'VALIDATION'], 422);
}
register_set_required($manager, read_boolean($body, 'require_open_register'));
send_json(['saved' => true, 'require_open_register' => read_boolean($body, 'require_open_register')]);
