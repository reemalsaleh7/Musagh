<?php
/*
 * Shared pieces for showing activity log entries (dashboard and activity log page).
 */

require_once __DIR__ . '/components.php';

/**
 * The event name in both languages (activity.<action> in the dictionary).
 * An event without a translation shows "Other event" with its code, never a bare identifier.
 */
function activity_label(string $action): string
{
    if (isset(get_translations()['activity.' . $action])) {
        return translated('activity.' . $action);
    }
    return translated('activity.other') . ' <span class="ltr code-text small-text">' . escape_html($action) . '</span>';
}

/** Events whose details field holds a code (activity.detail.<code>) instead of free text. */
const ACTIVITY_DETAIL_CODE_ACTIONS = ['password_reset_requested'];

/** The details of an entry as safe HTML: a translated code, or the text (shortened when $max_width > 0). */
function activity_details_html(string $action, string $details, int $max_width = 0): string
{
    if (in_array($action, ACTIVITY_DETAIL_CODE_ACTIONS, true) && isset(get_translations()['activity.detail.' . $details])) {
        return translated('activity.detail.' . $details);
    }
    return escape_html($max_width > 0 ? mb_strimwidth($details, 0, $max_width, '…') : $details);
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
