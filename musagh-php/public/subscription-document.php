<?php
/*
 * Printable subscription invoice, payment receipt or credit note (reversal / refund).
 *   /subscription-document.php?type=invoice&id=N     /subscription-document.php?type=receipt&id=N
 * Allowed: the platform administrator, or the manager of THAT shop (tenant isolation: any other shop gets 404).
 * Uses the company and shop details saved on the invoice when it was issued (later edits do not change it).
 * "Download": the browser's Print -> Save as PDF.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/page_head.php';
require_once __DIR__ . '/../src/views/billing_views.php';

$account = require_signed_in_page();
require_billing_schema(false);
$type = ($_GET['type'] ?? '') === 'receipt' ? 'receipt' : 'invoice';
$id = ctype_digit((string) ($_GET['id'] ?? '')) ? (int) $_GET['id'] : 0;
$database = get_database_connection();

if ($type === 'invoice') {
    $statement = $database->prepare('SELECT * FROM subscription_invoices WHERE id = :id');
    $statement->execute(['id' => $id]);
    $invoice = $statement->fetch();
    $payment = null;
} else {
    $statement = $database->prepare('SELECT p.*, a.display_name_ar, a.display_name_en FROM subscription_payments p LEFT JOIN accounts a ON a.id = p.recorded_by WHERE p.id = :id');
    $statement->execute(['id' => $id]);
    $payment = $statement->fetch();
    $invoice = false;
    if ($payment) {
        $statement = $database->prepare('SELECT * FROM subscription_invoices WHERE id = :id');
        $statement->execute(['id' => $payment['invoice_id']]);
        $invoice = $statement->fetch();
    }
}
$allowed = $invoice !== false && ($account['role'] === 'admin'
    || (account_can($account, 'subscription') && (int) $account['shop_id'] === (int) $invoice['shop_id']));
if (!$allowed) {
    http_response_code(404);
    require __DIR__ . '/no-access.php';
    exit;
}
$billing = shop_billing($database, (int) $invoice['shop_id'], get_today());
$money = array_column($billing['invoices'], null, 'id')[(int) $invoice['id']];
$company = json_decode($invoice['company'], true);
$customer = json_decode($invoice['customer'], true);
$description = json_decode($invoice['description'], true);
$title = $type === 'invoice' ? ['فاتورة اشتراك', 'Subscription invoice']
    : ($payment['kind'] === 'payment' ? ['إيصال دفع', 'Payment receipt'] : ($payment['kind'] === 'refund' ? ['إشعار استرداد', 'Refund note'] : ['إشعار تصحيح دفعة', 'Payment reversal note']));
$number = $type === 'invoice' ? $invoice['invoice_number'] : $payment['document_number'];
?>
<!doctype html>
<?= html_open_tag() ?>
<head><?php render_page_head($title[1] . ' ' . $number . ' · Musagh | مُصاغ'); ?></head>
<body class="document-page">
  <div class="document-actions no-print">
    <button type="button" class="button button-primary" onclick="window.print()"><?= icon('printer') ?><?= bilingual('طباعة / حفظ PDF', 'Print / save as PDF') ?></button>
    <button type="button" class="button button-outline" data-action="toggle-language"><?= icon('languages') ?><?= bilingual('English', 'العربية') ?></button>
  </div>
  <article class="document">
    <header class="document-header">
      <img class="document-logo" src="/assets/img/brand/musagh-logo_burgundy.png" alt="مُصاغ MUSAGH">
      <div class="document-company">
        <strong><?= bilingual((string) $company['company_name_ar'], (string) $company['company_name_en']) ?></strong>
        <?php if ($company['company_cr_number'] !== ''): ?><div><?= bilingual('س.ت', 'CR') ?> <?= ltr_text($company['company_cr_number']) ?></div><?php endif; ?>
        <?php if ($company['company_vat_number'] !== ''): ?><div><?= bilingual('الرقم الضريبي', 'VAT no.') ?> <?= ltr_text($company['company_vat_number']) ?></div><?php endif; ?>
        <?php if ($company['company_address_ar'] . $company['company_address_en'] !== ''): ?><div><?= bilingual((string) $company['company_address_ar'], (string) $company['company_address_en']) ?></div><?php endif; ?>
        <?php if ($company['company_phone'] . $company['company_email'] !== ''): ?><div><?= ltr_text(trim($company['company_phone'] . ' ' . $company['company_email'])) ?></div><?php endif; ?>
      </div>
    </header>
    <h1 class="document-title"><?= bilingual(...$title) ?> <?= ltr_text($number) ?></h1>
    <?php if ($invoice['status'] === 'void'): ?><p class="billing-flag" data-tone="error"><?= bilingual('فاتورة ملغاة', 'VOID invoice') ?> · <?= escape_html((string) $invoice['void_reason']) ?></p><?php endif; ?>
    <dl class="document-meta">
      <div><dt><?= bilingual('العميل', 'Customer') ?></dt><dd><?= bilingual($customer['name_ar'], $customer['name_en']) ?> · <?= bilingual('س.ت', 'CR') ?> <?= ltr_text($customer['cr_number']) ?></dd></div>
      <?php if ($type === 'invoice'): ?>
        <div><dt><?= bilingual('تاريخ الإصدار', 'Issue date') ?></dt><dd><?= format_date($invoice['issue_date']) ?></dd></div>
        <div><dt><?= bilingual('تاريخ الاستحقاق', 'Due date') ?></dt><dd><?= format_date($invoice['due_date']) ?></dd></div>
      <?php else: ?>
        <div><dt><?= bilingual('التاريخ', 'Date') ?></dt><dd><?= format_date($payment['entry_date']) ?></dd></div>
        <div><dt><?= bilingual('عن الفاتورة', 'For invoice') ?></dt><dd><?= ltr_text($invoice['invoice_number']) ?></dd></div>
        <div><dt><?= bilingual('الطريقة', 'Method') ?></dt><dd><?= billing_text('method', $payment['method']) ?><?= $payment['reference'] !== '' ? ' · ' . ltr_text($payment['reference']) : '' ?></dd></div>
        <div><dt><?= bilingual('سجّلها', 'Recorded by') ?></dt><dd><?= bilingual((string) $payment['display_name_ar'], (string) $payment['display_name_en']) ?> · <?= format_date_time($payment['recorded_at']) ?></dd></div>
        <?php if ($payment['reason'] !== ''): ?><div><dt><?= bilingual('السبب / ملاحظة', 'Reason / note') ?></dt><dd><?= escape_html($payment['reason']) ?></dd></div><?php endif; ?>
      <?php endif; ?>
    </dl>

    <?php if ($type === 'invoice'): ?>
      <table class="data-table document-lines">
        <thead><tr><th scope="col"><?= bilingual('البيان', 'Description') ?></th><th scope="col"><?= bilingual('المبلغ', 'Amount') ?></th></tr></thead>
        <tbody>
          <tr><td><?= bilingual('اشتراك منصة مُصاغ: ' . $description['name_ar'] . ' (الإصدار ' . $description['plan_version'] . ')', 'Musagh platform subscription: ' . $description['name_en'] . ' (version ' . $description['plan_version'] . ')') ?>
              <div class="muted-text"><?= billing_text('cycle', $description['billing_cycle']) ?> × <?= (int) $description['cycles'] ?> · <?= format_date($description['start_date']) ?> → <?= format_date($description['end_date']) ?></div></td>
            <td><?= money_cell((int) $invoice['list_price_fils']) ?></td></tr>
          <?php if ((int) $invoice['discount_fils'] > 0): ?><tr><td><?= bilingual('خصم', 'Discount') ?>: <?= escape_html($invoice['discount_reason']) ?></td><td>−<?= money_cell((int) $invoice['discount_fils']) ?></td></tr><?php endif; ?>
          <tr><td><?= bilingual('المجموع قبل الضريبة', 'Subtotal') ?></td><td><?= money_cell((int) $invoice['subtotal_fils']) ?></td></tr>
          <tr><td><?= $invoice['tax_mode'] === 'vat' ? bilingual('ضريبة القيمة المضافة', 'VAT') . ' ' . format_percent((int) $invoice['tax_rate_bp']) : bilingual('بدون ضريبة', 'No tax') ?></td><td><?= money_cell((int) $invoice['tax_fils']) ?></td></tr>
          <tr class="document-total"><td><?= bilingual('الإجمالي', 'Total') ?></td><td><?= money_cell((int) $invoice['total_fils']) ?></td></tr>
          <tr><td><?= bilingual('المدفوع', 'Paid') ?></td><td><?= money_cell($money['paid_fils']) ?></td></tr>
          <tr><td><?= bilingual('الرصيد المستحق', 'Balance due') ?></td><td><strong><?= money_cell($money['balance_fils']) ?></strong> <?= billing_badge('pay', $money['status']) ?></td></tr>
        </tbody>
      </table>
    <?php else: ?>
      <p class="document-amount"><?= bilingual('المبلغ', 'Amount') ?>: <strong><?= money_cell((int) $payment['amount_fils']) ?></strong></p>
      <p class="muted-text"><?= bilingual('رصيد الفاتورة بعد كل القيود حتى الآن', 'Invoice balance after all entries so far') ?>: <?= money_cell($money['balance_fils']) ?></p>
    <?php endif; ?>
    <footer class="document-footer muted-text"><?= bilingual('دفع يدوي: لا يوجد خصم تلقائي ولا بوابة دفع. هذا المستند صادر من منصة مُصاغ.',
        'Manual payment: no automatic charge and no payment gateway. Issued by the Musagh platform.') ?></footer>
  </article>
  <?php render_common_scripts(); ?>
</body>
</html>
