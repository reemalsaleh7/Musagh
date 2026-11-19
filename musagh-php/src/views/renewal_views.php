<?php
/*
 * HTML for the Subscriptions & Renewals page. One table row is rendered by render_renewal_row(), which is
 * used both by the page and by the renewal API (so the row updated after a renewal is exactly the same
 * as the row shown after refreshing the page).
 */

require_once __DIR__ . '/components.php';
require_once __DIR__ . '/../subscriptions.php';

/** "45 days", "ends today", "starts in 6 days", "ended 3 days ago" */
function describe_remaining_days(array $summary): string
{
    $days = $summary['remaining_days'];
    if ($days === null) {
        return '—';
    }
    if ($summary['status'] === 'upcoming') {
        return bilingual('يبدأ بعد ' . $days . ' يوم', 'Starts in ' . $days . ' days');
    }
    if ($summary['status'] === 'expired') {
        return bilingual('انتهى منذ ' . abs($days) . ' يوم', 'Ended ' . abs($days) . ' days ago');
    }
    return $days === 0 ? bilingual('ينتهي اليوم', 'Ends today') : bilingual($days . ' يوم', $days . ' days');
}

/** The latest renewal of a shop (from its history), or null. */
function find_last_renewal(array $history): ?array
{
    $last = null;
    foreach ($history as $row) {
        if ($row['source'] === 'renewal' && ($last === null || $row['created_at'] > $last['created_at'])) {
            $last = $row;
        }
    }
    return $last;
}

/** Everything the Renew and History dialogs need, as JSON in a data attribute. */
function renewal_dialog_values(array $shop, string $today): string
{
    $summary = $shop['subscription'];
    $period = $summary['period'];
    $history = array_map(fn ($row) => [
        'plan' => $row['plan'], 'start_date' => $row['start_date'], 'end_date' => $row['end_date'], 'source' => $row['source'],
        'created_at' => date('Y-m-d H:i', strtotime($row['created_at'])),
        'created_by_ar' => $row['created_by_name_ar'], 'created_by_en' => $row['created_by_name_en'],
    ], $shop['history']);
    $last_renewal = find_last_renewal($shop['history']);
    $values = [
        'shop_id'       => (int) $shop['id'],
        'name_ar'       => $shop['name_ar'],
        'name_en'       => $shop['name_en'],
        'cr_number'     => $shop['cr_number'],
        'shop_status'   => $shop['status'],
        'status'        => $summary['status'],
        'plan'          => $period['plan'] ?? SUBSCRIPTION_PLANS[0],
        'period_start'  => $period['start_date'] ?? null,
        'period_end'    => $period['end_date'] ?? null,
        'covered_until' => $summary['covered_until'],
        'renewal_start' => $summary['renewal_start'],
        'renewal_end'   => period_end_for_months($summary['renewal_start'], 12),
        'today'         => $today,
        // Shown in the dialog so the administrator can see a renewal was already added (avoids renewing twice by mistake)
        'last_renewal'  => $last_renewal === null ? null : [
            'start_date' => $last_renewal['start_date'], 'end_date' => $last_renewal['end_date'],
            'created_at' => date('Y-m-d H:i', strtotime($last_renewal['created_at'])),
        ],
        'history'       => $history,
    ];
    return escape_html(json_encode($values, JSON_UNESCAPED_UNICODE));
}

/** One row of the subscriptions table. */
function render_renewal_row(array $shop, string $today): void
{
    $summary = $shop['subscription'];
    $period = $summary['period'];
    $next = $summary['next_period'];
    $dialog_values = renewal_dialog_values($shop, $today);
    ?>
    <tr data-shop-row="<?= (int) $shop['id'] ?>">
      <td>
        <?= bilingual_field($shop, 'name', 'div', 'strong-text') ?>
        <?php if ($shop['status'] !== 'active'): ?><?= status_badge('shop', $shop['status']) ?><?php endif; ?>
      </td>
      <td><?= ltr_text($shop['cr_number']) ?></td>
      <td><?= $period ? translated('plan.' . $period['plan']) : '—' ?></td>
      <td class="nowrap">
        <?= $period ? ltr_text($period['start_date'] . ' → ' . $period['end_date']) : '—' ?>
        <?php if ($next !== null): ?>
          <div class="muted-text small-text">
            <?= bilingual('الفترة التالية: ', 'Next period: ') ?><?= ltr_text($next['start_date'] . ' → ' . $next['end_date']) ?>
          </div>
        <?php endif; ?>
      </td>
      <td class="nowrap" data-cell="covered-until"><?= $summary['covered_until'] ? ltr_text($summary['covered_until']) : '—' ?></td>
      <td class="nowrap"><?= describe_remaining_days($summary) ?></td>
      <td><?= status_badge('sub', $summary['status']) ?></td>
      <td>
        <div class="row-actions">
          <button type="button" class="button button-primary button-small" data-action="renew-subscription" data-shop="<?= $dialog_values ?>">
            <?= icon('refresh-ccw') ?><?= bilingual('تجديد الاشتراك', 'Renew subscription') ?>
          </button>
          <button type="button" class="button button-outline button-small" data-action="subscription-history" data-shop="<?= $dialog_values ?>">
            <?= icon('history') ?><?= bilingual('السجل', 'History') ?>
          </button>
        </div>
      </td>
    </tr>
    <?php
}

/** The row of one shop as an HTML string (for the API answer after a renewal). */
function get_renewal_row_html(int $shop_id, string $today): string
{
    $shops = list_shop_subscriptions_for_admin(['search' => '', 'status' => null, 'shop_id' => $shop_id], $today);
    if ($shops === []) {
        return '';
    }
    ob_start();
    render_renewal_row($shops[0], $today);
    return (string) ob_get_clean();
}
