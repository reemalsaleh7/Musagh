<?php
require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/views/employee_views.php';
$account = employee_page('sell', '/sales.php', 'nav.sales');
render_app_start($account, '/sales.php', 'Sales & Pricing');
render_page_header('البيع والتسعير', 'Sales & Pricing');
?>
<section class="panel">
  <form id="sale-scan" class="form-actions">
    <label class="form-label"><?= bilingual('امسح الباركود أو أدخل الرمز أو الوصف', 'Scan barcode or enter code or description') ?>
      <input class="form-input" name="code" autofocus required maxlength="80" autocomplete="off" dir="auto">
    </label>
    <?php employee_submit('إضافة بالرمز', 'Add by code'); ?>
    <button class="button button-outline" type="button" id="sale-search"><?= bilingual('بحث', 'Search') ?></button>
  </form>
  <div id="sale-search-results" aria-live="polite"></div>
  <div class="table-wrapper"><table class="data-table"><thead><tr>
    <th><?= translated('item.code') ?></th><th><?= translated('item.weight') ?></th><th><?= translated('price.gold') ?></th>
    <th><?= translated('price.making') ?></th><th><?= translated('price.fees') ?></th><th><?= bilingual('الخصم', 'Discount') ?></th>
    <th><?= translated('price.vat') ?></th><th><?= translated('price.total') ?></th><th><?= translated('common.actions') ?></th>
  </tr></thead><tbody id="sale-cart"></tbody></table></div>
  <label class="form-label"><?= bilingual('خصم الفاتورة (د.ب)', 'Invoice discount (BHD)') ?>
    <input class="form-input" id="sale-discount" value="0" inputmode="decimal" dir="ltr">
  </label>
  <button type="button" class="button button-outline" id="sale-price"><?= bilingual('تحديث السعر وحالة الموافقة', 'Refresh price and approval status') ?></button>
  <p id="sale-total" aria-live="polite"></p><p id="sale-approval" aria-live="polite"></p>
  <button type="button" class="button button-outline" id="sale-request-discount" hidden><?= bilingual('طلب موافقة المدير على الخصم', 'Request manager discount approval') ?></button>
  <?= bilingual('يُعاد التحقق من السعر والتوفر عند البيع. أي تغيير يستلزم مراجعة السعر مجددًا.', 'Price and availability are checked again at checkout. Any change requires a new quote.', 'p', 'muted-text') ?>
</section>
<form class="panel" id="sale-checkout">
  <div class="form-grid form-grid-3">
    <?php employee_input('customer_name', 'اسم العميل (اختياري)', 'Customer name (optional)'); ?>
    <label class="form-label"><?= bilingual('طريقة الدفع', 'Payment method') ?><select class="form-input" name="payment_method">
      <option value="cash"><?= tx('نقدًا', 'Cash') ?></option><option value="card"><?= tx('بطاقة', 'Card') ?></option>
      <option value="bank_transfer"><?= tx('تحويل بنكي', 'Bank transfer') ?></option>
    </select></label>
    <?php employee_input('payment_reference', 'مرجع الدفع (للبطاقة أو التحويل)', 'Payment reference (card or transfer)'); ?>
  </div>
  <?php employee_submit('تسجيل البيع وإنشاء الفاتورة', 'Record sale and create invoice'); ?>
  <button class="button button-outline" type="button" id="sale-retry" hidden><?= bilingual('إعادة محاولة آخر بيع غير مؤكد', 'Retry last unconfirmed checkout') ?></button>
</form>
<?php render_app_end(['/assets/js/employee-workflows.js']); ?>
