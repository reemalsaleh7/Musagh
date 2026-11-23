<?php
/*
 * Import items from an Excel (.xlsx) or CSV file (FR09). The file is read and checked,
 * the rows appear in the review table, and nothing is saved until the employee presses Save.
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

render_app_start($account, '/inventory.php', 'Import items');
render_page_header('استيراد القطع من ملف', 'Import items from a file',
    'ارفع ملف Excel أو CSV، وراجع القطع وصحّح الأخطاء قبل الحفظ.', 'Upload an Excel or CSV file, then review the items and fix errors before saving.',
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

  <form class="panel import-form" id="import-form" novalidate>
    <?= bilingual('1. اختر الملف', '1. Choose the file', 'h2', 'section-title') ?>
    <p class="muted-text small-text">
      <?= bilingual('الصيغ المقبولة: ‎.xlsx‎ أو ‎.csv‎ (UTF-8)، حتى 2 ميغابايت و200 قطعة. الصف الأول أسماء الأعمدة.',
          'Accepted: .xlsx or .csv (UTF-8), up to 2 MB and 200 items. The first row holds the column names.') ?>
      <a href="/assets/templates/items-template.csv" download><?= bilingual('تنزيل نموذج CSV', 'Download CSV template') ?></a>
    </p>
    <div class="import-row">
      <input class="form-input" type="file" id="import-file" name="file" accept=".xlsx,.csv" required>
      <button type="submit" class="button button-primary"><?= bilingual('قراءة الملف', 'Read file') ?></button>
    </div>
    <details class="import-help">
      <summary><?= bilingual('الأعمدة المقبولة', 'Accepted columns') ?></summary>
      <p class="small-text ltr">type, karat, weight_g, cost_bhd, description_ar, description_en, supplier, making_basis, making_value, fees_bhd</p>
      <p class="small-text">
        <?= bilingual('أو بالعربية: النوع، العيار، الوزن، تكلفة الشراء، الوصف (عربي)، الوصف (EN)، المورد، طريقة المصنعية، قيمة المصنعية، الرسوم.',
            'Or in Arabic: النوع، العيار، الوزن، تكلفة الشراء، الوصف (عربي)، الوصف (EN)، المورد، طريقة المصنعية، قيمة المصنعية، الرسوم.') ?>
      </p>
      <p class="small-text">
        <?= bilingual('النوع يُكتب بالعربية أو الإنجليزية، مثل: ', 'Type can be written in Arabic or English, for example: ') ?>
        <?= escape_html(implode('، ', array_map(fn ($type) => $type['name_ar'] . ' / ' . $type['name_en'], $types))) ?>
      </p>
    </details>
  </form>

  <?php render_items_review_table($settings, $types); ?>
<?php endif; ?>
<?php
render_app_end($branch === null ? [] : ['/assets/js/item-types.js', '/assets/js/inventory-validation.js', '/assets/js/items-review.js', '/assets/js/inventory-import.js']);
