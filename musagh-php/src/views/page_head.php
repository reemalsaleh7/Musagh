<?php
/*
 * Shared <head> for every page. Prints the CSRF token so JavaScript can send it with API calls.
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/icons.php';
require_once __DIR__ . '/../app_version.php';

function render_page_head(string $title): void
{
    ?>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="csrf-token" content="<?= escape_html(get_csrf_token()) ?>">
  <meta name="app-version" content="<?= escape_html(app_version()) ?>">
  <title><?= escape_html($title) ?></title>
  <meta name="theme-color" content="#4B191B">
  <link rel="icon" type="image/png" href="/favicon.png">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Arabic:wght@400;500;600;700&family=Inter:wght@400;500;600;700&display=swap">
  <link rel="stylesheet" href="<?= escape_html(versioned_asset('/assets/css/main.css')) ?>">
    <?php
}

/** Scripts every page needs: the shared dictionary, language switch and API helper. */
function render_common_scripts(): void
{
    $translations_json = json_encode(get_translations(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    ?>
  <script>const TRANSLATIONS = <?= $translations_json ?>;</script>
  <script src="<?= escape_html(versioned_asset('/assets/js/i18n.js')) ?>"></script>
  <script src="<?= escape_html(versioned_asset('/assets/js/api.js')) ?>"></script>
    <?php
}
