<?php
/*
 * Item journey (Item traceability) for ONE item: a short summary, then two tabs - "Item journey" (default: a vertical
 * timeline, newest first, with a filter by event type) and "Item details". Read only: nothing here changes data, and
 * the record can be neither edited nor deleted. Data and access rules: src/item_journey.php; shared display pieces:
 * src/views/item_journey_views.php (also used by the inventory side panel).
 *   GET ?id=<item id>
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/views/item_type_views.php';
require_once __DIR__ . '/../src/views/item_journey_views.php';
require_once __DIR__ . '/../src/inventory.php';
require_once __DIR__ . '/../src/item_journey.php';

$account = require_capability_page('view_inventory');
$item = ctype_digit((string) ($_GET['id'] ?? '')) ? journey_item($account, (int) $_GET['id']) : null;
if ($item === null) {
    http_response_code(404);
    render_app_start($account, '/inventory.php', 'Item journey');
    echo '<p class="msg" data-tone="error">' . bilingual('القطعة غير متاحة لهذا الحساب.', 'This item is not available to this account.') . '</p>';
    render_app_end();
    exit;
}
$events = journey_events($account, $item);
$types = list_item_types((int) $account['shop_id']);
$can_cost = account_can($account, 'view_cost');
$is_manager = $account['role'] === 'manager';
$can_open_sale = fn (?int $branch) => account_can($account, 'view_invoices') && ($is_manager || $branch === (int) ($account['branch_id'] ?? 0));
$text = fn (string $value) => '<span dir="auto">' . escape_html($value) . '</span>';
$kinds_present = array_values(array_unique(array_column($events, 'kind')));

/** Further details of an event (label => HTML), shown on demand. */
function journey_more(array $e): array
{
    $d = $e['data'];
    $text = fn (string $value) => '<span dir="auto">' . escape_html($value) . '</span>';
    $more = [];
    if ($e['type'] === 'dispatched' && $d['note'] !== '') { $more[] = [['ملاحظة', 'Note'], $text($d['note'])]; }
    if ($e['type'] === 'resolved' && $d['note'] !== '') { $more[] = [['ملاحظة الحل', 'Resolution note'], $text($d['note'])]; }
    if ($e['type'] === 'discount_requested' && $d['note'] !== '') { $more[] = [['سبب الطلب', 'Request reason'], $text($d['note'])]; }
    if (in_array($e['type'], ['discount_approved', 'discount_rejected', 'return_approved', 'return_rejected'], true) && $d['reason'] !== '') {
        $more[] = [['سبب القرار', 'Decision reason'], $text($d['reason'])];
    }
    if ($e['type'] === 'return_requested' && $d['reason'] !== '') { $more[] = [['سبب الإرجاع', 'Return reason'], $text($d['reason'])]; }
    if ($e['type'] === 'sold') {
        $more[] = [['سعر غرام ' . $d['karat'] . 'K وقت البيع', $d['karat'] . 'K rate at sale'], journey_bhd($d['rate']) . ' · ' . escape_html($d['rate_source']) . ' · ' . journey_when($d['rate_at'])];
        $more[] = [['قيمة الذهب', 'Gold value'], journey_bhd($d['gold'])];
        $more[] = [['المصنعية', 'Making charge'], journey_bhd($d['making'])];
        $more[] = [['الرسوم', 'Fees'], journey_bhd($d['fees'])];
        $more[] = [['الخصم', 'Discount'], journey_bhd($d['discount'])];
        $more[] = [['الضريبة', 'VAT'], journey_bhd($d['vat'])];
    }
    if ($e['type'] === 'refunded') {
        if ($d['method'] !== '') {
            $more[] = [['طريقة الرد', 'Refund method'], bilingual(...(['cash' => ['نقدًا', 'Cash'], 'card' => ['بطاقة', 'Card'], 'bank_transfer' => ['تحويل بنكي', 'Bank transfer']][$d['method']] ?? [$d['method'], $d['method']]))];
        }
        if ($d['restocked'] !== null) {
            $more[] = [['بعد الإرجاع', 'After the return'], $d['restocked'] ? bilingual('أُعيدت للمخزون', 'Put back in stock') : bilingual('لم تُعد للمخزون (فحص أو تلف)', 'Not put back in stock (inspection or damage)')];
        }
    }
    return $more;
}

render_app_start($account, '/inventory.php', $item['code']);
?>
<div class="journey-page">
  <div class="journey-top no-print">
    <a class="button button-ghost button-small" href="/item.php?id=<?= (int) $item['id'] ?>"><?= icon('chevron-left', 'icon back-icon') ?><?= bilingual('تفاصيل القطعة', 'Item page') ?></a>
  </div>
  <section class="panel journey-summary" aria-label="<?= escape_html(tx('ملخص القطعة', 'Item summary')) ?>">
    <?php render_item_thumbnail($item, 88); ?>
    <div class="journey-summary-main">
      <h1 class="journey-code"><bdi dir="ltr"><?= escape_html($item['code']) ?></bdi></h1>
      <p class="journey-desc"><?= bilingual_field($item, 'description') ?></p>
      <p class="journey-facts"><?= item_type_label($types, $item['item_type']) ?><span aria-hidden="true"> · </span><bdi dir="ltr"><?= (int) $item['karat'] ?>K</bdi><span aria-hidden="true"> · </span><span class="nowrap"><bdi dir="ltr" class="num"><?= escape_html(format_mg_as_grams((int) $item['weight_mg'])) ?></bdi> <?= bilingual('غ', 'g') ?></span></p>
    </div>
    <div class="journey-status">
      <?= status_badge('status', (string) $item['status']) ?>
      <span class="journey-location"><?= journey_status_line($item, $events) ?></span>
    </div>
  </section>

  <div class="tabs journey-tabs" role="tablist" aria-label="<?= escape_html(tx('القطعة', 'Item')) ?>">
    <button type="button" role="tab" class="tab" id="tab-journey" aria-controls="panel-journey" aria-selected="true" tabindex="0"><?= bilingual('رحلة القطعة', 'Item journey') ?></button>
    <button type="button" role="tab" class="tab" id="tab-data" aria-controls="panel-data" aria-selected="false" tabindex="-1"><?= bilingual('بيانات القطعة', 'Item details') ?></button>
  </div>

  <section class="tab-panel" id="panel-journey" role="tabpanel" aria-labelledby="tab-journey">
    <?php if (count($kinds_present) > 1): ?>
      <div class="journey-filter" role="group" aria-label="<?= escape_html(tx('نوع الحدث', 'Event type')) ?>">
        <button type="button" class="journey-chip" data-kind="" aria-pressed="true"><?= bilingual('الكل', 'All') ?> <span class="num"><?= count($events) ?></span></button>
        <?php foreach (JOURNEY_KINDS as $kind): ?>
          <?php if (!in_array($kind, $kinds_present, true)) continue; ?>
          <button type="button" class="journey-chip" data-kind="<?= $kind ?>" aria-pressed="false"><?= bilingual(...JOURNEY_KIND_LABELS[$kind]) ?> <span class="num"><?= count(array_filter($events, fn ($e) => $e['kind'] === $kind)) ?></span></button>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <?php if ($events === []): ?>
      <p class="panel list-empty"><?= bilingual('لا توجد أحداث مسجلة لهذه القطعة يمكن لهذا الحساب رؤيتها.', 'No recorded events of this item are visible to this account.') ?></p>
    <?php else: ?>
      <ol class="journey" aria-label="<?= escape_html(tx('رحلة القطعة، الأحدث أولًا', 'Item journey, newest first')) ?>">
        <?php foreach ($events as $e): ?>
          <?php
          $d = $e['data'];
          $tone = JOURNEY_TONES[$e['type']] ?? '';
          $summary = journey_summary($e, $item);
          $more = journey_more($e);
          // Links to the related document, only when this account may open it
          $links = [];
          if (in_array($e['type'], ['sold', 'return_requested', 'return_approved', 'return_rejected', 'refunded'], true) && $can_open_sale($e['branch'])) {
              $links[] = '<a href="/invoice.php?id=' . (int) $d['sale_id'] . '">' . bilingual('فتح الفاتورة', 'Open the invoice') . '</a>';
          }
          if ($e['kind'] === 'transfer' && account_can($account, 'transfer')) {
              $links[] = '<a href="/transfers.php' . ($is_manager ? '?q=' . rawurlencode($item['code']) : '') . '">' . bilingual('التحويلات', 'Transfers') . '</a>';
          }
          if ($e['kind'] === 'return') {
              $links[] = $is_manager ? '<a href="/approvals.php?type=return&amp;status=all">' . bilingual('طلبات الإرجاع', 'Return requests') . '</a>'
                  : (account_can($account, 'sell') ? '<a href="/returns.php">' . bilingual('المرتجعات', 'Returns') . '</a>' : '');
          }
          if ($e['kind'] === 'discount' && $is_manager) {
              $links[] = '<a href="/approvals.php?type=discount&amp;status=all">' . bilingual('طلبات الخصم', 'Discount requests') . '</a>';
          }
          $links = array_filter($links);
          ?>
          <li class="journey-event" data-kind="<?= $e['kind'] ?>"<?= $tone !== '' ? ' data-tone="' . $tone . '"' : '' ?>>
            <span class="journey-dot" aria-hidden="true"></span>
            <div class="journey-card">
              <div class="journey-head">
                <h2 class="journey-title"><?= journey_title($e) ?></h2>
                <span class="journey-when"><?= journey_when($e['at']) ?></span>
              </div>
              <p class="journey-meta">
                <?= journey_actor($e) ?>
                <?php if ($e['branch_name'] !== null): ?><span aria-hidden="true"> · </span><?= journey_name($e['branch_name']) ?><?php endif; ?>
              </p>
              <?php if ($summary !== ''): ?><div class="journey-summary-line"><?= $summary ?></div><?php endif; ?>
              <?php if ($more !== [] || $links !== []): ?>
                <details class="journey-more">
                  <summary><?= bilingual('التفاصيل', 'Details') ?></summary>
                  <?php if ($more !== []): ?>
                    <dl class="journey-more-list"><?php foreach ($more as [$label, $html]): ?><div><dt><?= bilingual(...$label) ?></dt><dd><?= $html ?></dd></div><?php endforeach; ?></dl>
                  <?php endif; ?>
                  <?php if ($links !== []): ?><p class="journey-links"><?= implode(' · ', $links) ?></p><?php endif; ?>
                </details>
              <?php endif; ?>
            </div>
          </li>
        <?php endforeach; ?>
      </ol>
      <?php if (!array_filter($events, fn ($e) => $e['type'] === 'registered' && empty($e['data']['from_item']))): ?>
        <p class="muted-text small-text journey-gap"><?= bilingual('بعض الأحداث القديمة قد لا تكون مسجلة: تُعرض الرحلة من السجلات المحفوظة فقط.', 'Some older events may not have been recorded: the journey shows saved records only.') ?></p>
      <?php endif; ?>
    <?php endif; ?>
  </section>

  <section class="tab-panel panel" id="panel-data" role="tabpanel" aria-labelledby="tab-data" hidden>
    <dl class="details-list journey-data">
      <div><dt><?= translated('item.type') ?></dt><dd><?= item_type_label($types, $item['item_type']) ?></dd></div>
      <div><dt><?= translated('item.karat') ?></dt><dd><bdi dir="ltr"><?= (int) $item['karat'] ?>K</bdi></dd></div>
      <div><dt><?= translated('item.weight') ?></dt><dd><span class="nowrap"><bdi dir="ltr" class="num"><?= escape_html(format_mg_as_grams((int) $item['weight_mg'])) ?></bdi> <?= bilingual('غ', 'g') ?></span></dd></div>
      <div><dt><?= translated('item.making') ?></dt><dd><?= journey_making($item) ?></dd></div>
      <div><dt><?= translated('item.fees') ?></dt><dd><?= journey_bhd((int) $item['fees_fils']) ?></dd></div>
      <?php if ($can_cost): ?><div><dt><?= bilingual('تكلفة الشراء', 'Purchase cost') ?></dt><dd><?= journey_bhd((int) $item['cost_fils']) ?></dd></div><?php endif; ?>
      <div><dt><?= translated('item.supplier') ?></dt><dd><?= trim((string) $item['supplier']) !== '' ? $text((string) $item['supplier']) : '—' ?></dd></div>
      <div><dt><?= translated('common.branch') ?></dt><dd><?= bilingual_field($item, 'branch_name') ?></dd></div>
      <div><dt><?= translated('item.createdAt') ?></dt><dd><?= journey_when($item['created_at']) ?></dd></div>
      <?php if ($item['updated_at'] !== null): ?><div><dt><?= bilingual('آخر تعديل', 'Last edited') ?></dt><dd><?= journey_when($item['updated_at']) ?></dd></div><?php endif; ?>
    </dl>
  </section>
</div>
<script>
(() => {
  // Tabs (arrow keys move between them) and the event-type filter
  const tabs = [...document.querySelectorAll(".journey-tabs [role=tab]")];
  const show = (tab, focus) => tabs.forEach(t => { const on = t === tab; t.setAttribute("aria-selected", on); t.tabIndex = on ? 0 : -1;
    document.getElementById(t.getAttribute("aria-controls")).hidden = !on; if (on && focus) t.focus(); });
  tabs.forEach((t, i) => { t.addEventListener("click", () => show(t)); t.addEventListener("keydown", e => {
    if (!["ArrowLeft", "ArrowRight"].includes(e.key)) return; e.preventDefault(); show(tabs[(i + 1) % tabs.length], true); }); });
  const chips = [...document.querySelectorAll(".journey-chip")];
  chips.forEach(chip => chip.addEventListener("click", () => {
    chips.forEach(c => c.setAttribute("aria-pressed", c === chip));
    document.querySelectorAll(".journey-event").forEach(li => { li.hidden = chip.dataset.kind !== "" && li.dataset.kind !== chip.dataset.kind; });
  }));
})();
</script>
<?php
render_app_end();
