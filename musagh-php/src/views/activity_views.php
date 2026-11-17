<?php
/*
 * Shared pieces for showing activity log entries (dashboard and activity log page).
 */

require_once __DIR__ . '/components.php';

/** The event name in both languages (activity.<action> in the dictionary), or the raw name. */
function activity_label(string $action): string
{
    return isset(get_translations()['activity.' . $action]) ? translated('activity.' . $action) : escape_html($action);
}

/** "Item #12", "Branch #3" ... or '' when the entry has no record. */
function record_label(string $record_type, string $record_id): string
{
    if ($record_type === '') {
        return '';
    }
    $type = isset(get_translations()['record.' . $record_type]) ? translated('record.' . $record_type) : escape_html($record_type);
    return $type . ($record_id === '' ? '' : ' <span class="ltr num">#' . escape_html($record_id) . '</span>');
}
