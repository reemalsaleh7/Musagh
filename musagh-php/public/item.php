<?php
/*
 * Item details: photo, barcode, details, current price estimate and history (FR12, FR16, FR18).
 * The price estimate uses the latest REAL gold rate; with no fresh rate, no price is shown.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/views/item_type_views.php';
require_once __DIR__ . '/../src/views/item_history_views.php';
require_once __DIR__ . '/../src/inventory.php';
require_once __DIR__ . '/../src/shop_settings.php';
require_once __DIR__ . '/../src/gold_rates.php';
require_once __DIR__ . '/../src/barcode.php';
require_once __DIR__ . '/../src/item_price_estimate.php';
require_once __DIR__ . '/../src/approvals.php';

$account = require_capability_page('view_inventory');
$item_id = inventory_read_id($_GET['id'] ?? null) ?? 0;
$item = $item_id > 0 ? find_item_for_account($account, $item_id) : null;
if ($item === null) {
    http_response_code(404);
    render_app_start($account, '/inventory.php', 'Item');
    echo '<div class="panel">';
    render_empty_state('package', 'القطعة غير موجودة', 'Item not found', 'قد تكون في فرع آخر أو غير موجودة.', 'It may be in another branch or not exist.');
    echo '</div>';
    render_app_end();
    exit;
}

$settings = get_shop_settings((int) $account['shop_id']);
$rate = get_latest_gold_rate();
$rate_status = get_gold_rate_status($rate, (int) $settings['rate_max_age_hours']);

$estimate = estimate_item_price($item, $rate, $rate_status, $settings);
$history = get_item_history($account, (int) $item['id']);
$can_edit_photo = account_can($account, 'register_inventory') && $item['status'] !== 'archived';
$can_edit_item = $can_edit_photo && item_can_be_edited($item);
$types = list_item_types((int) $account['shop_id']);

$header_actions = '<a class="button button-outline" href="/inventory.php">' . translated('common.back') . '</a>';
if ($can_edit_item) {
    $header_actions .= '<a class="button button-outline" href="/item-edit.php?id=' . (int) $item['id'] . '">' . icon('pencil') . translated('common.edit') . '</a>';
}
$header_actions .= '<a class="button button-primary" href="/labels.php?ids=' . (int) $item['id'] . '">' . icon('scan-barcode') . bilingual('طباعة الملصق', 'Print label') . '</a>';

render_app_start($account, '/inventory.php', $item['code']);
render_page_header($item['code'], $item['code'], '', '', $header_actions);
?>
<div class="item-layout">
  <section class="panel item-photo-panel">
    <?php render_item_thumbnail($item, 220); ?>
    <?php if ($can_edit_photo): ?>
      <form id="photo-form" class="photo-form" data-item-id="<?= (int) $item['id'] ?>">
        <div class="photo-actions">
          <label class="button button-outline button-small file-button">
            <?= icon('plus') ?><?= bilingual($item['photo_path'] ? 'تغيير الصورة' : 'إضافة صورة', $item['photo_path'] ? 'Change photo' : 'Add photo') ?>
            <input type="file" name="photo" accept="image/jpeg,image/png,image/webp" class="visually-hidden" id="photo-input">
          </label>
          <?php if ($item['photo_path'] !== null): ?>
            <button type="button" class="button button-outline button-small" id="photo-remove"
                    data-photo-version="<?= escape_html(hash('sha256', $item['photo_path'])) ?>"><?= bilingual('إزالة الصورة', 'Remove photo') ?></button>
          <?php endif; ?>
        </div>
        <p class="muted-text small-text"><?= bilingual('JPEG أو PNG أو WebP، حتى 3 ميغابايت.', 'JPEG, PNG or WebP, up to 3 MB.') ?></p>
        <p class="field-error" id="photo-message" role="alert"></p>
      </form>
    <?php endif; ?>
    <div class="item-barcode"><?= render_code128_svg($item['code'], 50) ?><div class="code-text"><?= escape_html($item['code']) ?></div></div>
  </section>

  <section class="panel details-panel">
    <a class="button button-outline button-small item-journey-link" href="/item-journey.php?id=<?= (int) $item['id'] ?>"><?= icon('history') ?><?= bilingual('عرض رحلة القطعة', 'View item journey') ?></a>
    <div class="item-title-row">
      <?= bilingual_field($item, 'description', 'h2', 'section-title') ?>
      <?= status_badge('status', $item['status']) ?>
    </div>
    <dl class="details-list">
      <div><dt><?= translated('item.type') ?></dt><dd><?= item_type_label($types, $item['item_type']) ?></dd></div>
      <div><dt><?= translated('item.karat') ?></dt><dd class="num"><?= (int) $item['karat'] ?>K</dd></div>
      <div><dt><?= translated('item.weight') ?></dt><dd class="num ltr"><?= format_mg_as_grams((int) $item['weight_mg']) ?> <?= tx('غ', 'g') ?></dd></div>
      <div><dt><?= translated('item.making') ?></dt><dd class="ltr-numbers"><?= escape_html(describe_making($item)) ?></dd></div>
      <div><dt><?= translated('item.fees') ?></dt><dd class="num ltr"><?= format_fils_as_bhd_display((int) $item['fees_fils']) ?> <?= tx('د.ب', 'BHD') ?></dd></div>
      <?php if (account_can($account, 'view_cost')): ?>
        <div><dt><?= bilingual('تكلفة شراء القطعة', 'Purchase cost per item') ?></dt><dd class="num ltr"><?= format_fils_as_bhd_display((int) $item['cost_fils']) ?> <?= tx('د.ب', 'BHD') ?></dd></div>
      <?php endif; ?>
      <div><dt><?= translated('item.supplier') ?></dt><dd><?= escape_html($item['supplier'] !== '' ? $item['supplier'] : '—') ?></dd></div>
      <div><dt><?= translated('common.branch') ?></dt><dd><?= bilingual_field($item, 'branch_name') ?></dd></div>
      <div><dt><?= translated('item.createdAt') ?></dt><dd class="num ltr"><?= escape_html(date('Y-m-d H:i', strtotime($item['created_at']))) ?></dd></div>
      <?php if ($item['updated_at'] !== null): ?>
        <div><dt><?= bilingual('آخر تعديل', 'Last edited') ?></dt><dd class="num ltr"><?= escape_html(date('Y-m-d H:i', strtotime($item['updated_at']))) ?></dd></div>
      <?php endif; ?>
    </dl>
    <?php if ($can_edit_photo && !$can_edit_item): ?>
      <p class="muted-text small-text">
        <?= bilingual('لا يمكن تعديل هذه القطعة لأنها ليست متوفرة (مباعة أو قيد النقل أو الفحص). الفواتير تحتفظ ببيانات القطعة كما كانت وقت البيع.',
            'This item cannot be edited because it is not available (sold, in transit or under inspection). Invoices keep the item details as they were at sale time.') ?>
      </p>
    <?php endif; ?>
  </section>

  <section class="panel price-example">
    <?= bilingual('السعر بسعر الذهب الحالي', 'Price at the current gold rate', 'h2', 'section-title') ?>
    <?php if ($estimate === null): ?>
      <div class="note">
        <?= icon('info') ?>
        <?= $rate_status === 'unavailable'
            ? bilingual('سعر الذهب غير متوفر، لذلك لا يمكن حساب السعر الآن.', 'The gold price is unavailable, so the price cannot be calculated now.', 'div')
            : bilingual('آخر سعر ذهب حقيقي أقدم من الحد المسموح، لذلك لا يُعرض سعر. حدّث السعر من صفحة الإعدادات.', 'The last real gold price is older than allowed, so no price is shown. Refresh it from the Settings page.', 'div') ?>
      </div>
    <?php else: ?>
      <dl class="price-breakdown">
        <div><dt><?= translated('price.gold') ?> (<?= (int) $item['karat'] ?>K)</dt><dd class="num ltr"><?= format_fils_as_bhd_display($estimate['gold_fils']) ?></dd></div>
        <div><dt><?= translated('price.making') ?></dt><dd class="num ltr"><?= format_fils_as_bhd_display($estimate['making_fils']) ?></dd></div>
        <div><dt><?= translated('price.fees') ?></dt><dd class="num ltr"><?= format_fils_as_bhd_display($estimate['fees_fils']) ?></dd></div>
        <div><dt><?= translated('price.vat') ?></dt><dd class="num ltr"><?= format_fils_as_bhd_display($estimate['vat_fils']) ?></dd></div>
        <div class="price-total"><dt><?= translated('price.total') ?></dt><dd class="num ltr"><?= format_fils_as_bhd_display($estimate['total_fils']) ?> <?= tx('د.ب', 'BHD') ?></dd></div>
      </dl>
      <p class="muted-text small-text">
        <?= bilingual('سعر 24K: ', '24K rate: ') ?><span class="num ltr"><?= format_fils_as_bhd_display((int) $rate['price_per_unit_fils']) ?></span>
        <?= tx('د.ب/غ', 'BHD/g') ?> · <?= translated('rate.source') ?>: <?= escape_html($rate['source']) ?>
        · <?= bilingual('آخر تحديث: ', 'Last update: ') ?><span class="num ltr"><?= escape_html(date('Y-m-d H:i', strtotime($rate['provider_updated_at'] ?? $rate['fetched_at']))) ?></span>
      </p>
      <?= bilingual('للعلم فقط: السعر النهائي يُحسب عند البيع بأحدث سعر وأي خصم معتمد.', 'For information: the final price is calculated at sale time with the latest rate and any approved discount.', 'p', 'muted-text small-text') ?>
    <?php endif; ?>
  </section>

  <?php render_item_history($history); ?>
</div>
<?php
// A sold item (manager): two separate actions, never mixed.
//   Correct the item status  - the item is "sold" by mistake (no 72 hours, no refund): src/approvals.php correct_item_status
//   Customer return          - a real sale the customer brings back (72 hours, refund at the branch): manager_start_return
$is_sold_manager = $account['role'] === 'manager' && account_can($account, 'approve') && $item['status'] === 'sold';
$sale_link = $is_sold_manager ? item_open_sale_line(get_database_connection(), (int) $account['shop_id'], (int) $item['id']) : null;
$return_open = $is_sold_manager ? open_return_for_item((int) $account['shop_id'], (int) $item['id']) : null;
if ($is_sold_manager): ?>
<section class="panel item-return" id="item-sold-actions">
  <div class="item-action">
    <div class="item-return-text">
      <h2 class="section-title"><?= bilingual('تصحيح حالة القطعة', 'Correct the item status') ?></h2>
      <p class="muted-text"><?= bilingual('إذا سُجّلت القطعة «مباعة» بالغلط وهي موجودة في الفرع. ليس مرتجعًا: لا يُرد مبلغ لأحد ولا يوجد حد 72 ساعة.',
        'If the item is marked "sold" by mistake and it is in the branch. Not a return: no money is paid back to anyone and there is no 72-hour limit.') ?></p>
    </div>
    <button type="button" class="button button-primary" id="item-correct-open"><?= icon('pencil') ?><?= bilingual('تصحيح حالة القطعة', 'Correct the item status') ?></button>
  </div>
  <?php if ($sale_link !== null): ?>
  <div class="item-action">
    <div class="item-return-text">
      <h2 class="section-title"><?= bilingual('مرتجع من العميل', 'Customer return') ?></h2>
      <?php if ($return_open !== null && $return_open['status'] === 'approved'): ?>
        <p class="msg" data-tone="info"><?= bilingual('الإرجاع معتمد وبانتظار أن يُكمل الفرع رد المبلغ من صندوقه ويؤكد حالة القطعة.',
          'The return is approved and waits for the branch to complete the refund from its register and confirm the item condition.') ?></p>
      <?php elseif ($return_open !== null): ?>
        <p class="msg" data-tone="warning"><?= bilingual('طلب الفرع لإرجاع هذه القطعة بانتظار قرارك.', 'The branch asked to return this item: it waits for your decision.') ?>
          <a href="/approvals.php?type=return"><?= bilingual('قرّر في الموافقات', 'Decide in Approvals') ?></a></p>
      <?php else: ?>
        <p class="muted-text"><?= bilingual('بيع حقيقي أرجع العميل قطعته: يُعتمد الإرجاع باسمك، ثم يرد الفرع المبلغ الأصلي من صندوقه ويتحقق من القطعة. خلال 72 ساعة من البيع.',
          'A real sale whose item the customer brings back: the return is approved in your name, then the branch refunds the original amount from its register and checks the item. Within 72 hours of the sale.') ?></p>
      <?php endif; ?>
    </div>
    <?php if ($return_open === null): ?>
      <button type="button" class="button button-outline" id="item-return-open"><?= icon('refresh-ccw') ?><?= bilingual('مرتجع من العميل', 'Customer return') ?></button>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <?php // ---------- Correct the item status ---------- ?>
  <dialog class="dialog" id="item-correct-dialog" aria-labelledby="item-correct-title">
    <form id="item-correct-form" data-item-id="<?= (int) $item['id'] ?>" <?= $sale_link !== null ? 'data-sale-line="' . (int) $sale_link['id'] . '"' : '' ?>>
      <div class="dialog-header"><h2 id="item-correct-title"><?= bilingual('تصحيح حالة القطعة', 'Correct the item status') ?></h2></div>
      <div class="dialog-body item-correct-body">
        <p class="item-correct-change"><?= bilingual('الحالة الآن: مباعة ← بعد التصحيح: متاحة', 'Status now: sold → after the correction: available') ?></p>
        <?php if ($sale_link === null): ?>
          <p class="msg" data-tone="info"><?= bilingual('لا توجد عملية بيع مرتبطة بهذه القطعة (لا فاتورة). تعود «متاحة» فقط، بدون مرتجع ولا حركة صندوق.',
            'No sale is linked to this item (no invoice). It only becomes available again: no return, no register movement.') ?></p>
        <?php else: ?>
          <div class="item-correct-sale" role="note">
            <p><strong><?= bilingual('القطعة مرتبطة ببيع مسجّل:', 'The item is linked to a recorded sale:') ?></strong></p>
            <ul>
              <li><?= bilingual('الفاتورة: ', 'Invoice: ') ?><bdi dir="ltr"><?= escape_html($sale_link['invoice_no']) ?></bdi></li>
              <li><?= bilingual('التاريخ: ', 'Date: ') ?><?= format_date_time($sale_link['sold_at']) ?> · <?= bilingual_field(['name_ar' => $sale_link['branch_name_ar'], 'name_en' => $sale_link['branch_name_en']], 'name') ?></li>
              <li><?= bilingual('المبلغ: ', 'Amount: ') ?><bdi dir="ltr" class="num"><?= format_fils_as_bhd_display((int) $sale_link['total_fils']) ?></bdi> <?= tx('د.ب', 'BHD') ?> · <?= translated('pay.' . $sale_link['payment_method']) ?></li>
            </ul>
            <p><?= bilingual('التصحيح هنا يعني إلغاء تسجيل هذا البيع، وليس استردادًا: تبقى الفاتورة في السجل مع علامة «ملغاة»، ويُخصم مبلغها من المبيعات، ولا يُسجَّل أي صرف أو استرداد.',
              'The correction here cancels this sale record; it is not a refund: the invoice stays in the history marked "cancelled", its amount comes off the sales, and no payout or refund is recorded.') ?></p>
            <p><?php if ($sale_link['register_session_id'] !== null && $sale_link['shift_status'] === 'open'): ?>
              <?= bilingual('الصندوق: وردية البيع ما زالت مفتوحة، فيُخصم المبلغ من مبيعاتها ويبقى النقد المتوقع صحيحًا.', 'Register: the sale\'s shift is still open, so the amount comes off its sales and the expected cash stays right.') ?>
            <?php elseif ($sale_link['register_session_id'] !== null): ?>
              <?= bilingual('الصندوق: وردية البيع مقفلة، فلا يتغيّر إقفالها (يظهر فرقها كما سُجّل في مراجعة الإقفال).', 'Register: the sale\'s shift is closed, so its closing does not change (its difference stays as recorded in the closing review).') ?>
            <?php else: ?>
              <?= bilingual('الصندوق: لم يُسجَّل البيع في وردية صندوق، فلا يتغيّر شيء فيه.', 'Register: the sale was not recorded in a register shift, so nothing changes there.') ?>
            <?php endif; ?></p>
            <p class="small-text"><?= bilingual('إذا كان البيع حقيقيًا وأرجع العميل القطعة، استخدم «مرتجع من العميل» بدلًا من التصحيح.',
              'If the sale was real and the customer brought the item back, use "Customer return" instead.') ?></p>
          </div>
          <?php if (!sale_void_ready()): ?>
            <p class="msg" data-tone="error"><?= bilingual('إلغاء تسجيل بيع غير مفعّل بعد على هذا الخادم (يحتاج تحديث قاعدة البيانات 017).', 'Cancelling a sale record is not enabled on this server yet (database update 017 is needed).') ?></p>
          <?php elseif ($return_open !== null): ?>
            <p class="msg" data-tone="error"><?= bilingual('لهذا البيع طلب إرجاع مفتوح: أنهِه أو ارفضه أولًا.', 'This sale has an open return request: finish or reject it first.') ?></p>
          <?php endif; ?>
        <?php endif; ?>
        <label class="item-correct-confirm"><input type="checkbox" name="confirmed_present" required>
          <?= bilingual('تأكدتُ أن القطعة موجودة فعليًا في ', 'I confirmed the item is physically in ') ?><strong><?= bilingual_field($item, 'branch_name') ?></strong></label>
        <label class="form-label" for="item-correct-reason"><?= bilingual('السبب (اختياري)', 'Reason (optional)') ?></label>
        <textarea class="input" id="item-correct-reason" name="reason" maxlength="500" rows="3"></textarea>
      </div>
      <p class="field-error" data-correct-error role="alert"></p>
      <div class="dialog-footer"><button type="button" class="button button-outline" id="item-correct-cancel"><?= translated('common.cancel') ?></button>
        <button type="submit" class="button button-primary" <?= $sale_link !== null && (!sale_void_ready() || $return_open !== null) ? 'disabled' : '' ?>>
          <?= $sale_link === null ? bilingual('إرجاعها «متاحة»', 'Make it available') : bilingual('إلغاء تسجيل البيع وإرجاعها «متاحة»', 'Cancel the sale record and make it available') ?></button></div>
    </form>
  </dialog>

  <?php // ---------- Customer return (a real sale) ---------- ?>
  <?php if ($sale_link !== null && $return_open === null): ?>
  <dialog class="dialog" id="item-return-dialog" aria-labelledby="item-return-title">
    <form id="item-return-form" data-item-id="<?= (int) $item['id'] ?>">
      <div class="dialog-header"><h2 id="item-return-title"><?= bilingual('مرتجع من العميل', 'Customer return') ?></h2></div>
      <div class="dialog-body">
        <p class="muted-text small-text"><?= bilingual('يرد الفرع المبلغ الأصلي للعميل من صندوقه ويتحقق من القطعة، فتعود متاحة (أو للفحص).',
          'The branch refunds the original amount to the customer from its register and checks the item, which becomes available (or goes to inspection).') ?></p>
        <label class="form-label" for="item-return-reason"><?= bilingual('سبب الإرجاع (مطلوب)', 'Return reason (required)') ?></label>
        <textarea class="input" id="item-return-reason" name="reason" maxlength="500" rows="3" required></textarea>
      </div>
      <p class="field-error" data-return-error role="alert"></p>
      <div class="dialog-footer"><button type="button" class="button button-outline" id="item-return-cancel"><?= translated('common.cancel') ?></button>
        <button type="submit" class="button button-primary"><?= bilingual('اعتماد الإرجاع', 'Approve the return') ?></button></div>
    </form>
  </dialog>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php if ($account['role'] === 'branch' && account_can($account, 'register_inventory') && in_array($item['status'], ['available', 'archived'], true)): ?>
<section class="panel">
    <button type="button" class="button button-outline" id="item-archive-open"><?= $item['status'] === 'archived'
      ? bilingual('استعادة القطعة', 'Restore item') : bilingual('إزالة / أرشفة القطعة', 'Remove / Archive item') ?></button>
    <dialog class="dialog" id="item-archive-dialog" aria-labelledby="item-archive-title">
      <form class="employee-operation" data-operation="<?= $item['status'] === 'archived' ? 'item_restore' : 'item_archive' ?>">
        <div class="dialog-header"><h2 id="item-archive-title"><?= bilingual('تأكيد تغيير حالة القطعة', 'Confirm item state change') ?></h2></div>
        <div class="dialog-body"><p><?= $item['status'] === 'archived'
          ? bilingual('ستعود القطعة إلى المتاح في هذا الفرع. يُعاد التحقق من الصلاحيات والارتباطات على الخادم.', 'The item will become Available in this branch. The server rechecks permissions and dependencies.')
          : bilingual('لن تُحذف السجلات أو الصورة. تُخفى القطعة من المخزون النشط ولا يمكن بيعها أو تحويلها. القطع ذات الارتباطات المالية أو الطلبات المفتوحة لا يمكن أرشفتها.',
              'Records and the photo are retained. The item leaves active inventory and cannot be sold or transferred. Financial links or open requests prevent archiving.') ?></p></div>
        <div class="dialog-body"><label class="form-label" for="item-archive-reason"><?= bilingual('السبب (اختياري)', 'Reason (optional)') ?></label>
          <input class="input" id="item-archive-reason" name="reason" maxlength="300" autocomplete="off"></div>
        <input type="hidden" name="item_id" value="<?= (int) $item['id'] ?>">
        <p class="field-error" data-operation-error role="alert"></p>
        <div class="dialog-footer"><button type="button" class="button button-outline" id="item-archive-cancel"><?= translated('common.cancel') ?></button>
          <button type="submit" class="button button-primary"><?= bilingual('تأكيد', 'Confirm') ?></button></div>
      </form>
    </dialog>
</section>
<?php endif; ?>
<?php
render_app_end(array_merge(['/assets/js/item.js'], $account['role'] === 'branch' ? ['/assets/js/employee-workflows.js'] : []));
