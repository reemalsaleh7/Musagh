<?php
/*
 * Inventory side panel for ONE item (loaded by assets/js/drawer.js; the panel is a quick look, the journey page has the
 * full history). Returns an HTML fragment only, no page frame: summary, key specs, folded extra details, the last 3
 * movements and the footer actions. Same server checks as the item page (view_inventory + the item is in a branch this
 * account may see); purchase cost only with "view_cost". Read only.
 *   GET ?id=<item id>
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/components.php';
require_once __DIR__ . '/../src/views/item_type_views.php';
require_once __DIR__ . '/../src/views/item_journey_views.php';
require_once __DIR__ . '/../src/inventory.php';
require_once __DIR__ . '/../src/item_journey.php';
require_once __DIR__ . '/../src/item_price_estimate.php';

$account = require_capability_page('view_inventory');
$item_id = inventory_read_id($_GET['id'] ?? null) ?? 0;
$item = $item_id > 0 ? find_item_for_account($account, $item_id) : null;
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
if ($item === null) {
    http_response_code(404);
    echo '<div class="item-panel"><p class="msg" data-tone="error">' . bilingual('القطعة غير متاحة لهذا الحساب.', 'This item is not available to this account.') . '</p></div>';
    exit;
}

$events = journey_events($account, $item);
$recent = array_slice($events, 0, 3);
$types = list_item_types((int) $account['shop_id']);
$can_cost = account_can($account, 'view_cost');
// One short price line for an item on sale (no calculator or full price table here; the item page has the breakdown)
$estimate = null;
if ($item['status'] === 'available') {
    $settings = get_shop_settings((int) $account['shop_id']);
    $rate = get_latest_gold_rate();
    $estimate = estimate_item_price($item, $rate, get_gold_rate_status($rate, (int) $settings['rate_max_age_hours']), $settings);
}
$title_id = 'item-panel-name-' . (int) $item['id'];
?>
<div class="item-panel" aria-labelledby="<?= $title_id ?>">
  <section class="ip-summary">
    <?php render_item_thumbnail($item, 96); ?>
    <div class="ip-summary-text">
      <h3 class="ip-name" id="<?= $title_id ?>"><?= bilingual_field($item, 'description') ?></h3>
      <div class="ip-status"><?= status_badge('status', (string) $item['status']) ?></div>
      <p class="ip-location"><?= journey_status_line($item, $events) ?></p>
    </div>
  </section>

  <dl class="ip-specs">
    <div><dt><?= translated('item.karat') ?></dt><dd><bdi dir="ltr" class="num"><?= (int) $item['karat'] ?>K</bdi></dd></div>
    <div><dt><?= translated('item.weight') ?></dt><dd><span class="nowrap"><bdi dir="ltr" class="num"><?= escape_html(format_mg_as_grams((int) $item['weight_mg'])) ?></bdi> <?= bilingual('غ', 'g') ?></span></dd></div>
    <div><dt><?= translated('item.type') ?></dt><dd><?= item_type_label($types, $item['item_type']) ?></dd></div>
    <?php if ($estimate !== null): ?>
      <div><dt><?= bilingual('السعر التقديري الآن', 'Estimated price now') ?></dt><dd><?= journey_bhd((int) $estimate['total_fils']) ?></dd></div>
    <?php endif; ?>
  </dl>

  <details class="ip-more">
    <summary><?= bilingual('تفاصيل إضافية', 'More details') ?></summary>
    <dl class="ip-more-list">
      <div><dt><?= translated('item.supplier') ?></dt><dd><?= trim((string) $item['supplier']) !== '' ? '<span dir="auto">' . escape_html($item['supplier']) . '</span>' : '—' ?></dd></div>
      <div><dt><?= translated('item.making') ?></dt><dd><?= journey_making($item) ?></dd></div>
      <div><dt><?= translated('item.fees') ?></dt><dd><?= journey_bhd((int) $item['fees_fils']) ?></dd></div>
      <?php if ($can_cost): ?><div><dt><?= bilingual('تكلفة الشراء', 'Purchase cost') ?></dt><dd><?= journey_bhd((int) $item['cost_fils']) ?></dd></div><?php endif; ?>
      <div><dt><?= translated('item.createdAt') ?></dt><dd><?= journey_when($item['created_at']) ?></dd></div>
      <?php if ($item['updated_at'] !== null): ?><div><dt><?= bilingual('آخر تعديل', 'Last edited') ?></dt><dd><?= journey_when($item['updated_at']) ?></dd></div><?php endif; ?>
    </dl>
    <?php if ($estimate !== null): ?>
      <p class="ip-note"><?= bilingual('السعر للعلم فقط: يُحسب نهائيًا عند البيع بأحدث سعر ذهب.', 'The price is for information only: the final price is calculated at sale time with the latest gold rate.') ?></p>
    <?php elseif (!in_array($item['status'], ['available', 'archived'], true)): ?>
      <p class="ip-note"><?= bilingual('لا يمكن تعديل القطعة الآن لأنها ليست متوفرة (مباعة أو قيد النقل أو الفحص).', 'The item cannot be edited now because it is not available (sold, in transit or under inspection).') ?></p>
    <?php endif; ?>
  </details>

  <section class="ip-recent" aria-labelledby="ip-recent-title-<?= (int) $item['id'] ?>">
    <h3 class="ip-section-title" id="ip-recent-title-<?= (int) $item['id'] ?>"><?= bilingual('آخر الحركات', 'Latest movements') ?></h3>
    <?php if ($recent === []): ?>
      <p class="ip-note"><?= bilingual('لا توجد حركات مسجلة يمكن لهذا الحساب رؤيتها.', 'No recorded movements are visible to this account.') ?></p>
    <?php else: ?>
      <ol class="ip-timeline">
        <?php foreach ($recent as $e): ?>
          <?php $summary = journey_summary($e, $item, true); $tone = JOURNEY_TONES[$e['type']] ?? ''; ?>
          <li class="ip-event"<?= $tone !== '' ? ' data-tone="' . $tone . '"' : '' ?>>
            <span class="ip-dot" aria-hidden="true"></span>
            <p class="ip-event-title"><?= journey_title($e) ?></p>
            <p class="ip-event-meta"><?= journey_when($e['at']) ?><span aria-hidden="true"> · </span><?= journey_actor($e) ?></p>
            <?php if ($summary !== ''): ?><p class="ip-event-detail"><?= $summary ?></p><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ol>
      <?php if (count($events) > 3): ?>
        <p class="ip-note"><?= bilingual('عدد الحركات الأقدم: ' . (count($events) - 3) . ' — تجدها في رحلة القطعة.', (count($events) - 3) . ' older movements in the item journey.') ?></p>
      <?php endif; ?>
    <?php endif; ?>
  </section>

  <div class="ip-actions" data-drawer-foot>
    <a class="button button-primary" href="/item-journey.php?id=<?= (int) $item['id'] ?>"><?= icon('history') ?><?= bilingual('عرض رحلة القطعة', 'View item journey') ?></a>
    <a class="button button-outline" href="/item.php?id=<?= (int) $item['id'] ?>"><?= bilingual('فتح الصفحة الكاملة', 'Open full page') ?></a>
  </div>
</div>
