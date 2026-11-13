<?php
/*
 * HTML pieces for item types: the type name in both languages, the <option> list,
 * and the "Add type" dialog used by Quick entry, Import and the edit page.
 * The browser side is assets/js/item-types.js.
 */

require_once __DIR__ . '/components.php';
require_once __DIR__ . '/../item_types.php';

/** The value of the "+ Add type" choice in a type dropdown (never saved). */
const ADD_ITEM_TYPE_VALUE = '__add_type__';

/** The type's name in the page language, e.g. "خاتم" / "Ring". */
function item_type_label(array $types, string $key): string
{
    [$arabic, $english] = get_item_type_names($types, $key);
    return bilingual($arabic, $english);
}

/** <option> elements for every type, plus "+ Add type" at the end when $with_add_choice is true. */
function render_item_type_options(array $types, ?string $selected_key, bool $with_add_choice): void
{
    foreach ($types as $type) {
        $is_selected = $type['key'] === $selected_key ? ' selected' : '';
        echo '<option value="' . escape_html($type['key']) . '"' . $is_selected
            . ' data-ar="' . escape_html($type['name_ar']) . '" data-en="' . escape_html($type['name_en']) . '">'
            . escape_html(tx($type['name_ar'], $type['name_en'])) . '</option>';
    }
    if ($with_add_choice) {
        echo '<option value="' . ADD_ITEM_TYPE_VALUE . '" data-ar="+ إضافة نوع" data-en="+ Add type">'
            . escape_html(tx('+ إضافة نوع', '+ Add type')) . '</option>';
    }
}

/** The shop's types as JSON for item-types.js. */
function render_item_types_data(array $types): void
{
    echo '<script type="application/json" id="item-types-data">'
        . json_encode(array_values($types), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>';
}

/** The "Add type" dialog. Only printed on pages where the account may register inventory. */
function render_item_type_dialog(): void
{
    ?>
    <dialog class="dialog" id="item-type-dialog" aria-labelledby="item-type-dialog-title">
      <form id="item-type-form" novalidate>
        <div class="dialog-header">
          <?= bilingual('إضافة نوع قطعة', 'Add an item type', 'h2', 'dialog-title') ?>
          <button type="button" class="button button-ghost button-icon" data-action="close-dialog" data-ar-title="إغلاق" data-en-title="Close"><?= icon('x') ?></button>
        </div>
        <div class="dialog-body">
          <div class="form-grid">
            <?php render_form_field('name_ar', 'اسم النوع (عربي)', 'Type name (Arabic)', 'text', 'maxlength="' . MAX_ITEM_TYPE_NAME_LENGTH . '" required'); ?>
            <?php render_form_field('name_en', 'اسم النوع (EN)', 'Type name (English)', 'text', 'dir="ltr" maxlength="' . MAX_ITEM_TYPE_NAME_LENGTH . '" required'); ?>
          </div>
          <div class="note">
            <?= icon('info') ?>
            <?= bilingual('النوع الجديد يُحفظ للمحل ويظهر في كل فروعه: في الإدخال السريع والاستيراد والفلاتر وتفاصيل القطعة.',
                'The new type is saved for the shop and appears in all its branches: in Quick entry, Import, filters and item details.', 'div') ?>
          </div>
        </div>
        <div class="dialog-footer">
          <button type="button" class="button button-outline" data-action="close-dialog"><?= translated('common.cancel') ?></button>
          <button type="submit" class="button button-primary"><?= translated('common.save') ?></button>
        </div>
      </form>
    </dialog>
    <?php
}
