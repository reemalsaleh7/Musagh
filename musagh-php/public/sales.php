<?php
/*
 * Sales and pricing (FR16-FR19). Requires the sell permission.
 * Stage 2: temporary page that proves the server-side permission check.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';

$account = require_capability_page('sell');
$page_title = ['ar' => 'البيع والتسعير', 'en' => 'Sales & Pricing'];
require __DIR__ . '/../src/views/stage_placeholder.php';
