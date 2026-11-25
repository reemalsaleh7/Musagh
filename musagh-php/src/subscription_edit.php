<?php
/*
 * Platform administrator: correct ONE existing subscription period of a shop - its plan and its start / end dates
 * (admin-subscription.php -> "Edit subscription", api/admin/subscription-billing.php operation "period_edit").
 *
 * - Only the plan (plan code + plan version) and the two dates change. Prices, billing cycle, invoices and payments are
 *   never touched: moving the end date is not a payment and creates no invoice.
 * - Checks (in one transaction, shop and period locked): the period belongs to the shop and is not voided or cancelled;
 *   the form was made from the current values (no silent overwrite); the end is after the start; no overlap with the
 *   shop's other periods; something actually changes; the plan is the period's own version or the newest version of an
 *   active plan; a reason is given.
 * - If the new plan does not fit the shop's current active branches (or users), the change is refused until the
 *   administrator confirms it; nothing is ever switched off automatically.
 * - Written to the subscription history (event "subscription_edited", old and new values) and to the activity log with
 *   the administrator who did it. The shop manager only sees the result; managers have no access to this.
 */

require_once __DIR__ . '/subscription_billing.php';
require_once __DIR__ . '/shops.php';

/** "Plan name vN · 2026-01-01 → 2026-12-31" (plain text, for the log). */
function subscription_edit_text(array $values): string
{
    return $values['plan_name'] . ' v' . $values['version'] . ' · ' . $values['start_date'] . ' → ' . $values['end_date'];
}

/**
 * $input: plan_version_id, start_date, end_date, reason, expected => [plan_version_id, start_date, end_date],
 *         confirm_capacity (bool). Returns ['saved' => true, 'old', 'new', 'capacity' => problems] or throws BillingError.
 */
function edit_subscription_period(array $admin, int $shop_id, int $subscription_id, array $input): array
{
    $reason = trim((string) $input['reason']);
    if (mb_strlen($reason) < 5) {
        throw new BillingError('VALIDATION', ['reason' => 'too_short'], 422);
    }
    if ($input['end_date'] <= $input['start_date']) {
        throw new BillingError('VALIDATION', ['end_date' => 'end_before_start'], 422);
    }
    $database = get_database_connection();
    $database->beginTransaction();
    try {
        if (lock_shop($database, $shop_id) === null) {
            throw new BillingError('NOT_FOUND', [], 404);
        }
        $statement = $database->prepare('SELECT * FROM subscriptions WHERE id = :id AND shop_id = :shop AND NOT voided FOR UPDATE');
        $statement->execute(['id' => $subscription_id, 'shop' => $shop_id]);
        $period = $statement->fetch();
        if ($period === false) {
            throw new BillingError('NOT_FOUND', [], 404);
        }
        if ($period['cancelled_at'] !== null) {
            throw new BillingError('SUBSCRIPTION_CANCELLED');
        }
        // The form must have been made from the values that are saved now (another change in between is never overwritten)
        $expected = $input['expected'];
        if ((int) ($expected['plan_version_id'] ?? 0) !== (int) $period['plan_version_id'] || ($expected['start_date'] ?? '') !== $period['start_date']
            || ($expected['end_date'] ?? '') !== $period['end_date']) {
            throw new BillingError('STALE_SUBSCRIPTION');
        }
        $old_version = $period['plan_version_id'] === null ? null : get_plan_version($database, (int) $period['plan_version_id']);
        $new_version = get_plan_version($database, (int) $input['plan_version_id']);
        $newest = $new_version === null ? null : newest_plan_version_id($database, (string) $new_version['code']);
        $allowed = $new_version !== null && ((int) $new_version['id'] === (int) $period['plan_version_id']
            || ($new_version['plan_status'] === 'active' && (int) $new_version['id'] === $newest));
        if (!$allowed) {
            throw new BillingError('VALIDATION', ['plan_version_id' => 'invalid_choice'], 422);
        }
        if ((int) $new_version['id'] === (int) $period['plan_version_id'] && $input['start_date'] === $period['start_date'] && $input['end_date'] === $period['end_date']) {
            throw new BillingError('NO_CHANGE');
        }
        $overlap = $database->prepare(
            "SELECT start_date, end_date FROM subscriptions WHERE shop_id = :shop AND id <> :id AND NOT voided
                AND daterange(start_date, end_date, '[]') && daterange(CAST(:start AS date), CAST(:end AS date), '[]') ORDER BY start_date LIMIT 1"
        );
        $overlap->execute(['shop' => $shop_id, 'id' => $subscription_id, 'start' => $input['start_date'], 'end' => $input['end_date']]);
        if ($clash = $overlap->fetch()) {
            throw new BillingError('PERIOD_OVERLAP', ['start_date' => $clash['start_date'], 'end_date' => $clash['end_date']]);
        }
        // A plan that does not fit what the shop uses now: warn and wait for confirmation; nothing is switched off
        $capacity = downgrade_problems($new_version, shop_usage($database, $shop_id));
        if ($capacity !== [] && ($input['confirm_capacity'] ?? false) !== true) {
            throw new BillingError('CAPACITY_CONFIRMATION', ['problems' => $capacity]);
        }

        $database->prepare('UPDATE subscriptions SET plan = :plan, plan_version_id = :version, start_date = :start, end_date = :end WHERE id = :id')
            ->execute(['plan' => $new_version['code'], 'version' => $new_version['id'], 'start' => $input['start_date'], 'end' => $input['end_date'], 'id' => $subscription_id]);

        $describe = fn (?array $version, string $start, string $end) => [
            'plan_version_id' => $version === null ? null : (int) $version['id'], 'plan' => $version['code'] ?? $period['plan'],
            'plan_name' => $version === null ? (string) $period['plan'] : $version['name_en'] . ' / ' . $version['name_ar'],
            'version' => $version === null ? '-' : (int) $version['version'], 'start_date' => $start, 'end_date' => $end,
        ];
        $old = $describe($old_version, $period['start_date'], $period['end_date']);
        $new = $describe($new_version, $input['start_date'], $input['end_date']);
        add_subscription_event($database, $admin, $shop_id, 'subscription_edited', ['subscription_id' => $subscription_id,
            'effective_date' => $input['start_date'], 'reason' => $reason,
            'details' => ['old' => $old, 'new' => $new, 'capacity_warning' => $capacity, 'invoices' => 'unchanged', 'payment' => 'none']]);
        log_shop_action($admin, $shop_id, 'subscription_edited',
            subscription_edit_text($old) . '  ⟶  ' . subscription_edit_text($new) . ' · ' . $reason);
        $database->commit();
        return ['saved' => true, 'old' => $old, 'new' => $new, 'capacity' => $capacity];
    } catch (Throwable $error) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $error;
    }
}
