<?php
/*
 * Shared <head> for every page. Prints the CSRF token so JavaScript can send it with API calls.
 */

function escape_html(?string $text): string
{
    return htmlspecialchars($text ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function render_page_head(string $title): void
{
    ?>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="csrf-token" content="<?= escape_html(get_csrf_token()) ?>">
  <title><?= escape_html($title) ?></title>
  <meta name="theme-color" content="#4B191B">
  <link rel="icon" type="image/png" href="/favicon.png">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Arabic:wght@400;500;600;700&family=Inter:wght@400;500;600;700&display=swap">
  <link rel="stylesheet" href="/assets/css/main.css">
    <?php
}

/** Scripts every page needs (translations, language switch, API helper). */
function render_common_scripts(): void
{
    ?>
  <script src="/assets/js/translations.js"></script>
  <script src="/assets/js/i18n.js"></script>
  <script src="/assets/js/api.js"></script>
    <?php
}
