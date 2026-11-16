<?php
/*
 * DEVELOPMENT-ONLY test harness for the customer display (only when the server runs with MUSAGH_DEV_TOOLS=1,
 * e.g. started with scripts/start-app-dev.cmd; the normal scripts/start-app.cmd does NOT enable it). It is NOT the sales page and saves NO sale, invoice or stock change:
 * it only builds a cart, asks the server to price it, and drives the paired customer display.
 * The real integration into sales.php is described in docs/customer-display-integration.md.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/customer_display.php';

if (!dev_tools_enabled()) {
    http_response_code(404);
    exit('Not found');
}
$account = require_capability_page('sell');
$branch = get_selling_branch($account);

render_app_start($account, '/sales.php', 'Customer display test');
render_page_header('اختبار شاشة العميل (للتطوير فقط)', 'Customer display test (development only)',
    'هذه الصفحة لاختبار شاشة العميل فقط. لا تحفظ أي بيع أو فاتورة.', 'This page only tests the customer display. It saves no sale or invoice.');
?>

<div class="note note-error" role="note">
  <?= icon('info') ?>
  <?= bilingual('أداة تطوير: ليست صفحة المبيعات. "محاكاة إتمام البيع" لا تحفظ شيئًا.',
      'Development tool: not the sales page. "Simulate completed sale" saves nothing.', 'div') ?>
</div>
<div class="note" role="note">
  <?= icon('info') ?>
  <?= bilingual('كل تبويب كاشير مستقل: له سلته وشاشة عميله، حتى بنفس الحساب ونفس المتصفح. التبويب المنسوخ يبدأ بلا شاشة عميل ولا يشارك شاشة التبويب الأصلي.',
      'Each cashier tab is independent: its own cart and its own customer display, even with the same account in the same browser. A duplicated tab starts without a display and never shares the original tab\'s display.', 'div') ?>
</div>

<?php if ($branch === null): ?>
  <div class="panel"><?php render_empty_state('building-2', 'لا يوجد فرع نشط', 'No active branch', '', ''); ?></div>
<?php else: ?>
  <section class="panel dev-display-panel">
    <div class="dev-display-row">
      <button type="button" class="button button-primary" id="open-display"><?= icon('scan-barcode') ?><?= bilingual('فتح شاشة العميل', 'Open customer display') ?></button>
      <span class="badge badge-neutral" id="display-status"><?= bilingual('شاشة العميل غير مفتوحة', 'Customer display not open') ?></span>
      <span class="muted-text small-text"><?= bilingual('الفرع: ', 'Branch: ') ?><?= bilingual_field($branch, 'name') ?></span>
    </div>
    <p class="muted-text small-text">
      <?= bilingual('اسحب نافذة شاشة العميل إلى الشاشة الثانية (وضع "توسيع" في ويندوز) ثم اضغط "ملء الشاشة". للتجربة على جهاز واحد ضع النافذتين جنبًا إلى جنب.',
          'Drag the customer display window to the second monitor (Windows "Extend" mode), then press "Full screen". To test on one laptop, put the two windows side by side.') ?>
    </p>

    <form class="dev-display-row" id="add-item-form" novalidate>
      <label class="visually-hidden" for="item-code"><?= translated('item.code') ?></label>
      <input class="form-input" id="item-code" autocomplete="off" dir="ltr" placeholder="MS-10001">
      <button type="submit" class="button button-outline"><?= icon('plus') ?><?= bilingual('إضافة قطعة', 'Add item') ?></button>
      <label class="form-label" for="discount"><?= bilingual('الخصم (د.ب)', 'Discount (BHD)') ?></label>
      <input class="form-input dev-discount" id="discount" dir="ltr" inputmode="decimal" placeholder="0.000">
    </form>

    <div class="table-wrapper">
      <table class="data-table">
        <thead>
          <tr>
            <th><?= translated('item.code') ?></th><th><?= translated('item.type') ?></th><th><?= translated('item.karat') ?></th>
            <th><?= bilingual('الوزن (غ)', 'Weight (g)') ?></th><th><?= bilingual('سعر الغرام', 'Per gram') ?></th>
            <th><?= bilingual('الذهب', 'Gold') ?></th><th><?= bilingual('المصنعية', 'Making') ?></th><th><?= bilingual('الرسوم', 'Fees') ?></th>
            <th><?= bilingual('الخصم', 'Discount') ?></th><th><?= bilingual('الضريبة', 'VAT') ?></th><th><?= bilingual('الإجمالي', 'Total') ?></th><th></th>
          </tr>
        </thead>
        <tbody id="cart-rows"></tbody>
        <tfoot><tr><th colspan="10"><?= bilingual('الإجمالي (د.ب)', 'Total (BHD)') ?></th><th class="num" id="cart-total">0.000</th><th></th></tr></tfoot>
      </table>
    </div>

    <div class="form-actions">
      <button type="button" class="button button-outline" id="cancel-sale"><?= bilingual('إلغاء البيع', 'Cancel sale') ?></button>
      <button type="button" class="button button-outline danger-text" id="fail-sale"><?= bilingual('محاكاة فشل حفظ البيع', 'Simulate failed save') ?></button>
      <button type="button" class="button button-primary" id="complete-sale"><?= bilingual('محاكاة إتمام البيع', 'Simulate completed sale') ?></button>
    </div>
  </section>
<?php endif; ?>
<?php
render_app_end($branch === null ? [] : ['/assets/js/customer-display-cashier.js', '/assets/js/dev-customer-display.js']);
