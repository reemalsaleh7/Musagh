<?php
/*
 * Quick entry (FR10): enter the shared details of a batch once, create one row per item,
 * then type each item's weight, cost and anything that differs. Saved by FR11 rules.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/views/items_review_table.php';
require_once __DIR__ . '/../src/shop_settings.php';

$account = require_capability_page('register_inventory');
$settings = get_shop_settings((int) $account['shop_id']);
$branch = get_registration_branch($account);
$types = list_item_types((int) $account['shop_id']);

render_app_start($account, '/inventory.php', 'Quick entry');
render_page_header('إدخال سريع للقطع', 'Quick item entry',
    'أدخل التفاصيل المشتركة مرة واحدة، ثم وزن وتكلفة كل قطعة.', 'Enter the shared details once, then each item\'s weight and cost.',
    '<a class="button button-outline" href="/inventory.php">' . translated('common.back') . '</a>');
?>

<?php if ($branch === null): ?>
  <div class="panel">
    <?php render_empty_state('building-2', 'لا يوجد فرع نشط', 'No active branch',
        'أضف فرعًا نشطًا أولًا (أو اختره من أعلى الصفحة) لتسجيل القطع فيه.', 'Add an active branch first (or choose one at the top) to register items in it.'); ?>
  </div>
<?php else: ?>
  <div class="note branch-note">
    <?= icon('building-2') ?>
    <div><?= bilingual('ستُسجَّل القطع في: ', 'Items will be registered in: ') ?><strong><?= bilingual_field($branch, 'name') ?></strong></div>
  </div>

  <form class="panel shared-details" id="shared-details-form" novalidate>
    <?= bilingual('التفاصيل المشتركة', 'Shared details', 'h2', 'section-title') ?>
    <div class="form-grid form-grid-4">
      <div class="form-field">
        <label class="form-label" for="shared-type"><?= translated('item.type') ?></label>
        <select class="form-input" id="shared-type" name="type" data-type-select>
          <?php render_item_type_options($types, 'ring', true); ?>
        </select>
      </div>
      <div class="form-field">
        <label class="form-label" for="shared-karat"><?= translated('item.karat') ?></label>
        <select class="form-input" id="shared-karat" name="karat">
          <?php foreach (KARATS as $karat): ?>
            <option value="<?= $karat ?>" <?= $karat === 21 ? 'selected' : '' ?>><?= $karat ?>K</option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-field">
        <label class="form-label" for="shared-supplier"><?= translated('item.supplier') ?></label>
        <input class="form-input" id="shared-supplier" name="supplier" maxlength="200">
      </div>
      <div class="form-field">
        <label class="form-label" for="shared-count"><?= bilingual('عدد القطع', 'Number of items') ?></label>
        <input class="form-input" id="shared-count" name="count" type="number" min="1" max="50" value="5" dir="ltr">
      </div>
      <div class="form-field">
        <label class="form-label" for="shared-description_ar"><?= bilingual('الوصف (عربي)', 'Description (Arabic)') ?></label>
        <input class="form-input" id="shared-description_ar" name="description_ar" maxlength="200">
      </div>
      <div class="form-field">
        <label class="form-label" for="shared-description_en"><?= bilingual('الوصف (EN)', 'Description (English)') ?></label>
        <input class="form-input" id="shared-description_en" name="description_en" maxlength="200" dir="ltr">
      </div>
      <div class="form-field">
        <label class="form-label" for="shared-making_basis"><?= bilingual('المصنعية', 'Making charges') ?></label>
        <select class="form-input" id="shared-making_basis" name="making_basis">
          <option value="" data-ar="افتراضي المحل" data-en="Shop default"><?= tx('افتراضي المحل', 'Shop default') ?></option>
          <?php foreach (MAKING_BASES as $basis): ?>
            <?php $label = get_translations()['basis.' . $basis]; ?>
            <option value="<?= $basis ?>" data-ar="<?= escape_html($label[0]) ?>" data-en="<?= escape_html($label[1]) ?>"><?= escape_html(tx($label[0], $label[1])) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-field">
        <label class="form-label" for="shared-making_value"><?= bilingual('قيمة المصنعية', 'Making value') ?></label>
        <input class="form-input" id="shared-making_value" name="making_value" dir="ltr" inputmode="decimal"
               placeholder="<?= escape_html(format_making_value_for_input($settings['making_basis'], (int) $settings['making_value'])) ?>">
      </div>
      <div class="form-field">
        <label class="form-label" for="shared-fees_bhd"><?= bilingual('الرسوم (د.ب)', 'Fees (BHD)') ?></label>
        <input class="form-input" id="shared-fees_bhd" name="fees_bhd" dir="ltr" inputmode="decimal"
               placeholder="<?= escape_html(format_fils_as_bhd((int) $settings['fees_default_fils'])) ?>">
      </div>
    </div>
    <div class="form-actions">
      <button type="submit" class="button button-primary"><?= icon('plus') ?><?= bilingual('إنشاء الصفوف', 'Create rows') ?></button>
    </div>
  </form>

  <?php render_items_review_table($settings, $types); ?>
<?php endif; ?>
<?php
render_app_end($branch === null ? [] : ['/assets/js/item-types.js', '/assets/js/inventory-validation.js', '/assets/js/items-review.js', '/assets/js/inventory-new.js']);
