<?php
/*
 * Manager dashboard: sales, profits, inventory and transfers (FR24).
 * The menu item exists now; its features are added in a later migration stage.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';

$account = require_capability_page('overview');
render_coming_soon_page($account, '/overview.php', 'nav.overview');
