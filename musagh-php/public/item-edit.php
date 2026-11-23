<?php
/*
 * Edit a saved item (FR12). The form is filled with the item's current values.
 * The item code (barcode), branch and status cannot be changed here.
 * Only "available" items can be edited, so sales and invoices are never rewritten.
 * Saving is checked again on the server by api/inventory/update-item.php, which also logs every change.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/views/item_type_views.php';
require_once __DIR__ . '/../src/inventory.php';

$account = require_capability_page('register_inventory');
$item_id = inventory_read_id($_GET['id'] ?? null) ?? 0;
$item = $item_id > 0 ? find_item_for_account($account, $item_id) : null;

if ($item === null || !item_can_be_edited($item)) {
    http_response_code($item === null ? 404 : 409);
    render_app_start($account, '/inventory.php', 'Edit item');
    echo '<div class="panel">';
    if ($item === null) {
        render_empty_state('package', 'القطعة غير موجودة', 'Item not found', 'قد تكون في فرع آخر أو غير موجودة.', 'It may be in another branch or not exist.');
    } else {
        render_empty_state('package', 'لا يمكن تعديل هذه القطعة', 'This item cannot be edited',
            'يمكن تعديل القطع المتوفرة فقط. القطع المباعة تبقى كما هي في الفواتير.', 'Only available items can be edited. Sold items stay as they are on invoices.');
    }
    echo '</div>';
    render_app_end();
    exit;
}

$can_change_cost = account_can($account, 'view_cost');
$types = list_item_types((int) $account['shop_id']);
$values = item_to_form_values($item);

/** A labelled text input filled with the item's current value. */
function render_item_input(string $name, string $label_ar, string $label_en, string $value, bool $is_number = false): void
{
    ?>
    <div class="form-field">
      <label class="form-label" for="edit-<?= $name ?>"><?= bilingual($label_ar, $label_en) ?></label>
      <input class="form-input" id="edit-<?= $name ?>" name="<?= $name ?>" value="<?= escape_html($value) ?>"
             <?= $is_number ? 'dir="ltr" inputmode="decimal"' : 'maxlength="200"' ?>>
      <p class="field-error" role="alert"></p>
    </div>
    <?php
}

render_app_start($account, '/inventory.php', 'Edit ' . $item['code']);
render_page_header('تعديل القطعة ' . $item['code'], 'Edit item ' . $item['code'],
    'صحّح بيانات القطعة. الرمز والباركود لا يتغيران.', 'Correct the item details. The code and barcode do not change.',
    '<a class="button button-outline" href="/item.php?id=' . (int) $item['id'] . '">' . translated('common.back') . '</a>');
?>

<form class="panel" id="item-edit-form" data-item-id="<?= (int) $item['id'] ?>" novalidate>
  <dl class="details-list edit-fixed-details">
    <div><dt><?= translated('item.code') ?></dt><dd class="code-text"><?= escape_html($item['code']) ?></dd></div>
    <div><dt><?= translated('common.branch') ?></dt><dd><?= bilingual_field($item, 'branch_name') ?></dd></div>
    <div><dt><?= translated('common.status') ?></dt><dd><?= status_badge('status', $item['status']) ?></dd></div>
  </dl>

  <div class="form-grid form-grid-3">
    <div class="form-field">
      <label class="form-label" for="edit-type"><?= translated('item.type') ?></label>
      <select class="form-input" id="edit-type" name="type" data-type-select>
        <?php render_item_type_options($types, $values['type'], true); ?>
      </select>
      <p class="field-error" role="alert"></p>
    </div>
    <div class="form-field">
      <label class="form-label" for="edit-karat"><?= translated('item.karat') ?></label>
      <select class="form-input" id="edit-karat" name="karat">
        <?php foreach (KARATS as $karat): ?>
          <option value="<?= $karat ?>" <?= (string) $karat === $values['karat'] ? 'selected' : '' ?>><?= $karat ?>K</option>
        <?php endforeach; ?>
      </select>
      <p class="field-error" role="alert"></p>
    </div>
    <?php render_item_input('weight_g', 'الوزن (غ)', 'Weight (g)', $values['weight_g'], true); ?>

    <?php if ($can_change_cost): ?>
      <?php render_item_input('cost_bhd', 'تكلفة شراء القطعة (د.ب)', 'Purchase cost per item (BHD)', $values['cost_bhd'], true); ?>
    <?php endif; ?>
    <?php render_item_input('description_ar', 'الوصف (عربي)', 'Description (Arabic)', $values['description_ar']); ?>
    <?php render_item_input('description_en', 'الوصف (EN)', 'Description (English)', $values['description_en']); ?>
    <?php render_item_input('supplier', 'المورد', 'Supplier', $values['supplier']); ?>

    <div class="form-field">
      <label class="form-label" for="edit-making_basis"><?= bilingual('المصنعية', 'Making charges') ?></label>
      <select class="form-input" id="edit-making_basis" name="making_basis">
        <?php foreach (MAKING_BASES as $basis): ?>
          <?php $label = get_translations()['basis.' . $basis]; ?>
          <option value="<?= $basis ?>" <?= $basis === $values['making_basis'] ? 'selected' : '' ?>
                  data-ar="<?= escape_html($label[0]) ?>" data-en="<?= escape_html($label[1]) ?>"><?= escape_html(tx($label[0], $label[1])) ?></option>
        <?php endforeach; ?>
      </select>
      <p class="field-error" role="alert"></p>
    </div>
    <?php render_item_input('making_value', 'قيمة المصنعية', 'Making value', $values['making_value'], true); ?>
    <?php render_item_input('fees_bhd', 'الرسوم (د.ب)', 'Fees (BHD)', $values['fees_bhd'], true); ?>
  </div>

  <div class="note">
    <?= icon('info') ?>
    <div>
      <?php if ($can_change_cost): ?>
        <?= bilingual('تكلفة شراء القطعة هي ما دُفع للمورد (سجل تاريخي)، وليست سعر البيع. سعر البيع يُحسب عند البيع من سعر الذهب الحالي.',
            'The purchase cost is what was paid to the supplier (a historical record), not the selling price. The selling price is calculated at sale time from the live gold rate.') ?>
      <?php else: ?>
        <?= bilingual('تكلفة الشراء لا تظهر لحساب الفرع ولا تتغير من هنا؛ يعدّلها المدير فقط.',
            'The purchase cost is not shown to branch accounts and does not change here; only the manager can change it.') ?>
      <?php endif; ?>
      <?= bilingual(' كل تعديل يُسجَّل في سجل النشاط.', ' Every change is recorded in the activity log.') ?>
    </div>
  </div>

  <div class="form-actions">
    <a class="button button-outline" href="/item.php?id=<?= (int) $item['id'] ?>"><?= translated('common.cancel') ?></a>
    <button type="submit" class="button button-primary"><?= translated('common.save') ?></button>
  </div>
</form>

<?php
render_item_types_data($types);
render_item_type_dialog();
render_app_end(['/assets/js/item-types.js', '/assets/js/inventory-validation.js', '/assets/js/item-edit.js']);
