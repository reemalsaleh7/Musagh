<?php
/*
 * Platform administrator: registered shops and "Register shop" (FR02, FR03, FR04).
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/shops.php';

$account = require_capability_page('admin');
$shops = list_shops_for_admin();

/** The shop's current values for the Edit dialog and the confirmation dialogs, as JSON in a data attribute. */
function shop_form_values(array $shop): string
{
    $values = [
        'shop_id'    => (int) $shop['id'],
        'name_ar'    => $shop['name_ar'],
        'name_en'    => $shop['name_en'],
        'cr_number'  => $shop['cr_number'],
        'phone'      => $shop['phone'],
        'address_ar' => $shop['address_ar'],
        'address_en' => $shop['address_en'],
        'shop_email' => $shop['email'],
    ];
    return escape_html(json_encode($values, JSON_UNESCAPED_UNICODE));
}

/** A labelled input for the Edit dialog (ids start with "edit-" so they differ from the Register dialog). */
function render_edit_shop_field(string $name, string $label_ar, string $label_en, string $type, string $extra_attributes = ''): void
{
    ?>
    <div class="form-field">
      <label class="form-label" for="edit-<?= $name ?>"><?= bilingual($label_ar, $label_en) ?></label>
      <input class="form-input" id="edit-<?= $name ?>" name="<?= $name ?>" type="<?= $type ?>" <?= $extra_attributes ?>>
      <p class="field-error" role="alert"></p>
    </div>
    <?php
}

render_app_start($account, '/admin-shops.php', 'Shops');
render_page_header('المحلات', 'Shops',
    'سجّل محلًا بعد التحقق من بياناته وبيانات مديره، وحدد اشتراكه.',
    'Register a shop after checking its details and its manager, and set its subscription.',
    '<button type="button" class="button button-primary" data-action="open-register-shop">' . icon('plus') . bilingual('تسجيل محل', 'Register shop') . '</button>');
?>

<?php if ($shops === []): ?>
  <div class="panel">
    <?php render_empty_state('store', 'لا توجد محلات مسجلة بعد', 'No shops registered yet',
        'اضغط "تسجيل محل" لإضافة أول محل ودعوة مديره.', 'Press "Register shop" to add the first shop and invite its manager.'); ?>
  </div>
<?php else: ?>
  <div class="panel table-wrapper">
    <table class="data-table">
      <thead>
        <tr>
          <th><?= translated('nav.shops') ?></th>
          <th><?= bilingual('السجل التجاري', 'CR number') ?></th>
          <th><?= translated('common.status') ?></th>
          <th><?= bilingual('الباقة', 'Plan') ?></th>
          <th><?= bilingual('مدة الاشتراك', 'Subscription') ?></th>
          <th><?= translated('role.manager') ?></th>
          <th><?= bilingual('الفروع', 'Branches') ?></th>
          <th><?= translated('common.actions') ?></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($shops as $shop): ?>
          <tr>
            <td><?= bilingual_field($shop, 'name', 'span', 'strong-text') ?></td>
            <td><span class="ltr num"><?= escape_html($shop['cr_number']) ?></span></td>
            <td>
              <?= status_badge('shop', $shop['status']) ?>
              <?php if ($shop['status_reason'] !== '' && in_array($shop['status'], ['suspended', 'cancelled'], true)): ?>
                <div class="muted-text small-text status-reason"><?= escape_html($shop['status_reason']) ?></div>
              <?php endif; ?>
            </td>
            <td><?= $shop['plan'] ? translated('plan.' . $shop['plan']) : '—' ?></td>
            <td class="nowrap"><span class="ltr"><?= format_date($shop['start_date']) ?> → <?= format_date($shop['end_date']) ?></span></td>
            <td>
              <div><?= bilingual_field($shop, 'manager_name') ?></div>
              <div class="ltr muted-text small-text"><?= escape_html($shop['manager_email']) ?></div>
              <?= $shop['manager_status'] ? status_badge('acc', $shop['manager_status']) : '' ?>
            </td>
            <td class="num"><?= (int) $shop['branch_count'] ?></td>
            <td>
              <div class="row-actions">
                <?php if ($shop['status'] === 'pending_activation' && $shop['manager_status'] === 'invited'): ?>
                  <button type="button" class="button button-outline button-small" data-action="resend-activation" data-account-id="<?= (int) $shop['manager_id'] ?>">
                    <?= icon('mail') ?><?= bilingual('إعادة إرسال التفعيل', 'Resend activation') ?>
                  </button>
                <?php endif; ?>
                <?php if ($shop['status'] !== 'cancelled'): ?>
                  <button type="button" class="button button-outline button-small" data-action="edit-shop" data-shop="<?= shop_form_values($shop) ?>">
                    <?= icon('pencil') ?><?= translated('common.edit') ?>
                  </button>
                <?php endif; ?>
                <?php if ($shop['status'] === 'active'): ?>
                  <button type="button" class="button button-outline button-small danger-text" data-action="change-shop-status" data-status-action="suspend" data-shop="<?= shop_form_values($shop) ?>">
                    <?= bilingual('إيقاف المحل', 'Suspend') ?>
                  </button>
                <?php elseif ($shop['status'] === 'suspended'): ?>
                  <button type="button" class="button button-outline button-small" data-action="change-shop-status" data-status-action="reactivate" data-shop="<?= shop_form_values($shop) ?>">
                    <?= bilingual('إعادة التفعيل', 'Reactivate') ?>
                  </button>
                <?php elseif ($shop['status'] === 'pending_activation'): ?>
                  <button type="button" class="button button-outline button-small danger-text" data-action="change-shop-status" data-status-action="cancel_registration" data-shop="<?= shop_form_values($shop) ?>">
                    <?= bilingual('إلغاء التسجيل', 'Cancel Registration') ?>
                  </button>
                <?php else: ?>
                  <span class="muted-text">—</span>
                <?php endif; ?>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>

<!-- Register shop dialog -->
<dialog class="dialog dialog-wide" id="register-shop-dialog" aria-labelledby="register-shop-title">
  <form id="register-shop-form" novalidate>
    <div class="dialog-header">
      <?= bilingual('تسجيل محل جديد', 'Register a new shop', 'h2', 'dialog-title') ?>
      <button type="button" class="button button-ghost button-icon" data-action="close-dialog" data-ar-title="إغلاق" data-en-title="Close"><?= icon('x') ?></button>
    </div>

    <div class="dialog-body">
      <?= bilingual('بيانات المحل', 'Shop details', 'h3', 'form-section-title') ?>
      <div class="form-grid">
        <?php render_form_field('name_ar', 'اسم المحل (عربي)', 'Shop name (Arabic)', 'text', 'maxlength="120" autofocus'); ?>
        <?php render_form_field('name_en', 'اسم المحل (EN)', 'Shop name (English)', 'text', 'dir="ltr" maxlength="120"'); ?>
        <?php render_form_field('cr_number', 'رقم السجل التجاري', 'Commercial registration no.', 'text', 'dir="ltr" maxlength="30" required'); ?>
        <?php render_form_field('phone', 'هاتف المحل', 'Shop phone', 'tel', 'dir="ltr" maxlength="20" required'); ?>
        <?php render_form_field('address_ar', 'العنوان (عربي)', 'Address (Arabic)', 'text', 'maxlength="250"'); ?>
        <?php render_form_field('address_en', 'العنوان (EN)', 'Address (English)', 'text', 'dir="ltr" maxlength="250"'); ?>
        <?php render_form_field('shop_email', 'بريد المحل (اختياري)', 'Shop email (optional)', 'email', 'dir="ltr" maxlength="254"'); ?>
      </div>

      <?= bilingual('الاشتراك', 'Subscription', 'h3', 'form-section-title') ?>
      <div class="form-grid form-grid-3">
        <div class="form-field">
          <label class="form-label" for="field-plan"><?= bilingual('الباقة', 'Plan') ?></label>
          <select class="form-input" id="field-plan" name="plan">
            <?php foreach (SUBSCRIPTION_PLANS as $plan): ?>
              <?php $label = get_translations()['plan.' . $plan]; ?>
              <option value="<?= $plan ?>" data-ar="<?= escape_html($label[0]) ?>" data-en="<?= escape_html($label[1]) ?>"><?= escape_html(tx($label[0], $label[1])) ?></option>
            <?php endforeach; ?>
          </select>
          <p class="field-error" role="alert"></p>
        </div>
        <?php render_form_field('start_date', 'تاريخ البدء', 'Start date', 'date', 'required'); ?>
        <?php render_form_field('end_date', 'تاريخ الانتهاء', 'End date', 'date', 'required'); ?>
      </div>

      <?= bilingual('مدير المحل', 'Shop manager', 'h3', 'form-section-title') ?>
      <div class="form-grid">
        <?php render_form_field('manager_name_ar', 'اسم المدير (عربي)', 'Manager name (Arabic)', 'text', 'maxlength="120"'); ?>
        <?php render_form_field('manager_name_en', 'اسم المدير (EN)', 'Manager name (English)', 'text', 'dir="ltr" maxlength="120"'); ?>
        <?php render_form_field('manager_email', 'بريد المدير', 'Manager email', 'email', 'dir="ltr" maxlength="254" required'); ?>
        <?php render_form_field('manager_phone', 'هاتف المدير (اختياري)', 'Manager phone (optional)', 'tel', 'dir="ltr" maxlength="20"'); ?>
      </div>

      <div class="note">
        <?= icon('info') ?>
        <?= bilingual('سيستلم المدير بريدًا برابط تفعيل لمرة واحدة (صالح 72 ساعة) لإنشاء كلمة المرور. يصبح المحل نشطًا بعد التفعيل.',
            'The manager receives an email with a one-time activation link (valid 72 hours) to create a password. The shop becomes active after activation.', 'div') ?>
      </div>
    </div>

    <div class="dialog-footer">
      <button type="button" class="button button-outline" data-action="close-dialog"><?= translated('common.cancel') ?></button>
      <button type="submit" class="button button-primary"><?= bilingual('تسجيل المحل وإرسال الدعوة', 'Register and send invite') ?></button>
    </div>
  </form>
</dialog>

<!-- Edit shop dialog (filled with the shop's current values by admin-shops.js) -->
<dialog class="dialog dialog-wide" id="edit-shop-dialog" aria-labelledby="edit-shop-title">
  <form id="edit-shop-form" novalidate>
    <input type="hidden" name="shop_id">
    <div class="dialog-header">
      <?= bilingual('تعديل بيانات المحل', 'Edit shop details', 'h2', 'dialog-title') ?>
      <button type="button" class="button button-ghost button-icon" data-action="close-dialog" data-ar-title="إغلاق" data-en-title="Close"><?= icon('x') ?></button>
    </div>
    <div class="dialog-body">
      <div class="form-grid">
        <?php render_edit_shop_field('name_ar', 'اسم المحل (عربي)', 'Shop name (Arabic)', 'text', 'maxlength="120"'); ?>
        <?php render_edit_shop_field('name_en', 'اسم المحل (EN)', 'Shop name (English)', 'text', 'dir="ltr" maxlength="120"'); ?>
        <?php render_edit_shop_field('cr_number', 'رقم السجل التجاري', 'Commercial registration no.', 'text', 'dir="ltr" maxlength="30" required'); ?>
        <?php render_edit_shop_field('phone', 'هاتف المحل', 'Shop phone', 'tel', 'dir="ltr" maxlength="20" required'); ?>
        <?php render_edit_shop_field('address_ar', 'العنوان (عربي)', 'Address (Arabic)', 'text', 'maxlength="250"'); ?>
        <?php render_edit_shop_field('address_en', 'العنوان (EN)', 'Address (English)', 'text', 'dir="ltr" maxlength="250"'); ?>
        <?php render_edit_shop_field('shop_email', 'بريد المحل (اختياري)', 'Shop email (optional)', 'email', 'dir="ltr" maxlength="254"'); ?>
      </div>
      <div class="note">
        <?= icon('info') ?>
        <?= bilingual('كل تعديل يُسجَّل في سجل النشاط مع القيم القديمة والجديدة.', 'Every change is recorded in the activity log with the old and new values.', 'div') ?>
      </div>
    </div>
    <div class="dialog-footer">
      <button type="button" class="button button-outline" data-action="close-dialog"><?= translated('common.cancel') ?></button>
      <button type="submit" class="button button-primary"><?= translated('common.save') ?></button>
    </div>
  </form>
</dialog>

<!-- Confirmation for Suspend / Reactivate / Cancel Registration (texts are set by admin-shops.js) -->
<dialog class="dialog" id="shop-status-dialog" aria-labelledby="shop-status-title">
  <form id="shop-status-form" novalidate>
    <input type="hidden" name="shop_id">
    <input type="hidden" name="action">
    <div class="dialog-header">
      <h2 class="dialog-title" id="shop-status-title"></h2>
      <button type="button" class="button button-ghost button-icon" data-action="close-dialog" data-ar-title="إغلاق" data-en-title="Close"><?= icon('x') ?></button>
    </div>
    <div class="dialog-body">
      <p class="strong-text"><span id="shop-status-shop-name"></span> · <bdi class="isolate-ltr" id="shop-status-shop-cr"></bdi></p>
      <div class="note">
        <?= icon('info') ?>
        <div id="shop-status-message"></div>
      </div>
      <div class="form-field" id="shop-status-reason-field">
        <label class="form-label" for="shop-status-reason" id="shop-status-reason-label"></label>
        <textarea class="form-input form-textarea" id="shop-status-reason" name="reason" rows="3" maxlength="250"></textarea>
        <p class="field-error" role="alert"></p>
      </div>
    </div>
    <div class="dialog-footer">
      <button type="button" class="button button-outline" data-action="close-dialog"><?= bilingual('تراجع', 'Go back') ?></button>
      <button type="submit" class="button" id="shop-status-confirm"></button>
    </div>
  </form>
</dialog>

<?php require __DIR__ . '/../src/views/activation_link_dialog.php'; ?>

<?php
render_app_end(['/assets/js/admin-shops.js']);
