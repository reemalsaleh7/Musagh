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

/** "فرع واحد / فرعان / 3 فروع / 11 فرعًا" and "1 branch / 2 branches". */
function branch_count_text(int $n): string
{
    $ar = match (true) { $n === 1 => 'فرع واحد', $n === 2 => 'فرعان', $n >= 3 && $n <= 10 => $n . ' فروع', default => $n . ' فرعًا' };
    return bilingual($ar, $n . ' ' . ($n === 1 ? 'branch' : 'branches'));
}

render_app_start($account, '/subscription.php', 'Subscription');
render_page_header('اشتراكي', 'My subscription', 'اشتراك المحل وجميع فروعه', 'The subscription of the shop and all its branches');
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

<?php
$legacy_money = $current !== null && $current['agreed_price_fils'] === null;
$used = (int) $details['usage']['branches'];
$limit = $current !== null && $current['max_branches'] !== null ? (int) $current['max_branches'] : null;
?>
<!-- ---------- Main card: plan, status, end date, days left ---------- -->
<section class="panel sub-hero" aria-labelledby="sub-plan-name">
  <div class="sub-hero-main">
    <p class="sub-hero-label"><?= bilingual('باقتك', 'Your plan') ?></p>
    <h2 class="sub-hero-plan" id="sub-plan-name"><?= $current ? bilingual((string) $current['name_ar'], (string) $current['name_en']) : bilingual('لا توجد باقة سارية', 'No plan in effect') ?></h2>
    <?= billing_badge('sub', $summary['status']) ?>
  </div>
  <dl class="sub-hero-facts">
    <div><dt><?= bilingual('تنتهي في', 'Ends on') ?></dt>
      <dd><?= $summary['covered_until'] !== null ? '<strong>' . format_date($summary['covered_until']) . '</strong>' : bilingual('لا تغطية اليوم', 'Not covered today', 'span', 'text-danger') ?></dd></div>
    <div><dt><?= bilingual('المتبقي', 'Left') ?></dt>
      <dd><?= $summary['covered_until'] !== null ? '<strong>' . remaining_days_text($summary['remaining_days'], $summary['status']) . '</strong>' : '—' ?></dd></div>
    <div><dt><?= bilingual('الفروع', 'Branches') ?></dt>
      <dd id="sub-branch-usage"><?php if ($limit !== null): ?>
        <?= bilingual(match (true) { $used === 1 => 'فرع واحد مستخدم', $used === 2 => 'فرعان مستخدمان', $used >= 3 && $used <= 10 => $used . ' فروع مستخدمة', default => $used . ' فرعًا مستخدمًا' } . ' من ' . $limit,
            $used . ' of ' . $limit . ' in use') ?>
      <?php else: ?>
        <?= bilingual(match (true) { $used === 1 => 'فرع واحد نشط', $used === 2 => 'فرعان نشطان', default => strip_tags(branch_count_text($used)) . ' نشطة' } . ' — الحد غير مسجّل',
            $used . ' active ' . ($used === 1 ? 'branch' : 'branches') . ' — limit not recorded') ?>
      <?php endif; ?></dd></div>
  </dl>
  <div class="sub-hero-actions">
    <a class="button button-primary" href="/support.php?new=1&amp;subject=<?= rawurlencode(tx('طلب تجديد / استفسار عن الاشتراك', 'Renewal request / subscription question')) ?>"><?= icon('life-buoy') ?><?= bilingual('طلب تجديد / التواصل بخصوص الاشتراك', 'Request renewal / contact us about the subscription') ?></a>
    <span class="muted-text small-text"><?= bilingual('يُرسل طلبًا لفريق المنصة عبر الدعم. الدفع يدوي، ولا يوجد دفع إلكتروني.', 'Sends a request to the platform team through Support. Payment is manual; there is no online payment.') ?></span>
  </div>
</section>

<!-- ---------- What the plan includes (the features of THIS subscription's own plan version) ---------- -->
<?php if ($current !== null): ?>
<section class="panel sub-includes" aria-labelledby="sub-includes-title">
  <h2 class="section-title" id="sub-includes-title"><?= bilingual('تشمل باقتك', 'Your plan includes') ?></h2>
  <ul class="sub-feature-list">
    <li><?= icon('check') ?><span><?= $limit !== null ? bilingual('حتى ' . $limit . ' ' . ($limit === 1 ? 'فرع' : ($limit === 2 ? 'فرعين' : 'فروع')), 'Up to ' . $limit . ' ' . ($limit === 1 ? 'branch' : 'branches')) : bilingual('عدد الفروع: الحد غير مسجّل', 'Branches: limit not recorded') ?></span></li>
    <li><?= icon('check') ?><span><?= plan_accounts_text($limit) ?></span></li>
    <?php foreach ($current['features'] as $feature): ?>
      <li><?= icon('check') ?><span><?= bilingual((string) $feature['ar'], (string) $feature['en']) ?></span></li>
    <?php endforeach; ?>
  </ul>
  <?php if ($current['features'] === []): ?>
    <p class="muted-text small-text"><?= bilingual('لم تُسجّل مزايا تفصيلية لإصدار هذه الباقة.', 'No detailed features were recorded for this plan version.') ?></p>
  <?php endif; ?>
</section>
<?php endif; ?>

<!-- ---------- Invoices and payments (folded) ---------- -->
<details class="panel mgr-sub-section" id="sub-billing">
  <summary><?= bilingual('الفواتير والمدفوعات', 'Invoices & payments', 'span', 'mgr-sub-title') ?>
    <span class="mgr-sub-hint"><?php if ($legacy_money || $details['payment_status'] === 'unknown'): ?><?= bilingual('بيانات الدفع لهذه الفترة غير متوفرة', 'Payment details for this period are not available') ?>
      <?php else: ?><?= bilingual('المستحق: ', 'Outstanding: ') ?><?= money_cell($details['outstanding_fils']) ?><?php endif; ?></span></summary>
  <?php if ($details['billing']['invoices'] === [] && $details['billing']['payments'] === []): ?>
    <p class="muted-text"><?= $legacy_money ? bilingual('بيانات الدفع لهذه الفترة غير متوفرة.', 'Payment details for this period are not available.')
        : bilingual('لا توجد فواتير أو مدفوعات اشتراك مسجلة.', 'No subscription invoices or payments are recorded.') ?></p>
  <?php else: ?>
    <?php if ($details['billing']['invoices'] !== []): ?>
      <div class="table-wrapper"><table class="data-table compact-table">
        <thead><tr><th scope="col"><?= bilingual('الرقم', 'Number') ?></th><th scope="col"><?= bilingual('الفترة', 'Period') ?></th><th scope="col"><?= bilingual('الإجمالي', 'Total') ?></th>
          <th scope="col"><?= bilingual('المدفوع', 'Paid') ?></th><th scope="col"><?= bilingual('الرصيد', 'Balance') ?></th><th scope="col"><?= bilingual('الاستحقاق', 'Due') ?></th>
          <th scope="col"><?= bilingual('الحالة', 'Status') ?></th><th scope="col"><span class="visually-hidden"><?= translated('common.actions') ?></span></th></tr></thead>
        <tbody>
          <?php foreach (array_reverse($details['billing']['invoices']) as $row): ?>
            <tr><td><?= ltr_text($row['invoice_number']) ?></td><td><bdi dir="ltr" class="date-range"><?= format_date($row['description']['start_date']) ?> → <?= format_date($row['description']['end_date']) ?></bdi></td>
              <td><?= money_cell($row['total_fils']) ?></td><td><?= money_cell($row['paid_fils']) ?></td><td><?= money_cell($row['balance_fils']) ?></td>
              <td><?= format_date($row['due_date']) ?></td><td><?= billing_badge('pay', $row['status']) ?></td>
              <td><a class="button button-ghost button-small" href="/subscription-document.php?type=invoice&amp;id=<?= (int) $row['id'] ?>" target="_blank" rel="noopener"><?= icon('printer') ?><?= bilingual('عرض / طباعة', 'View / print') ?></a></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
    <?php if ($details['billing']['payments'] !== []): ?>
      <h3 class="mgr-sub-subtitle"><?= bilingual('المدفوعات', 'Payments') ?></h3>
      <ul class="plain-list">
        <?php foreach (array_reverse($details['billing']['payments']) as $p): ?>
          <li><?= billing_badge('kind', $p['kind']) ?> <?= ltr_text($p['document_number']) ?> · <?= money_cell($p['kind'] === 'payment' ? (int) $p['amount_fils'] : -(int) $p['amount_fils']) ?> · <?= format_date($p['entry_date']) ?> ·
            <?= billing_text('method', $p['method']) ?> · <a href="/subscription-document.php?type=receipt&amp;id=<?= (int) $p['id'] ?>" target="_blank" rel="noopener"><?= bilingual('الإيصال', 'Receipt') ?></a></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  <?php endif; ?>
</details>

<!-- ---------- Subscription details: periods and history (folded) ---------- -->
<details class="panel mgr-sub-section" id="sub-details">
  <summary><?= bilingual('تفاصيل الاشتراك', 'Subscription details', 'span', 'mgr-sub-title') ?></summary>
  <dl class="details-list compact-details">
    <div><dt><?= bilingual('الفترة الحالية', 'Current period') ?></dt><dd><?= $current ? '<bdi dir="ltr" class="date-range">' . format_date($current['start_date']) . ' → ' . format_date($current['end_date']) . '</bdi>' : '—' ?></dd></div>
    <?php if ($current !== null && $current['version'] !== null): ?>
      <div><dt><?= bilingual('إصدار الباقة', 'Plan version') ?></dt><dd class="num"><?= (int) $current['version'] ?></dd></div>
    <?php endif; ?>
    <?php foreach ($details['scheduled'] as $period): ?>
      <div><dt><?= bilingual('فترة مجدولة', 'Scheduled period') ?></dt><dd><bdi dir="ltr" class="date-range"><?= format_date($period['start_date']) ?> → <?= format_date($period['end_date']) ?></bdi> · <?= bilingual((string) $period['name_ar'], (string) $period['name_en']) ?></dd></div>
    <?php endforeach; ?>
    <?php foreach (array_filter($details['periods'] ?? [], fn ($period) => $current === null || (int) $period['id'] !== (int) $current['id']) as $period): ?>
      <?php if (($period['end_date'] ?? '') >= $today) continue; ?>
      <div><dt><?= bilingual('فترة سابقة', 'Earlier period') ?></dt><dd><bdi dir="ltr" class="date-range"><?= format_date($period['start_date']) ?> → <?= format_date($period['end_date']) ?></bdi>
        <?php if ($period['agreed_price_fils'] === null): ?> · <span class="muted-text"><?= bilingual('بيانات الدفع لهذه الفترة غير متوفرة', 'Payment details for this period are not available') ?></span><?php endif; ?></dd></div>
    <?php endforeach; ?>
  </dl>
  <?php if ($legacy_money): ?>
    <p class="muted-text small-text"><?= bilingual('بيانات الدفع لهذه الفترة غير متوفرة: سُجّلت قبل نظام الفوترة في التطبيق.', 'Payment details for this period are not available: it was recorded before billing existed in the app.') ?></p>
  <?php endif; ?>
</details>

<details class="panel mgr-sub-section" id="renewal-instructions">
  <summary><?= bilingual('طريقة التجديد والدفع', 'How to renew and pay', 'span', 'mgr-sub-title') ?>
    <span class="mgr-sub-hint"><?= bilingual('يدويًا مع إدارة المنصة', 'Manually with the platform team') ?></span></summary>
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
</details>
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
