<?php
/*
 * Report periods in Bahrain local time (Asia/Bahrain, UTC+3, no daylight saving).
 *
 *   today       today 00:00 -> now
 *   this_week   Sunday 00:00 -> now (the working week in Bahrain starts on Sunday)
 *   this_month  the 1st 00:00 -> now
 *   last_month  the whole previous calendar month
 *   this_year   1 January 00:00 -> now
 *   custom      from date 00:00 -> the end of the "to" date (both days included)
 *
 * A period is [start, end): start included, end excluded. Periods never reach past "now",
 * because nothing can have been recorded in the future.
 * Charts group by day for periods up to 62 days, and by month for longer ones.
 */

const REPORT_TIMEZONE = 'Asia/Bahrain';
const REPORT_PERIODS = ['today', 'this_week', 'this_month', 'last_month', 'this_year', 'custom'];
const DEFAULT_REPORT_PERIOD = 'this_month';
const DAILY_CHART_MAX_DAYS = 62;
const CUSTOM_PERIOD_MAX_DAYS = 3660;   // About ten years: keeps the monthly chart a sensible size

/** Period names in Arabic and English (used by the dashboard's period filter). */
const REPORT_PERIOD_LABELS = [
    'today'      => ['اليوم', 'Today'],
    'this_week'  => ['هذا الأسبوع', 'This week'],
    'this_month' => ['هذا الشهر', 'This month'],
    'last_month' => ['الشهر الماضي', 'Last month'],
    'this_year'  => ['هذه السنة', 'This year'],
    'custom'     => ['فترة مخصصة', 'Custom range'],
];

function report_timezone(): DateTimeZone
{
    return new DateTimeZone(REPORT_TIMEZONE);
}

/** A YYYY-MM-DD date in Bahrain time, or null when empty or not a real date. */
function read_period_date($value): ?DateTimeImmutable
{
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return null;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, report_timezone());
    return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
}

/**
 * The period chosen in the filter form (GET: period, from, to).
 * Returns:
 *   key, start, end (DateTimeImmutable, Bahrain time; end excluded and never after now),
 *   first_day / last_day (Y-m-d, the days shown), granularity ('day' | 'month'),
 *   ends_now (true when the period runs until now), custom_invalid (true when a custom range
 *   was asked for without two valid dates; the default period is used instead).
 */
function resolve_report_period(array $query, ?DateTimeImmutable $now = null): array
{
    $now = ($now ?? new DateTimeImmutable('now'))->setTimezone(report_timezone());
    $today = $now->setTime(0, 0);
    $key = is_string($query['period'] ?? null) && in_array($query['period'], REPORT_PERIODS, true) ? $query['period'] : DEFAULT_REPORT_PERIOD;
    $custom_invalid = false;

    if ($key === 'custom') {
        $from = read_period_date($query['from'] ?? '');
        $to = read_period_date($query['to'] ?? '');
        if ($from === null || $to === null) {
            $custom_invalid = true;
            $key = DEFAULT_REPORT_PERIOD;
        } else {
            if ($from > $to) {
                [$from, $to] = [$to, $from];   // Accept the dates in either order
            }
            if ($from->diff($to)->days > CUSTOM_PERIOD_MAX_DAYS) {
                $from = $to->modify('-' . CUSTOM_PERIOD_MAX_DAYS . ' days');
            }
            $start = $from;
            $end = $to->modify('+1 day');
        }
    }

    if ($key === 'today') {
        $start = $today;
    } elseif ($key === 'this_week') {
        $start = $today->modify('-' . (int) $today->format('w') . ' days');   // w: 0 = Sunday
    } elseif ($key === 'this_month') {
        $start = $today->modify('first day of this month');
    } elseif ($key === 'last_month') {
        $start = $today->modify('first day of last month');
        $end = $today->modify('first day of this month');
    } elseif ($key === 'this_year') {
        $start = $today->setDate((int) $today->format('Y'), 1, 1);
    }
    $end ??= $now;

    $ends_now = $end >= $now;
    if ($ends_now) {
        $end = $now;   // Nothing can be recorded in the future
    }
    $last_moment = $end > $start ? $end->modify('-1 second') : $start;
    $days = (int) $start->diff($last_moment->setTime(0, 0))->days + 1;

    return [
        'key'            => $key,
        'start'          => $start,
        'end'            => $end,
        'first_day'      => $start->format('Y-m-d'),
        'last_day'       => $last_moment->format('Y-m-d'),
        'granularity'    => $days <= DAILY_CHART_MAX_DAYS ? 'day' : 'month',
        'ends_now'       => $ends_now,
        'custom_invalid' => $custom_invalid,
        'from_input'     => $key === 'custom' ? $start->format('Y-m-d') : '',
        'to_input'       => $key === 'custom' ? $last_moment->format('Y-m-d') : '',
    ];
}

/**
 * A period bound as an SQL timestamp parameter, keeping microseconds.
 * A period that ends "now" must include what was recorded earlier in this same second
 * (format('c') would cut "now" to the whole second and leave those rows out).
 */
function period_time_param(DateTimeImmutable $moment): string
{
    return $moment->format('Y-m-d\TH:i:s.uP');
}

/** Every day or month in the period, as 'Y-m-d' or 'Y-m' keys, in order. */
function period_buckets(array $period): array
{
    $buckets = [];
    if ($period['granularity'] === 'day') {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $period['first_day'], report_timezone());
        while ($day->format('Y-m-d') <= $period['last_day']) {
            $buckets[] = $day->format('Y-m-d');
            $day = $day->modify('+1 day');
        }
    } else {
        $month = DateTimeImmutable::createFromFormat('!Y-m-d', substr($period['first_day'], 0, 7) . '-01', report_timezone());
        while ($month->format('Y-m') <= substr($period['last_day'], 0, 7)) {
            $buckets[] = $month->format('Y-m');
            $month = $month->modify('first day of next month');
        }
    }
    return $buckets;
}
