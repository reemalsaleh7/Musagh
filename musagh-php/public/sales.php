<?php
require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/views/employee_views.php';
$account = employee_page('sell', '/sales.php', 'nav.sales');
require_once __DIR__ . '/../src/subscription_billing.php';
// The customer display is a plan module: switched off by the shop's plan, it is not offered (its APIs refuse it too)
$display_enabled = plan_module_enabled((int) $account['shop_id'], 'customer_display');
render_app_start($account, '/sales.php', 'Sales & Pricing');
render_page_header('البيع والتسعير', 'Sales & Pricing');
// The branch's cash register (src/cash_register.php): a short notice when no session is open
require_once __DIR__ . '/../src/cash_register.php';
if (register_schema_ready() && register_open_session(get_database_connection(), (int) $account['shop_id'], (int) $account['branch_id']) === null) {
    $register_required = register_required(get_database_connection(), (int) $account['shop_id']);
    echo '<div class="sale-register-note' . ($register_required ? ' is-required' : '') . '" role="status">' . icon('lock')
        . ($register_required ? bilingual('الصندوق مغلق: افتح الصندوق لتسجيل البيع.', 'The register is closed: open it to record sales.')
                              : bilingual('الصندوق مغلق: المبيعات لن تُحسب في وردية حتى تفتح الصندوق.', 'The register is closed: sales are not counted in a shift until you open it.'))
        . '<a class="button button-outline button-small" href="/register.php">' . bilingual('فتح الصندوق', 'Open register') . '</a></div>';
}
?>
<div class="sale-page">
<?php if ($display_enabled): ?>
<section class="panel sale-display-bar" aria-label="<?= escape_html(tx('شاشة العميل', 'Customer display')) ?>">
  <div class="sale-display-actions">
    <button type="button" class="button button-outline" id="sale-display-open"><?= icon('eye') ?><?= bilingual('فتح شاشة العميل', 'Open customer display') ?></button>
    <button type="button" class="button button-outline" id="sale-device-open"><?= bilingual('ربط جهاز آخر', 'Link another device') ?></button>
    <button type="button" class="button button-ghost" id="sale-display-close" hidden><?= bilingual('إغلاق شاشة العميل', 'Close customer display') ?></button>
    <span class="sale-display-status" id="sale-display-status" aria-live="polite"></span>
    <button type="button" class="button button-outline sale-cancel" id="sale-cancel"><?= icon('x') ?><?= bilingual('إلغاء البيع', 'Cancel sale') ?></button>
  </div>

  <!-- Pairing a display on another device (iPad) on the same Wi-Fi: QR code made in this browser, one-time link -->
  <div class="sale-device" id="sale-device" hidden>
    <div class="sale-device-qr" id="sale-device-qr"></div>
    <div class="sale-device-body">
      <h2 class="sale-device-title"><?= bilingual('ربط شاشة العميل بجهاز آخر', 'Link the customer display to another device') ?></h2>
      <ol class="sale-device-steps">
        <li><?= bilingual('وصّل الآيباد بنفس شبكة Wi-Fi التي يتصل بها هذا الجهاز.', 'Connect the iPad to the same Wi-Fi as this computer.') ?></li>
        <li><?= bilingual('افتح الكاميرا في الآيباد ووجّهها إلى الرمز، ثم اضغط الرابط الذي يظهر.', 'Open the iPad camera, point it at the code, then tap the link that appears.') ?></li>
        <li><?= bilingual('أو انسخ الرابط وافتحه في Safari على الآيباد.', 'Or copy the link and open it in Safari on the iPad.') ?></li>
      </ol>
      <div class="sale-device-field">
        <label class="form-label" for="sale-device-link"><?= bilingual('رابط الربط (يُستخدم مرة واحدة)', 'Pairing link (works once)') ?></label>
        <div class="sale-device-copy">
          <input class="form-input" id="sale-device-link" readonly dir="ltr">
          <button type="button" class="button button-outline" id="sale-device-copy"><?= bilingual('نسخ', 'Copy') ?></button>
        </div>
      </div>
      <p class="sale-device-state" id="sale-device-state" aria-live="polite"></p>
      <div class="sale-device-buttons">
        <button type="button" class="button button-outline" id="sale-device-new" hidden><?= bilingual('إنشاء رابط جديد', 'Create a new link') ?></button>
        <button type="button" class="button button-ghost" id="sale-device-hide"><?= bilingual('إخفاء', 'Hide') ?></button>
      </div>
    </div>
  </div>
</section>
<?php endif; ?>

<?php if (!$display_enabled): ?><p><button type="button" class="button button-outline" id="sale-cancel"><?= bilingual('إلغاء البيع', 'Cancel sale') ?></button></p><?php endif; ?>
<section class="panel sale-section" aria-labelledby="sale-cart-title">
  <h2 class="sale-section-title" id="sale-cart-title"><?= bilingual('السلة', 'Cart') ?></h2>
  <form id="sale-scan" class="sale-scan">
    <div class="form-field sale-scan-field">
      <label class="form-label" for="sale-code"><?= bilingual('امسح الباركود أو أدخل الرمز أو الوصف', 'Scan barcode or enter code or description') ?></label>
      <input class="form-input" id="sale-code" name="code" autofocus required maxlength="80" autocomplete="off" dir="auto">
    </div>
    <div class="sale-scan-buttons">
      <?php employee_submit('إضافة بالرمز', 'Add by code'); ?>
      <button class="button button-outline" type="button" id="sale-search"><?= bilingual('بحث', 'Search') ?></button>
    </div>
  </form>
  <div class="sale-search-results" id="sale-search-results" aria-live="polite"></div>
  <div class="sale-cart-tools">
    <button type="button" class="button button-outline button-small" id="sale-remove-selected" disabled><?= bilingual('إزالة المحدد', 'Remove selected') ?><span data-count></span></button>
    <button type="button" class="button button-ghost button-small" id="sale-empty" disabled><?= bilingual('إفراغ السلة', 'Empty cart') ?></button>
  </div>
  <div class="table-wrapper"><table class="data-table"><thead><tr>
    <th class="sale-pick-column"><input type="checkbox" id="sale-select-all" disabled aria-label="<?= escape_html(tx('تحديد الكل', 'Select all')) ?>" title="<?= escape_html(tx('تحديد الكل', 'Select all')) ?>"></th>
    <th><?= translated('item.code') ?></th><th><?= translated('item.weight') ?></th><th><?= translated('price.gold') ?></th>
    <th><?= translated('price.making') ?></th><th><?= translated('price.fees') ?></th><th><?= bilingual('الخصم', 'Discount') ?></th>
    <th><?= translated('price.vat') ?></th><th><?= translated('price.total') ?></th><th><?= translated('common.actions') ?></th>
  </tr></thead><tbody id="sale-cart"></tbody></table></div>

  <div class="sale-pricing">
    <!-- Discount of the CURRENT item only (the last scanned). Each item keeps its own discount. -->
    <div class="form-field sale-discount-field">
      <label class="form-label" for="sale-discount"><?= bilingual('خصم القطعة الحالية (د.ب)', 'Current item discount (BHD)') ?>
        <span class="sale-discount-code" id="sale-discount-item" dir="ltr">—</span></label>
      <input class="form-input" id="sale-discount" value="0" inputmode="decimal" dir="ltr" disabled>
    </div>
    <button type="button" class="button button-outline" id="sale-price"><?= bilingual('تحديث السعر وحالة الموافقة', 'Refresh price and approval status') ?></button>
    <?php // Optional reason, sent with the request (shown to the manager); only while a request can be sent ?>
    <div class="form-field sale-discount-note" id="sale-discount-note-field" hidden>
      <label class="form-label" for="sale-discount-note"><?= bilingual('سبب الخصم (اختياري)', 'Discount reason (optional)') ?></label>
      <input class="form-input" id="sale-discount-note" maxlength="200" dir="auto" autocomplete="off">
    </div>
    <button type="button" class="button button-outline" id="sale-request-discount" hidden><?= bilingual('طلب موافقة المدير على الخصم', 'Request manager discount approval') ?></button>
  </div>
  <p class="sale-status" id="sale-price-state" aria-live="polite"></p>
  <p class="sale-status" id="sale-approval" aria-live="polite"></p>
  <p class="sale-status" id="sale-feedback" role="status" aria-live="polite"></p>
  <div class="sale-summary">
    <p class="sale-total" id="sale-total" aria-live="polite"></p>
    <?= bilingual('يُعاد التحقق من السعر والتوفر عند البيع. أي تغيير يستلزم مراجعة السعر مجددًا.', 'Price and availability are checked again at checkout. Any change requires a new quote.', 'p', 'muted-text') ?>
  </div>
</section>

<form class="panel sale-section sale-payment" id="sale-checkout" aria-labelledby="sale-payment-title">
  <h2 class="sale-section-title" id="sale-payment-title"><?= bilingual('الدفع وإتمام البيع', 'Payment and checkout') ?></h2>
  <div class="form-grid form-grid-3">
    <?php employee_input('customer_name', 'اسم العميل (اختياري)', 'Customer name (optional)'); ?>
    <div class="form-field"><label class="form-label"><?= bilingual('طريقة الدفع', 'Payment method') ?><select class="form-input" name="payment_method">
      <option value="cash"><?= tx('نقدًا', 'Cash') ?></option><option value="card"><?= tx('بطاقة', 'Card') ?></option>
      <option value="bank_transfer"><?= tx('تحويل بنكي', 'Bank transfer') ?></option>
    </select></label></div>
    <?php employee_input('payment_reference', 'مرجع الدفع (للبطاقة أو التحويل)', 'Payment reference (card or transfer)'); ?>
  </div>
  <div class="sale-payment-buttons">
    <?php employee_submit('تسجيل البيع وإنشاء الفاتورة', 'Record sale and create invoice'); ?>
    <button class="button button-outline" type="button" id="sale-retry" hidden><?= bilingual('إعادة محاولة آخر بيع غير مؤكد', 'Retry last unconfirmed checkout') ?></button>
  </div>
</form>
</div>
<?php render_app_end($display_enabled ? ['/assets/js/qr-code.js', '/assets/js/customer-display-cashier.js', '/assets/js/employee-workflows.js'] : ['/assets/js/employee-workflows.js']); ?>
