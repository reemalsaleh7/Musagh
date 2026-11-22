<?php
/*
 * Shown to a branch account when its shop's subscription access is restricted (see subscription_access.php).
 * No shop data is shown or deleted; the manager can see the subscription page.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';

$account = require_signed_in_page();
render_app_start($account, '/subscription-inactive.php', 'Subscription inactive');
render_page_header('الاشتراك غير نشط', 'Subscription inactive');
?>
<div class="panel">
  <?php render_empty_state('credit-card', 'لا يمكن استخدام النظام حاليًا', 'The system cannot be used right now',
      'اشتراك المحل منتهٍ أو عليه مبلغ متأخر. بيانات المحل محفوظة كاملة. يمكن لمدير المحل مراجعة الاشتراك والتجديد مع إدارة المنصة.',
      'The shop\'s subscription has ended or has an overdue amount. All shop data is kept. The shop manager can review the subscription and renew with the platform team.'); ?>
  <p><button type="button" class="button button-outline" data-action="sign-out"><?= icon('log-out') ?><?= bilingual('تسجيل الخروج', 'Sign out') ?></button></p>
</div>
<?php render_app_end(); ?>
