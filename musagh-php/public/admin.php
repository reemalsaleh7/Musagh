<?php
/*
 * Platform administrator overview (FR02, FR03, FR30). Administrators only.
 * Stage 2: temporary page that proves the server-side permission check.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';

$account = require_capability_page('admin');
$page_title = ['ar' => 'لوحة مسؤول المنصة', 'en' => 'Platform administration'];
require __DIR__ . '/../src/views/stage_placeholder.php';
