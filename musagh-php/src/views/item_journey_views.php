<?php
/*
 * Display pieces of the item journey, shared by the journey page (public/item-journey.php) and the inventory side panel
 * (public/item-panel.php): event titles, the short one-line summary of an event, the item's status line, and isolated
 * numbers / dates. Events come from journey_events() in src/item_journey.php (access already checked there).
 */

require_once __DIR__ . '/../money.php';

const JOURNEY_TITLES = [
    'registered' => ['تسجيل القطعة', 'Item registered'], 'edited' => ['تعديل بيانات القطعة', 'Item details edited'],
    'photo_changed' => ['تغيير صورة القطعة', 'Photo changed'], 'photo_removed' => ['إزالة صورة القطعة', 'Photo removed'],
    'archived' => ['إخراج من البيع (أرشفة)', 'Taken off sale (archived)'], 'restored' => ['إعادة إلى البيع', 'Back on sale (restored)'],
    'released' => ['إعادة للمخزون بعد الفحص', 'Back in stock after inspection'],
    'dispatched' => ['إرسال تحويل', 'Transfer sent'], 'received' => ['استلام التحويل', 'Transfer received'],
    'issue' => ['الإبلاغ عن مشكلة في التحويل', 'Transfer issue reported'], 'resolved' => ['حل مشكلة التحويل', 'Transfer issue resolved'],
    'discount_requested' => ['طلب خصم', 'Discount requested'], 'discount_approved' => ['الموافقة على الخصم', 'Discount approved'],
    'discount_rejected' => ['رفض الخصم', 'Discount rejected'], 'sold' => ['البيع', 'Sold'],
    'return_requested' => ['طلب إرجاع', 'Return requested'], 'return_approved' => ['الموافقة على الإرجاع', 'Return approved'],
    'return_rejected' => ['رفض الإرجاع', 'Return rejected'], 'refunded' => ['رد المبلغ', 'Refund paid'],
];
const JOURNEY_KIND_LABELS = [
    'register' => ['التسجيل', 'Registration'], 'edit' => ['التعديلات', 'Edits'], 'status' => ['البيع والمخزون', 'On sale / stock'],
    'transfer' => ['التحويلات', 'Transfers'], 'discount' => ['الخصومات', 'Discounts'], 'sale' => ['البيع', 'Sale'], 'return' => ['الإرجاع', 'Returns'],
];
const JOURNEY_FIELDS = [
    'type' => ['النوع', 'Type'], 'karat' => ['العيار', 'Karat'], 'weight' => ['الوزن', 'Weight'], 'making basis' => ['طريقة المصنعية', 'Making charge basis'],
    'making value' => ['المصنعية', 'Making charge'], 'fees' => ['الرسوم', 'Fees'], 'purchase cost' => ['تكلفة الشراء', 'Purchase cost'],
    'description (AR)' => ['الوصف (عربي)', 'Description (AR)'], 'description (EN)' => ['الوصف (EN)', 'Description (EN)'], 'supplier' => ['المورد', 'Supplier'],
];
// The tone of an event (meaning colours, never the shop colour); neutral for ordinary facts
const JOURNEY_TONES = ['discount_approved' => 'success', 'return_approved' => 'success', 'resolved' => 'success', 'received' => 'success',
    'discount_rejected' => 'danger', 'return_rejected' => 'danger', 'issue' => 'warning', 'archived' => 'warning', 'sold' => 'info', 'refunded' => 'info'];
const JOURNEY_CONDITIONS = ['good' => ['حالة القطعة: سليمة', 'Item condition: good'], 'damaged' => ['حالة القطعة: تالفة', 'Item condition: damaged'],
    'needs_inspection' => ['حالة القطعة: تحتاج فحصًا', 'Item condition: needs inspection']];

/** An amount with its unit; the number is isolated left-to-right and never separated from the unit. */
function journey_bhd(?int $fils): string
{
    return $fils === null ? '—' : '<span class="nowrap"><bdi dir="ltr" class="num">' . escape_html(format_fils_as_bhd_display($fils)) . '</bdi> ' . bilingual('د.ب', 'BHD') . '</span>';
}

/** Date and time (Bahrain), isolated left-to-right. */
function journey_when(string $at): string
{
    $time = (new DateTimeImmutable($at))->setTimezone(new DateTimeZone('Asia/Bahrain'));
    return '<time datetime="' . escape_html($time->format('c')) . '"><bdi dir="ltr" class="num">' . escape_html($time->format('Y-m-d H:i')) . '</bdi></time>';
}

/** A stored [Arabic, English] name. */
function journey_name(?array $pair): string
{
    return $pair === null ? '—' : bilingual((string) $pair[0], (string) ($pair[1] !== '' && $pair[1] !== null ? $pair[1] : $pair[0]));
}

/** A saved edit value: a number with its unit (number LTR, unit in the page language), or text in its own direction. */
function journey_value(string $value): string
{
    if (preg_match('/^(-?[0-9][0-9.,]*%?) (g|BHD)$/', $value, $m)) {
        return '<span class="nowrap"><bdi dir="ltr" class="num">' . escape_html($m[1]) . '</bdi> ' . ($m[2] === 'g' ? bilingual('غ', 'g') : bilingual('د.ب', 'BHD')) . '</span>';
    }
    return '<bdi dir="auto">' . escape_html($value) . '</bdi>';
}

/** The arrow between two values ("from -> to"), mirrored in Arabic, with a spoken word for screen readers. */
function journey_arrow(): string
{
    return ' <span class="dir-arrow" aria-hidden="true">→</span><span class="visually-hidden">' . escape_html(tx('إلى', 'to')) . '</span> ';
}

/** The event title. */
function journey_title(array $event): string
{
    return bilingual(...JOURNEY_TITLES[$event['type']]);
}

/** Who did it (or "not recorded"). */
function journey_actor(array $event): string
{
    return $event['actor_name'] !== null ? journey_name($event['actor_name']) : bilingual('غير مسجل', 'Not recorded', 'span', 'muted-text');
}

/**
 * The short summary of an event, in HTML ('' when there is nothing to add). $short = true for the side panel: one line,
 * edits list only the changed field names.
 */
function journey_summary(array $event, array $item, bool $short = false): string
{
    $d = $event['data'];
    $note = fn (string $text) => '<span dir="auto">' . escape_html($text) . '</span>';
    switch ($event['type']) {
        case 'registered':
            if (!empty($d['from_item'])) {
                return bilingual('من بيانات القطعة (لا يوجد سجل تسجيل أقدم).', 'From the item record (no older registration entry).', 'span', 'muted-text');
            }
            return trim((string) $item['supplier']) !== '' && !$short ? bilingual('المورد الحالي: ', 'Current supplier: ') . $note((string) $item['supplier']) : '';
        case 'edited':
            if ($d['hidden']) {
                return bilingual('تعديل بيانات لا تظهر لهذا الحساب.', 'An edit not shown to this account.', 'span', 'muted-text');
            }
            if ($short) {
                return implode('، ', array_map(fn ($c) => bilingual(...(JOURNEY_FIELDS[$c['field']] ?? [$c['field'], $c['field']])), $d['changes']));
            }
            $rows = '';
            foreach ($d['changes'] as $c) {
                $rows .= '<li><span class="journey-field">' . bilingual(...(JOURNEY_FIELDS[$c['field']] ?? [$c['field'], $c['field']])) . '</span> '
                    . journey_value($c['old']) . journey_arrow() . '<strong>' . journey_value($c['new']) . '</strong></li>';
            }
            return '<ul class="journey-changes">' . $rows . '</ul>';
        case 'archived':
        case 'restored':
            return $d['reason'] !== '' ? bilingual('السبب: ', 'Reason: ') . $note($d['reason']) : bilingual('لم يُسجّل سبب.', 'No reason was recorded.', 'span', 'muted-text');
        case 'released':
            return $d['note'] !== '' ? $note($d['note']) : '';
        case 'dispatched':
        case 'received':
        case 'issue':
        case 'resolved':
            $html = journey_name($d['from_name']) . journey_arrow() . journey_name($d['to_name']);
            if ($event['type'] === 'issue' && $d['reason'] !== '' && !$short) {
                $html .= '<span aria-hidden="true"> · </span>' . $note($d['reason']);
            }
            if ($event['type'] === 'resolved') {
                $html .= '<span aria-hidden="true"> · </span>' . ($d['outcome'] === 'returned_to_source'
                    ? bilingual('أُعيدت للفرع المرسل', 'Returned to the sending branch') : bilingual('استُلمت', 'Received'));
            }
            return $html;
        case 'discount_requested':
        case 'discount_approved':
        case 'discount_rejected':
            $html = bilingual('الخصم ', 'Discount ') . journey_bhd($d['discount']) . ' ' . bilingual('من ', 'of ') . journey_bhd($d['subtotal']);
            return $html . ($d['items'] > 1 && !$short ? '<span aria-hidden="true"> · </span>' . bilingual('طلب لـ ' . $d['items'] . ' قطع', 'request for ' . $d['items'] . ' items') : '');
        case 'sold':
            return bilingual('الفاتورة ', 'Invoice ') . '<bdi dir="ltr">' . escape_html($d['invoice_no']) . '</bdi><span aria-hidden="true"> · </span>'
                . bilingual('السعر المحفوظ: ', 'Saved price: ') . '<strong>' . journey_bhd($d['total']) . '</strong>';
        case 'return_requested':
        case 'return_approved':
        case 'return_rejected':
            return bilingual('الفاتورة ', 'Invoice ') . '<bdi dir="ltr">' . escape_html($d['invoice_no']) . '</bdi><span aria-hidden="true"> · </span>'
                . bilingual('المبلغ المدفوع ', 'Paid ') . journey_bhd($d['paid']);
        case 'refunded':
            $html = bilingual('المبلغ المردود ', 'Refunded ') . '<strong>' . journey_bhd($d['refund']) . '</strong>';
            return $html . ($d['condition'] !== '' ? '<span aria-hidden="true"> · </span>' . bilingual(...(JOURNEY_CONDITIONS[$d['condition']] ?? [$d['condition'], $d['condition']])) : '');
    }
    return '';
}

/** Where the item is now: "In stock — branch X", "Sold — last branch X", "In transit: A -> B" ... */
function journey_status_line(array $item, array $events): string
{
    $location = bilingual_field($item, 'branch_name');
    $status = (string) $item['status'];
    if ($status === 'in_transit') {
        foreach ($events as $e) {   // newest first: the open transfer is the latest "sent" without a "received"
            if ($e['type'] === 'dispatched' && !array_filter($events, fn ($x) => $x['type'] === 'received' && ($x['data']['transfer_id'] ?? 0) === $e['data']['transfer_id'])) {
                return bilingual('قيد النقل', 'In transit') . ': ' . journey_name($e['data']['from_name']) . journey_arrow() . journey_name($e['data']['to_name']);
            }
        }
        return bilingual('قيد النقل', 'In transit');
    }
    return match ($status) {
        'sold' => bilingual('مباعة — آخر فرع:', 'Sold — last branch:'),
        'archived' => bilingual('مؤرشفة (خارج البيع) — فرع:', 'Archived (off sale) — branch:'),
        'pending_inspection' => bilingual('بانتظار الفحص — فرع:', 'Awaiting inspection — branch:'),
        default => bilingual('متاحة في المخزون — فرع:', 'In stock — branch:'),
    } . ' ' . $location;
}

/** Making charge with its unit, number isolated. */
function journey_making(array $item): string
{
    $value = (int) $item['making_value'];
    if ($item['making_basis'] === 'percent_gold') {
        return '<span class="nowrap"><bdi dir="ltr" class="num">' . escape_html(format_bp_as_percent($value)) . '%</bdi></span> ' . bilingual('من قيمة الذهب', 'of gold value');
    }
    return '<span class="nowrap"><bdi dir="ltr" class="num">' . escape_html(format_fils_as_bhd_display($value)) . '</bdi> '
        . ($item['making_basis'] === 'per_gram' ? bilingual('د.ب / غ', 'BHD / g') : bilingual('د.ب للقطعة', 'BHD per item')) . '</span>';
}
