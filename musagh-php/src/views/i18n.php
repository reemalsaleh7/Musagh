<?php
/*
 * Arabic / English on the server.
 *
 * The dictionary lives in public/assets/lang/translations.json and is shared with JavaScript.
 * The chosen language is kept in the "musagh_lang" cookie, so PHP renders the page in the right
 * language and direction straight away. JavaScript (assets/js/i18n.js) switches it without reloading.
 *
 * Every translatable element carries both languages, e.g.
 *     <span data-ar="المخزون" data-en="Inventory">المخزون</span>
 */

function get_page_language(): string
{
    return ($_COOKIE['musagh_lang'] ?? 'ar') === 'en' ? 'en' : 'ar';
}

function get_translations(): array
{
    static $translations = null;
    if ($translations === null) {
        $json = file_get_contents(__DIR__ . '/../../public/assets/lang/translations.json');
        $translations = json_decode($json, true) ?? [];
    }
    return $translations;
}

/** Text for a dictionary key in the page language. */
function t(string $key): string
{
    $entry = get_translations()[$key] ?? [$key, $key];
    return get_page_language() === 'ar' ? $entry[0] : $entry[1];
}

/** Picks the Arabic or English text. */
function tx(string $arabic, string $english): string
{
    return get_page_language() === 'ar' ? $arabic : $english;
}

function escape_html(?string $text): string
{
    return htmlspecialchars($text ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** An element with both languages, shown in the page language. */
function bilingual(string $arabic, string $english, string $tag = 'span', string $class = ''): string
{
    $class_attribute = $class === '' ? '' : ' class="' . escape_html($class) . '"';
    return '<' . $tag . $class_attribute
        . ' data-ar="' . escape_html($arabic) . '" data-en="' . escape_html($english) . '">'
        . escape_html(tx($arabic, $english)) . '</' . $tag . '>';
}

/** An element for a dictionary key, shown in the page language. */
function translated(string $key, string $tag = 'span', string $class = ''): string
{
    $entry = get_translations()[$key] ?? [$key, $key];
    return bilingual($entry[0], $entry[1], $tag, $class);
}

/** A stored bilingual value such as a shop or branch name ($row['name_ar'], $row['name_en']). */
function bilingual_field(array $row, string $field, string $tag = 'span', string $class = ''): string
{
    $arabic = (string) ($row[$field . '_ar'] ?? '');
    $english = (string) ($row[$field . '_en'] ?? '');
    return bilingual($arabic !== '' ? $arabic : $english, $english !== '' ? $english : $arabic, $tag, $class);
}

/** Opening <html> tag with the right language and direction. */
function html_open_tag(): string
{
    $language = get_page_language();
    return '<html lang="' . $language . '" dir="' . ($language === 'ar' ? 'rtl' : 'ltr') . '">';
}
