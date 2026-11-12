<?php
/*
 * Insights: AI assistant and gold price forecasts (FR26, FR27).
 * The menu item exists now; its features are added in a later migration stage.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';

$account = require_capability_page('insights');
render_coming_soon_page($account, '/insights.php', 'nav.insights');
