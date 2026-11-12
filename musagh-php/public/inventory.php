<?php
/*
 * Inventory (FR09-FR12). Any shop account may view.
 * Stage 2: temporary page that proves the server-side permission check.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';

$account = require_capability_page('view_inventory');
$page_title = ['ar' => 'المخزون', 'en' => 'Inventory'];
require __DIR__ . '/../src/views/stage_placeholder.php';
