<?php
/*
 * Manager dashboard (FR24). Managers only.
 * Stage 2: temporary page that proves the server-side permission check.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';

$account = require_capability_page('overview');
$page_title = ['ar' => 'نظرة عامة', 'en' => 'Overview'];
require __DIR__ . '/../src/views/stage_placeholder.php';
