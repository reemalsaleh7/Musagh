<?php
/*
 * Platform administrator overview: shop, subscription, renewal and support numbers.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/shops.php';
require_once __DIR__ . '/../src/subscriptions.php';
require_once __DIR__ . '/../src/support.php';

$account = require_capability_page('admin');
$counts = get_admin_overview_counts();
$subscription_counts = count_subscription_statuses(get_today());   // Cancelled registrations are not included
$recent_shops = array_slice(list_shops_for_admin(), 0, 5);

render_app_start($account, '/admin.php', 'Overview');
render_page_header('نظرة عامة على المنصة', 'Platform overview',
    'المحلات المسجلة والاشتراكات وطلبات الدعم.', 'Registered shops, subscriptions and support requests.',
    '<a class="button button-primary" href="/admin-shops.php">' . icon('store') . bilingual('إدارة المحلات', 'Manage shops') . '</a>');
?>
<div class="stat-grid">
  <?php render_stat('المحلات المسجلة', 'Registered shops', (string) $counts['shops_total']); ?>
  <?php render_stat('محلات نشطة', 'Active shops', (string) $counts['shops_active']); ?>
  <?php render_stat('بانتظار التفعيل', 'Pending activation', (string) $counts['shops_pending']); ?>
  <?php render_stat('محلات موقوفة', 'Suspended shops', (string) $counts['shops_suspended']); ?>
  <?php render_stat('تسجيلات ملغاة', 'Cancelled registrations', (string) $counts['shops_cancelled']); ?>
  <?php render_stat('اشتراكات تنتهي خلال 30 يومًا', 'Subscriptions ending in 30 days', (string) $subscription_counts['expiring']); ?>
  <?php render_stat('اشتراكات منتهية', 'Expired subscriptions', (string) ($subscription_counts['expired'] + $subscription_counts['none'])); ?>
  <?php render_stat('طلبات تجديد مفتوحة', 'Open renewal requests', (string) $counts['renewals_open']); ?>
  <?php render_stat('طلبات دعم جديدة وقيد المعالجة', 'New and in-progress support requests', (string) count_open_tickets()); ?>
</div>

<section class="section">
  <div class="section-title-row">
    <?= bilingual('أحدث المحلات', 'Latest shops', 'h2', 'section-title') ?>
  </div>
  <?php if ($recent_shops === []): ?>
    <div class="panel">
      <?php render_empty_state('store', 'لا توجد محلات مسجلة بعد', 'No shops registered yet',
          'سجّل أول محل من صفحة المحلات.', 'Register the first shop from the Shops page.'); ?>
    </div>
  <?php else: ?>
    <div class="panel table-wrapper">
      <table class="data-table">
        <thead>
          <tr>
            <th><?= translated('nav.shops') ?></th>
            <th><?= bilingual('السجل التجاري', 'CR number') ?></th>
            <th><?= translated('common.status') ?></th>
            <th><?= bilingual('ينتهي الاشتراك', 'Subscription ends') ?></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($recent_shops as $shop): ?>
            <tr>
              <td><?= bilingual_field($shop, 'name', 'span', 'strong-text') ?></td>
              <td><span class="ltr num"><?= escape_html($shop['cr_number']) ?></span></td>
              <td><?= status_badge('shop', $shop['status']) ?></td>
              <td><?= format_date($shop['end_date']) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>
<?php
render_app_end();
