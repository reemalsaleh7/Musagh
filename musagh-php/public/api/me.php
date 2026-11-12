<?php
/*
 * GET /api/me.php
 * Returns the signed-in account and what it is allowed to do, or 401.
 */

require_once __DIR__ . '/../../src/api_bootstrap.php';

$account = require_signed_in_api();
send_json(['account' => get_public_account_details($account)]);
