<?php
/*
 * POST /api/subscription/notices-read.php   (shop manager, CSRF token)
 * Marks the manager's own shop's subscription reminders as read. Works while access is restricted.
 */

require_once __DIR__ . '/../../../src/api_bootstrap.php';
require_once __DIR__ . '/../../../src/subscription_billing.php';

require_post_method();
$manager = require_capability_api('subscription');
require_billing_schema(true);
require_valid_csrf_token();
send_json(['marked' => mark_subscription_notices_read($manager, (int) $manager['shop_id'])]);
