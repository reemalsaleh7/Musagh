<?php
/*
 * Shop manager: my subscription (read only, own shop only).
 * Plan and features, branch / user limits against usage, current and scheduled periods, coverage end,
 * invoices with paid amount and balance, payments and receipts, and in-app reminders.
 * Renewal and payment are done with the platform administrator (manual: no online payment in the app).
 * Stays available when the shop's access is restricted (see subscription_access.php), so the manager can see what to pay.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/views/billing_views.php';

$account = require_capability_page('subscription');
require_billing_schema(false);
$today = get_today();
$database = get_database_connection();
$shop_id = (int) $account['shop_id'];
refresh_subscription_notices($database, $shop_id, $today);
$details = shop_subscription_details($database, $shop_id, $today);
$notices = list_subscription_notices($database, $shop_id);
$summary = $details['summary'];
$current = $details['current'];

render_app_start($account, '/subscription.php', 'Subscription');
render_page_header('اشتراكي', 'My subscription',
    'التجديد والدفع يتمان يدويًا مع إدارة منصة مُصاغ. لا يوجد دفع إلكتروني أو خصم تلقائي.',
    'Renewal and payment are done manually with the Musagh platform team. There is no online payment or automatic charge.');
?>
<div class="billing-page">
<?php if ($details['access']['state'] !== 'full'): ?>
  <p class="billing-flag" data-tone="<?= $details['access']['state'] === 'restricted' ? 'error' : 'warning' ?>" role="alert">
    <?= billing_text('reason', $details['access']['reason']) ?>.
    <?php if ($details['access']['state'] === 'restricted' && $details['access']['enforced']): ?>
      <?= bilingual('الوصول مقيّد: تعمل صفحة الاشتراك والفواتير فقط، وحسابات الفروع متوقفة. بياناتكم محفوظة كاملة وتعود بعد التجديد والدفع.',
          'Access is restricted: only the subscription and invoices work, and branch accounts are stopped. All your data is kept and comes back after renewal and payment.') ?>
    <?php elseif ($details['access']['until']): ?>
      <?= bilingual('فترة سماح حتى', 'Grace period until') ?> <?= format_date($details['access']['until']) ?>.
    <?php endif; ?>
    <?= bilingual('تواصلوا مع إدارة المنصة للتجديد.', 'Contact the platform team to renew.') ?>
  </p>
<?php endif; ?>

<?php $unread = array_filter($notices, fn ($n) => $n['read_at'] === null); ?>
<?php if ($unread !== []): ?>
  <section class="panel" aria-labelledby="notices-title">
    <h2 class="section-title" id="notices-title"><?= bilingual('تنبيهات الاشتراك', 'Subscription reminders') ?></h2>
    <ul class="plain-list">
      <?php foreach ($unread as $notice): ?>
        <li class="billing-flag" data-tone="<?= $notice['kind'] === 'expiry_reminder' ? 'warning' : 'error' ?>">
          <?php if ($notice['kind'] === 'expiry_reminder'): ?><?= bilingual('ينتهي الاشتراك بعد ' . $notice['days'] . ' يوم', 'The subscription ends in ' . $notice['days'] . ' days') ?> (<?= format_date($notice['ref_date']) ?>)
          <?php elseif ($notice['kind'] === 'expired'): ?><?= bilingual('انتهى الاشتراك في', 'The subscription ended on') ?> <?= format_date($notice['ref_date']) ?>
          <?php else: ?><?= bilingual('فاتورة متأخرة السداد منذ', 'An invoice is overdue since') ?> <?= format_date($notice['ref_date']) ?><?php endif; ?>
          <span class="muted-text"> · <?= format_date_time($notice['created_at']) ?></span></li>
      <?php endforeach; ?>
    </ul>
    <p class="muted-text"><?= bilingual('تنبيهات داخل التطبيق فقط؛ لا تُرسل رسائل بريد أو SMS.', 'In-app reminders only; no email or SMS is sent.') ?></p>
    <button type="button" class="button button-outline button-small" id="notices-read"><?= bilingual('تعليم كمقروء', 'Mark as read') ?></button>
  </section>
<?php endif; ?>

<section class="panel" id="renewal-instructions" aria-labelledby="renewal-instructions-title">
  <h2 class="section-title" id="renewal-instructions-title"><?= bilingual('طريقة التجديد والدفع', 'How to renew and pay') ?></h2>
  <ol class="plain-list numbered-list">
    <li><?= bilingual('تواصلوا مع إدارة منصة مُصاغ لطلب التجديد أو تغيير الباقة؛ تُصدر الإدارة فاتورة الاشتراك.', 'Contact the Musagh platform team to renew or change the plan; the team issues the subscription invoice.') ?></li>
    <li><?= bilingual('الدفع يدوي: نقدًا أو تحويل بنكي أو جهاز بطاقات أو شيك. لا يوجد دفع إلكتروني ولا خصم تلقائي.', 'Payment is manual: cash, bank transfer, card terminal or cheque. There is no online payment and no automatic charge.') ?></li>
    <li><?= bilingual('اذكروا رقم الفاتورة مرجعًا للتحويل. يمكن الدفع على دفعات، ولكل دفعة إيصال يظهر هنا.', 'Quote the invoice number as the payment reference. Partial payments are possible; every payment has a receipt shown here.') ?></li>
    <li><?= bilingual('يعود الوصول الكامل عند حل كل قيود الفوترة (تغطية سارية ولا فاتورة متأخرة).', 'Full access returns once every billing restriction is resolved (current coverage and no overdue invoice).') ?></li>
  </ol>
  <?php $company = get_billing_settings($database); ?>
  <?php if (trim($company['company_phone'] . $company['company_email']) !== ''): ?>
    <p><?= bilingual('للتواصل:', 'Contact:') ?> <?= ltr_text(trim($company['company_phone'] . ' ' . $company['company_email'])) ?></p>
  <?php endif; ?>
</section>

<div class="detail-grid">
  <div class="panel detail-card">
    <?= bilingual('الباقة', 'Plan', 'h2', 'section-title') ?>
    <p><?= billing_badge('sub', $summary['status']) ?> <?= billing_badge('pay', $details['payment_status']) ?></p>
    <?php if ($current === null): ?>
      <p class="muted-text"><?= bilingual('لا توجد فترة اشتراك تغطي اليوم.', 'No subscription period covers today.') ?></p>
    <?php else: ?>
      <p><strong><?= bilingual((string) $current['name_ar'], (string) $current['name_en']) ?></strong></p>
      <?php if ($current['features'] !== []): ?><ul class="feature-list"><?php foreach ($current['features'] as $f): ?><li><?= bilingual($f['ar'], $f['en']) ?></li><?php endforeach; ?></ul><?php endif; ?>
      <dl class="details-list">
        <?php foreach (array_filter(['branches' => ['max_branches', 'الفروع النشطة', 'Active branches'], 'users' => ['max_users', 'المستخدمون', 'Users']],
              fn ($row, $kind) => $kind === 'branches' || $current['max_users'] !== null, ARRAY_FILTER_USE_BOTH) as $kind => [$field, $ar, $en]): ?>
          <div><dt><?= bilingual($ar, $en) ?></dt><dd class="num ltr"><?= $details['usage'][$kind] ?> / <?= $current[$field] ?? '—' ?></dd></div>
        <?php endforeach; ?>
        <div><dt><?= bilingual('الحسابات', 'Accounts') ?></dt><dd><?= plan_accounts_text($current['max_branches'] === null ? null : (int) $current['max_branches']) ?></dd></div>
      </dl>
    <?php endif; ?>
  </div>
  <div class="panel detail-card">
    <?= bilingual('الفترات', 'Periods', 'h2', 'section-title') ?>
    <dl class="details-list">
      <div><dt><?= bilingual('الفترة الحالية', 'Current period') ?></dt><dd><?= $current ? format_date($current['start_date']) . ' → ' . format_date($current['end_date']) : '—' ?></dd></div>
      <div><dt><?= bilingual('التغطية المتصلة حتى', 'Consecutive coverage until') ?></dt><dd><?= format_date($summary['covered_until']) ?>
        <?php if ($summary['remaining_days'] !== null): ?> (<?= remaining_days_text($summary['remaining_days'], $summary['status']) ?>)<?php endif; ?></dd></div>
      <?php foreach ($details['scheduled'] as $period): ?>
        <div><dt><?= bilingual('فترة مجدولة', 'Scheduled period') ?></dt><dd><?= format_date($period['start_date']) ?> → <?= format_date($period['end_date']) ?> · <?= bilingual((string) $period['name_ar'], (string) $period['name_en']) ?></dd></div>
      <?php endforeach; ?>
    </dl>
  </div>
</div>

<div class="panel">
  <?= bilingual('الفواتير', 'Invoices', 'h2', 'section-title') ?>
  <?php if ($details['billing']['invoices'] === []): ?>
    <p class="muted-text"><?= bilingual('لا توجد فواتير اشتراك. (الفترات المسجلة قبل نظام الفوترة ليس لها فواتير في التطبيق.)',
        'No subscription invoices. (Periods recorded before billing existed have no invoices in the app.)') ?></p>
  <?php else: ?>
    <div class="table-wrapper"><table class="data-table">
      <thead><tr><th scope="col"><?= bilingual('الرقم', 'Number') ?></th><th scope="col"><?= bilingual('الفترة', 'Period') ?></th><th scope="col"><?= bilingual('الإجمالي', 'Total') ?></th>
        <th scope="col"><?= bilingual('المدفوع', 'Paid') ?></th><th scope="col"><?= bilingual('الرصيد', 'Balance') ?></th><th scope="col"><?= bilingual('الاستحقاق', 'Due') ?></th>
        <th scope="col"><?= bilingual('الحالة', 'Status') ?></th><th scope="col"></th></tr></thead>
      <tbody>
        <?php foreach (array_reverse($details['billing']['invoices']) as $row): ?>
          <tr><td><?= ltr_text($row['invoice_number']) ?></td><td><?= format_date($row['description']['start_date']) ?> → <?= format_date($row['description']['end_date']) ?></td>
            <td><?= money_cell($row['total_fils']) ?></td><td><?= money_cell($row['paid_fils']) ?></td><td><?= money_cell($row['balance_fils']) ?></td>
            <td><?= format_date($row['due_date']) ?></td><td><?= billing_badge('pay', $row['status']) ?></td>
            <td><a class="button button-ghost button-small" href="/subscription-document.php?type=invoice&amp;id=<?= (int) $row['id'] ?>" target="_blank" rel="noopener"><?= icon('printer') ?><?= bilingual('عرض / طباعة', 'View / print') ?></a></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</div>

<div class="panel">
  <?= bilingual('المدفوعات', 'Payments', 'h2', 'section-title') ?>
  <?php if ($details['billing']['payments'] === []): ?>
    <p class="muted-text"><?= bilingual('لا توجد مدفوعات مسجلة.', 'No recorded payments.') ?></p>
  <?php else: ?>
    <ul class="plain-list">
      <?php foreach (array_reverse($details['billing']['payments']) as $p): ?>
        <li><?= billing_badge('kind', $p['kind']) ?> <?= ltr_text($p['document_number']) ?> · <?= money_cell($p['kind'] === 'payment' ? (int) $p['amount_fils'] : -(int) $p['amount_fils']) ?> · <?= format_date($p['entry_date']) ?> ·
          <?= billing_text('method', $p['method']) ?> · <a href="/subscription-document.php?type=receipt&amp;id=<?= (int) $p['id'] ?>" target="_blank" rel="noopener"><?= bilingual('الإيصال', 'Receipt') ?></a></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</div>
</div>
<script>
(function () {
  const button = document.getElementById("notices-read");
  if (!button) return;
  button.addEventListener("click", async function () {
    button.disabled = true;
    const result = await postJson("/api/subscription/notices-read.php", {});
    if (result.ok) window.location.reload(); else { button.disabled = false; showToast(errorMessage(result.data.error), "error"); }
  });
})();
</script>
<?php render_app_end(); ?>
