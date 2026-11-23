<?php
/*
 * Barcode labels (FR12): preview and print the labels of the chosen items together.
 * Each label has the shop name, the item code as a Code 128 barcode, the karat and the weight.
 *   /labels.php?ids=12,13,14          (&new=1 right after saving a batch)
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/inventory.php';
require_once __DIR__ . '/../src/barcode.php';

$account = require_capability_page('view_inventory');
$raw_ids = $_GET['ids'] ?? '';
$valid_ids = is_string($raw_ids) && ($raw_ids === '' || preg_match('/^[0-9]{1,18}(,[0-9]{1,18}){0,199}$/D', $raw_ids));
if (!$valid_ids) http_response_code(400);
$requested_ids = $valid_ids && $raw_ids !== '' ? array_filter(explode(',', $raw_ids), fn ($id) => inventory_read_id($id) !== null) : [];
$items = find_items_for_account($account, $requested_ids);   // Items of other branches are silently left out
$shop = get_account_shop($account);
$just_saved = ($_GET['new'] ?? '') === '1';

render_app_start($account, '/inventory.php', 'Labels');
render_page_header('ملصقات الباركود', 'Barcode labels',
    'راجع الملصقات ثم اطبعها معًا.', 'Review the labels, then print them together.',
    '<a class="button button-outline" href="/inventory.php">' . translated('nav.inventory') . '</a>'
    . ($items === [] ? '' : '<button type="button" class="button button-primary" onclick="window.print()">' . icon('scan-barcode') . translated('common.print') . '</button>'));
?>

<?php if (!$valid_ids): ?><p class="panel"><?= bilingual('قائمة رموز القطع غير صحيحة أو تتجاوز 200 قطعة.', 'Invalid item identifier list, or more than 200 items requested.') ?></p><?php endif; ?>

<?php if ($just_saved && $items !== []): ?>
  <div class="note success-note no-print">
    <?= icon('circle-check') ?>
    <div><?= bilingual('تم حفظ ' . count($items) . ' قطعة بحالة "متاح" ولكل منها رمز وباركود خاص.',
        count($items) . ' items were saved as "Available", each with its own code and barcode.') ?></div>
  </div>
<?php endif; ?>

<?php if ($items === []): ?>
  <div class="panel">
    <?php render_empty_state('scan-barcode', 'لم يتم اختيار قطع', 'No items selected',
        'اختر القطع من صفحة المخزون ثم اضغط "طباعة الملصقات".', 'Select items on the Inventory page, then press "Print labels".'); ?>
  </div>
<?php else: ?>
  <div class="label-sheet">
    <?php foreach ($items as $item): ?>
      <div class="item-label">
        <div class="item-label-shop"><?= $shop === null ? '' : bilingual_field($shop, 'name') ?></div>
        <?= render_code128_svg($item['code'], 40) ?>
        <div class="item-label-code"><?= escape_html($item['code']) ?></div>
        <div class="item-label-details num">
          <?= (int) $item['karat'] ?>K · <span class="ltr"><?= format_mg_as_grams((int) $item['weight_mg']) ?> g</span>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
<?php
render_app_end();
