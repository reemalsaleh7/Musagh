<?php
/*
 * The editable "review before saving" table shared by Quick entry and Import (FR09-FR11).
 * Rows are added and checked by assets/js/items-review.js; type dropdowns use assets/js/item-types.js.
 */

require_once __DIR__ . '/components.php';
require_once __DIR__ . '/../inventory.php';
require_once __DIR__ . '/item_type_views.php';

/** $types: the shop's item types (list_item_types). */
function render_items_review_table(array $settings, array $types): void
{
    $translations = get_translations();
    $basis_options = [];
    foreach (MAKING_BASES as $basis) {
        $basis_options[$basis] = $translations['basis.' . $basis];
    }
    $config = [
        'karats'         => KARATS,
        'bases'          => $basis_options,
        'default_basis'  => $settings['making_basis'],
        'max_rows'       => MAX_ITEMS_PER_BATCH,
    ];
    ?>
    <section class="panel review-panel" id="items-review" data-config="<?= escape_html(json_encode($config, JSON_UNESCAPED_UNICODE)) ?>">
      <div class="section-title-row">
        <div>
          <?= bilingual('مراجعة القطع قبل الحفظ', 'Review items before saving', 'h2', 'section-title') ?>
          <?= bilingual('الحقول الفارغة للمصنعية والرسوم تأخذ إعدادات المحل الافتراضية. الأخطاء تظهر باللون الأحمر.',
              'Empty making and fees fields use the shop defaults. Errors are highlighted in red.', 'p', 'muted-text small-text') ?>
          <?= bilingual('تكلفة شراء القطعة: المبلغ الذي دُفع للمورد مقابل هذه القطعة (للسجل وحساب الربح). ليست سعر البيع؛ سعر البيع يُحسب عند البيع من سعر الذهب الحالي.',
              'Purchase cost per item: the amount paid to the supplier for this piece (kept for records and profit). It is not the selling price; the selling price is calculated at sale time from the live gold rate.', 'p', 'muted-text small-text') ?>
        </div>
        <span class="badge badge-neutral" id="review-row-count"></span>
      </div>

      <div class="table-wrapper review-table-wrapper">
        <table class="data-table review-table">
          <thead>
            <tr>
              <th>#</th>
              <th><?= translated('item.type') ?> *</th>
              <th><?= translated('item.karat') ?> *</th>
              <th><?= bilingual('الوزن (غ)', 'Weight (g)') ?> *</th>
              <th><?= bilingual('تكلفة شراء القطعة (د.ب)', 'Purchase cost per item (BHD)') ?> *</th>
              <th><?= bilingual('الوصف (عربي)', 'Description (AR)') ?></th>
              <th><?= bilingual('الوصف (EN)', 'Description (EN)') ?></th>
              <th><?= translated('item.supplier') ?></th>
              <th><?= bilingual('المصنعية', 'Making') ?></th>
              <th><?= bilingual('قيمة المصنعية', 'Making value') ?></th>
              <th><?= bilingual('الرسوم (د.ب)', 'Fees (BHD)') ?></th>
              <th><span class="visually-hidden"><?= translated('common.remove') ?></span></th>
            </tr>
          </thead>
          <tbody id="review-rows"></tbody>
        </table>
      </div>

      <div class="review-empty muted-text small-text" id="review-empty"><?= bilingual('لا توجد قطع بعد.', 'No items yet.') ?></div>

      <div class="note" id="review-message" hidden>
        <?= icon('info') ?>
        <div id="review-message-text"></div>
      </div>

      <div class="form-actions">
        <button type="button" class="button button-outline" id="review-add-row"><?= icon('plus') ?><?= bilingual('إضافة صف', 'Add row') ?></button>
        <button type="button" class="button button-outline" id="review-check"><?= icon('check') ?><?= bilingual('تحقق من البيانات', 'Check data') ?></button>
        <button type="button" class="button button-primary" id="review-save"><?= bilingual('حفظ القطع وإنشاء الباركود', 'Save items and create barcodes') ?></button>
      </div>
    </section>
    <?php
    render_item_types_data($types);
    render_item_type_dialog();
}
