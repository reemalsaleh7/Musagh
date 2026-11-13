<?php
/*
 * Item details: photo, barcode, details, current price estimate and history (FR12, FR16, FR18).
 * The price estimate uses the latest REAL gold rate; with no fresh rate, no price is shown.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/views/item_type_views.php';
require_once __DIR__ . '/../src/inventory.php';
require_once __DIR__ . '/../src/shop_settings.php';
require_once __DIR__ . '/../src/gold_rates.php';
require_once __DIR__ . '/../src/barcode.php';

$account = require_capability_page('view_inventory');
$item_id = ctype_digit((string) ($_GET['id'] ?? '')) ? (int) $_GET['id'] : 0;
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

/** Price with the current rate and shop tax, or null when there is no fresh real rate. */
function estimate_item_price(array $item, ?array $rate, string $rate_status, array $settings): ?array
{
    if ($rate_status !== 'fresh') {
        return null;
    }
    $line = price_item_line([
        'weight_mg'    => (int) $item['weight_mg'],
        'making_basis' => $item['making_basis'],
        'making_value' => (int) $item['making_value'],
        'fees_fils'    => (int) $item['fees_fils'],
    ], karat_rate_from_24k((int) $rate['price_per_unit_fils'], (int) $item['karat']));
    return price_quote([$line], 0, get_tax_rule($settings))['totals'];
}

function describe_making(array $item): string
{
    $value = (int) $item['making_value'];
    if ($item['making_basis'] === 'percent_gold') {
        return format_bp_as_percent($value) . '% ' . tx('من قيمة الذهب', 'of gold value');
    }
    $unit = $item['making_basis'] === 'per_gram' ? tx('د.ب / غ', 'BHD / g') : tx('د.ب للقطعة', 'BHD per item');
    return format_fils_as_bhd($value) . ' ' . $unit;
}

$estimate = estimate_item_price($item, $rate, $rate_status, $settings);
$history = get_item_history($item);
$can_edit_photo = account_can($account, 'register_inventory');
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
        <label class="button button-outline button-small file-button">
          <?= icon('plus') ?><?= bilingual($item['photo_path'] ? 'تغيير الصورة' : 'إضافة صورة', $item['photo_path'] ? 'Change photo' : 'Add photo') ?>
          <input type="file" name="photo" accept="image/jpeg,image/png,image/webp" class="visually-hidden" id="photo-input">
        </label>
        <p class="muted-text small-text"><?= bilingual('JPEG أو PNG أو WebP، حتى 3 ميغابايت.', 'JPEG, PNG or WebP, up to 3 MB.') ?></p>
      </form>
    <?php endif; ?>
    <div class="item-barcode"><?= render_code128_svg($item['code'], 50) ?><div class="code-text"><?= escape_html($item['code']) ?></div></div>
  </section>

  <section class="panel details-panel">
    <div class="item-title-row">
      <?= bilingual_field($item, 'description', 'h2', 'section-title') ?>
      <?= status_badge('status', $item['status']) ?>
    </div>
    <dl class="details-list">
      <div><dt><?= translated('item.type') ?></dt><dd><?= item_type_label($types, $item['item_type']) ?></dd></div>
      <div><dt><?= translated('item.karat') ?></dt><dd class="num"><?= (int) $item['karat'] ?>K</dd></div>
      <div><dt><?= translated('item.weight') ?></dt><dd class="num ltr"><?= format_mg_as_grams((int) $item['weight_mg']) ?> <?= tx('غ', 'g') ?></dd></div>
      <div><dt><?= translated('item.making') ?></dt><dd class="ltr-numbers"><?= escape_html(describe_making($item)) ?></dd></div>
      <div><dt><?= translated('item.fees') ?></dt><dd class="num ltr"><?= format_fils_as_bhd((int) $item['fees_fils']) ?> <?= tx('د.ب', 'BHD') ?></dd></div>
      <?php if (account_can($account, 'view_cost')): ?>
        <div><dt><?= bilingual('تكلفة شراء القطعة', 'Purchase cost per item') ?></dt><dd class="num ltr"><?= format_fils_as_bhd((int) $item['cost_fils']) ?> <?= tx('د.ب', 'BHD') ?></dd></div>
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
        <div><dt><?= translated('price.gold') ?> (<?= (int) $item['karat'] ?>K)</dt><dd class="num ltr"><?= format_fils_as_bhd($estimate['gold_fils']) ?></dd></div>
        <div><dt><?= translated('price.making') ?></dt><dd class="num ltr"><?= format_fils_as_bhd($estimate['making_fils']) ?></dd></div>
        <div><dt><?= translated('price.fees') ?></dt><dd class="num ltr"><?= format_fils_as_bhd($estimate['fees_fils']) ?></dd></div>
        <div><dt><?= translated('price.vat') ?></dt><dd class="num ltr"><?= format_fils_as_bhd($estimate['vat_fils']) ?></dd></div>
        <div class="price-total"><dt><?= translated('price.total') ?></dt><dd class="num ltr"><?= format_fils_as_bhd($estimate['total_fils']) ?> <?= tx('د.ب', 'BHD') ?></dd></div>
      </dl>
      <p class="muted-text small-text">
        <?= bilingual('سعر 24K: ', '24K rate: ') ?><span class="num ltr"><?= format_fils_as_bhd((int) $rate['price_per_unit_fils']) ?></span>
        <?= tx('د.ب/غ', 'BHD/g') ?> · <?= translated('rate.source') ?>: <?= escape_html($rate['source']) ?>
        · <?= bilingual('آخر تحديث: ', 'Last update: ') ?><span class="num ltr"><?= escape_html(date('Y-m-d H:i', strtotime($rate['provider_updated_at'] ?? $rate['fetched_at']))) ?></span>
      </p>
      <?= bilingual('للعلم فقط: السعر النهائي يُحسب عند البيع بأحدث سعر وأي خصم معتمد.', 'For information: the final price is calculated at sale time with the latest rate and any approved discount.', 'p', 'muted-text small-text') ?>
    <?php endif; ?>
  </section>

  <section class="panel history-panel">
    <?= bilingual('سجل القطعة', 'Item history', 'h2', 'section-title') ?>
    <ul class="history-list">
      <?php foreach ($history as $entry): ?>
        <li>
          <span class="num ltr small-text muted-text"><?= escape_html(date('Y-m-d H:i', strtotime($entry['created_at']))) ?></span>
          <span><?= escape_html(describe_item_action($entry['action'])) ?></span>
          <span class="muted-text small-text"><?= bilingual_field($entry, 'display_name') ?></span>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>
</div>
<?php
render_app_end($can_edit_photo ? ['/assets/js/item.js'] : []);

/** Human words for activity log actions shown in the item history. */
function describe_item_action(string $action): string
{
    $labels = [
        'item_registered'    => ['تم تسجيل القطعة', 'Item registered'],
        'item_photo_changed' => ['تم تحديث الصورة', 'Photo updated'],
        'item_edited'        => ['تم تعديل بيانات القطعة', 'Item details edited'],
    ];
    $label = $labels[$action] ?? [$action, $action];
    return tx($label[0], $label[1]);
}
