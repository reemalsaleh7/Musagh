<?php
/*
 * Shop subscriptions and manual renewals by the platform administrator (FR03, FR30).
 *
 * A shop can have several subscription periods (rows in "subscriptions"). Each period includes
 * both its start and end date. A renewal adds a new period; earlier periods are never changed.
 *
 * Subscription status on a given day ("today"):
 *   valid     a period covers today, and the shop stays covered for more than 30 days
 *   expiring  a period covers today, but the cover ends within 30 days
 *   upcoming  no period covers today, but one starts later (e.g. a shop registered to start next month)
 *   expired   no period covers today and none starts later
 *   none      the shop has no subscription at all
 *
 * "Covered until" follows renewals that continue without a gap: if the current period ends on
 * 2027-11-12 and a renewal starts 2027-11-13, the shop is covered until the renewal's end date.
 *
 * Renewing only adds a period. It never changes the shop status (a suspension stays, a cancelled
 * registration stays cancelled) and never changes any account.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/shops.php';
require_once __DIR__ . '/validation.php';

const SUBSCRIPTION_STATUSES = ['upcoming', 'valid', 'expiring', 'expired', 'none'];
const SUBSCRIPTION_EXPIRING_DAYS = 30;
const RENEWAL_DURATIONS_MONTHS = [1, 3, 6, 12, 24];
const MAX_SUBSCRIPTION_DAYS = 5 * 366;   // About 5 years: anything longer is surely a typing mistake

/**
 * True once migration 009 (subscription billing) has been applied to this database. Until then the app keeps its
 * earlier behaviour: no billing tables are read, no access rule or plan limit is applied, and the billing pages
 * ask for the migration (database/migrate.php) instead of failing.
 */
function billing_schema_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        $ready = get_database_connection()->query("SELECT to_regclass('public.subscription_billing_settings') IS NOT NULL")->fetchColumn() === true;
    }
    return $ready;
}

/** ' AND NOT sub.voided' once the column exists (migration 009), otherwise nothing. */
function not_voided_condition(): string
{
    return billing_schema_ready() ? ' AND NOT sub.voided' : '';
}

/* ---------- Dates ---------- */

/** Today's date in Bahrain time (page_bootstrap / api_bootstrap set the time zone). */
function get_today(): string
{
    return date('Y-m-d');
}

/** "2027-11-12" + 1 day = "2027-11-13" */
function add_days(string $date, int $days): string
{
    return (new DateTimeImmutable($date))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
}

/** Days from $from to $to (negative when $to is earlier). */
function days_between(string $from, string $to): int
{
    return (int) (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->format('%r%a');
}

/**
 * The end date of a period of N months starting on $start: the day before the same day N months later,
 * e.g. 2027-01-15 + 12 months -> 2028-01-14.
 * Month ends and leap years: when that day does not exist in the target month (31 Jan + 1 month, 29 Feb + 12 months),
 * the next period starts on the 1st of the following month, so this one ends on the last day of the shorter month:
 * 2027-01-31 + 1 month -> 2027-02-28, 2028-01-31 + 1 month -> 2028-02-29, 2028-02-29 + 12 months -> 2029-02-28.
 * (PHP's own "+1 month" would roll 31 Jan over to 3 March.)
 */
function period_end_for_months(string $start, int $months): string
{
    $date = new DateTimeImmutable($start);
    $day = (int) $date->format('j');
    $month_index = (int) $date->format('Y') * 12 + (int) $date->format('n') - 1 + $months;
    $year = intdiv($month_index, 12);
    $month = $month_index % 12 + 1;
    $days_in_month = (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->format('t');
    $next_start = $day <= $days_in_month
        ? new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day))
        : (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->modify('+1 month');
    return $next_start->modify('-1 day')->format('Y-m-d');
}

/* ---------- Status of one shop's subscription ---------- */

/**
 * Works out the subscription status of one shop on $today.
 * $periods: the shop's subscriptions (start_date, end_date, plan ...), sorted by start_date.
 * Returns status, the period to show, "covered until", remaining days and the default renewal start.
 */
function summarise_subscription(array $periods, string $today): array
{
    $summary = [
        'status' => 'none', 'period' => null, 'covered_until' => null, 'remaining_days' => null,
        'latest_end' => null, 'renewal_start' => $today, 'next_period' => null,
    ];
    if ($periods === []) {
        return $summary;
    }

    $summary['latest_end'] = max(array_column($periods, 'end_date'));
    // A valid or future subscription: the renewal starts the day after the last period ends (no overlap).
    // An expired one: the renewal starts today.
    $summary['renewal_start'] = $summary['latest_end'] >= $today ? add_days($summary['latest_end'], 1) : $today;

    foreach ($periods as $index => $period) {
        if ($period['start_date'] <= $today && $today <= $period['end_date']) {
            $covered_until = $period['end_date'];
            // Follow later periods that continue without a gap
            foreach (array_slice($periods, $index + 1) as $next) {
                if ($next['start_date'] <= add_days($covered_until, 1)) {
                    $covered_until = max($covered_until, $next['end_date']);
                }
            }
            $remaining = days_between($today, $covered_until);
            return array_merge($summary, [
                'status'         => $remaining <= SUBSCRIPTION_EXPIRING_DAYS ? 'expiring' : 'valid',
                'period'         => $period,
                'next_period'    => find_next_period($periods, $period),
                'covered_until'  => $covered_until,
                'remaining_days' => $remaining,
            ]);
        }
    }

    foreach ($periods as $period) {
        if ($period['start_date'] > $today) {
            return array_merge($summary, [
                'status'         => 'upcoming',
                'period'         => $period,
                'next_period'    => find_next_period($periods, $period),
                'remaining_days' => days_between($today, $period['start_date']),   // Days until it starts
            ]);
        }
    }

    $last = end($periods);
    return array_merge($summary, [
        'status'         => 'expired',
        'period'         => $last,
        'remaining_days' => days_between($today, $last['end_date']),   // Negative: days since it ended
    ]);
}

/** The first period that starts after $period ends (a renewal waiting to start), or null. */
function find_next_period(array $periods, array $period): ?array
{
    foreach ($periods as $next) {
        if ($next['start_date'] > $period['end_date']) {
            return $next;
        }
    }
    return null;
}

/** True when a subscription period covers today (status valid or expiring). */
function subscription_covers_today(array $summary): bool
{
    return in_array($summary['status'], ['valid', 'expiring'], true);
}

/* ---------- Reading subscriptions ---------- */

/** One shop's subscription periods, oldest first, with the name of the administrator who added each. */
function list_shop_subscriptions(PDO $database, int $shop_id): array
{
    $statement = $database->prepare(
        "SELECT sub.id, sub.plan, sub.start_date, sub.end_date, sub.source, sub.created_at,
                a.display_name_ar AS created_by_name_ar, a.display_name_en AS created_by_name_en
           FROM subscriptions sub LEFT JOIN accounts a ON a.id = sub.created_by
          WHERE sub.shop_id = :id" . not_voided_condition() . "
          ORDER BY sub.start_date, sub.id"
    );
    $statement->execute(['id' => $shop_id]);
    return $statement->fetchAll();
}

/**
 * Every shop that is not cancelled, with its subscription summary and history.
 * $filters: 'search' (part of the name or CR number), 'status' (one of SUBSCRIPTION_STATUSES or null)
 * and optionally 'shop_id' (only that shop, e.g. to refresh one table row after a renewal).
 */
function list_shop_subscriptions_for_admin(array $filters, string $today): array
{
    $database = get_database_connection();
    $shops = $database->query(
        "SELECT id, name_ar, name_en, cr_number, status FROM shops WHERE status <> 'cancelled' ORDER BY name_en, id"
    )->fetchAll();

    $periods_by_shop = [];
    foreach ($database->query(
        "SELECT sub.shop_id, sub.id, sub.plan, sub.start_date, sub.end_date, sub.source, sub.created_at,
                a.display_name_ar AS created_by_name_ar, a.display_name_en AS created_by_name_en
           FROM subscriptions sub
           JOIN shops s ON s.id = sub.shop_id AND s.status <> 'cancelled'
           LEFT JOIN accounts a ON a.id = sub.created_by
          WHERE TRUE" . not_voided_condition() . "
          ORDER BY sub.start_date, sub.id"
    ) as $period) {
        $periods_by_shop[(int) $period['shop_id']][] = $period;
    }

    $search = mb_strtolower(trim($filters['search'] ?? ''));
    $rows = [];
    foreach ($shops as $shop) {
        $periods = $periods_by_shop[(int) $shop['id']] ?? [];
        $shop['history'] = $periods;
        $shop['subscription'] = summarise_subscription($periods, $today);

        $matches_search = $search === ''
            || str_contains(mb_strtolower($shop['name_ar'] . ' ' . $shop['name_en']), $search)
            || str_contains(mb_strtolower(str_replace(' ', '', $shop['cr_number'])), str_replace(' ', '', $search));
        $matches_status = ($filters['status'] ?? null) === null || $shop['subscription']['status'] === $filters['status'];
        $matches_shop = !isset($filters['shop_id']) || (int) $shop['id'] === $filters['shop_id'];
        if ($matches_search && $matches_status && $matches_shop) {
            $rows[] = $shop;
        }
    }
    return $rows;
}

/** How many non-cancelled shops have each subscription status (for the dashboard and the page). */
function count_subscription_statuses(string $today): array
{
    $counts = array_fill_keys(SUBSCRIPTION_STATUSES, 0);
    foreach (list_shop_subscriptions_for_admin(['search' => '', 'status' => null], $today) as $shop) {
        $counts[$shop['subscription']['status']]++;
    }
    return $counts;
}

/* ---------- Renewing ---------- */

/**
 * Checks a proposed renewal period against the shop's existing periods.
 * Returns [field => error code] (empty when the period is acceptable).
 */
function check_renewal_period(array $periods, string $start, string $end, string $today): array
{
    if ($start < $today) {
        return ['start_date' => 'date_in_past'];
    }
    if ($end <= $start) {
        return ['end_date' => 'end_before_start'];
    }
    if (days_between($start, $end) > MAX_SUBSCRIPTION_DAYS) {
        return ['end_date' => 'period_too_long'];
    }
    foreach ($periods as $period) {
        // Two periods overlap when each one starts before (or on the day) the other ends
        if ($start <= $period['end_date'] && $period['start_date'] <= $end) {
            return ['start_date' => 'overlaps'];
        }
    }
    return [];
}

/**
 * Renews a shop's subscription by adding a new period.
 * $input: plan, start_date, end_date (already validated as dates), renewal_key.
 * With $save = false it only checks the period (for the confirmation step) and saves nothing.
 *
 * Returns ['subscription' => [...], 'duplicate' => bool] on success, ['fields' => [...]] for a bad period,
 * or ['error' => code].
 */
function renew_subscription(array $admin, int $shop_id, array $input, bool $save): array
{
    $today = get_today();
    try {
        return with_locked_shop($shop_id, function (PDO $database, array $shop) use ($admin, $input, $save, $today): array {
            if ($shop['status'] === 'cancelled') {
                return ['error' => 'SHOP_STATUS_CHANGED'];
            }
            // The same request sent twice (double click, slow network): return the subscription already created
            $existing = find_subscription_by_renewal_key($database, $input['renewal_key']);
            if ($existing !== null) {
                return (int) $existing['shop_id'] === (int) $shop['id']
                    ? ['subscription' => $existing, 'duplicate' => true]
                    : ['error' => 'VALIDATION'];
            }

            $periods = list_shop_subscriptions($database, (int) $shop['id']);
            $field_errors = check_renewal_period($periods, $input['start_date'], $input['end_date'], $today);
            if ($field_errors !== []) {
                return ['error' => 'VALIDATION', 'fields' => $field_errors];
            }
            $proposed = ['plan' => $input['plan'], 'start_date' => $input['start_date'], 'end_date' => $input['end_date']];
            if (!$save) {
                return ['subscription' => $proposed, 'duplicate' => false, 'days' => days_between($input['start_date'], $input['end_date']) + 1];
            }

            $statement = $database->prepare(
                "INSERT INTO subscriptions (shop_id, plan, start_date, end_date, source, created_by, renewal_key)
                 VALUES (:shop_id, :plan, :start_date, :end_date, 'renewal', :created_by, :renewal_key)
                 RETURNING id, shop_id, plan, start_date, end_date"
            );
            $statement->execute($proposed + ['shop_id' => $shop['id'], 'created_by' => $admin['id'], 'renewal_key' => $input['renewal_key']]);
            $subscription = $statement->fetch();

            log_shop_action($admin, (int) $shop['id'], 'subscription_renewed',
                sprintf('%s · %s → %s', $input['plan'], $input['start_date'], $input['end_date']));
            return ['subscription' => $subscription, 'duplicate' => false];
        });
    } catch (PDOException $error) {
        // Safety nets in the database: two requests at the very same moment
        if ($error->getCode() === '23P01') {   // subscriptions_no_overlap
            return ['error' => 'VALIDATION', 'fields' => ['start_date' => 'overlaps']];
        }
        if (is_unique_violation($error, 'subscriptions_renewal_key_key')) {
            $existing = find_subscription_by_renewal_key(get_database_connection(), $input['renewal_key']);
            return ['subscription' => $existing, 'duplicate' => true];
        }
        throw $error;
    }
}

function find_subscription_by_renewal_key(PDO $database, string $renewal_key): ?array
{
    $statement = $database->prepare('SELECT id, shop_id, plan, start_date, end_date FROM subscriptions WHERE renewal_key = :key');
    $statement->execute(['key' => $renewal_key]);
    $row = $statement->fetch();
    return $row === false ? null : $row;
}
