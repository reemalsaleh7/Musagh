<?php
/*
 * Inventory list (FR09-FR12): search and filter items, open or edit an item, choose items to print labels.
 * Branch accounts see their own branch; managers see every branch of the shop.
 * Cost prices are shown to the manager only.
 *
 * The filters work without reloading the page: assets/js/inventory.js asks this same page for
 * "inventory.php?...&partial=1", which returns only the results (table, count and pages).
 * Without JavaScript the filter form still works as a normal GET form.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/views/item_type_views.php';
require_once __DIR__ . '/../src/inventory.php';

$account = require_capability_page('view_inventory');
$can_register = account_can($account, 'register_inventory');
$can_view_cost = account_can($account, 'view_cost');
$branches = list_account_branches($account);
$types = list_item_types((int) $account['shop_id']);

/** Reads the filter form (GET). Unknown values are ignored. */
function read_inventory_filters(array $type_keys): array
{
    $text = fn ($value) => is_string($value) ? trim($value) : '';
    $status = $text($_GET['status'] ?? '');
    $type = $text($_GET['type'] ?? '');
    $karat = (int) $text($_GET['karat'] ?? '');
    $branch = $text($_GET['branch'] ?? '');
    return [
        'status'    => in_array($status, ITEM_STATUSES, true) ? $status : null,
        'type'      => in_array($type, $type_keys, true) ? $type : null,
        'karat'     => in_array($karat, KARATS, true) ? $karat : null,
        'branch_id' => inventory_read_id($branch),
        'search'    => mb_substr($text($_GET['q'] ?? ''), 0, 60),
        'page'      => inventory_read_id($_GET['page'] ?? null) ?? 1,
    ];
}

/** Link to another page of results, keeping the filters. */
function page_link(int $page): string
{
    $query = $_GET;
    unset($query['partial']);
    return '/inventory.php?' . http_build_query(array_merge($query, ['page' => $page]));
}

/** <option> elements for a dictionary prefix, e.g. status.available, status.sold ... */
function render_options(array $values, string $prefix, $selected): void
{
    foreach ($values as $value) {
        $label = get_translations()[$prefix . '.' . $value];
        $is_selected = (string) $selected === (string) $value ? 'selected' : '';
        echo '<option value="' . escape_html((string) $value) . '" ' . $is_selected . ' data-ar="' . escape_html($label[0])
            . '" data-en="' . escape_html($label[1]) . '">' . escape_html(tx($label[0], $label[1])) . '</option>';
    }
}

/** The results: the table (or an empty message), the item count and the page links. */
function render_inventory_results(array $account, array $result, array $filters, array $types): void
{
    $can_register = account_can($account, 'register_inventory');
    $can_view_cost = account_can($account, 'view_cost');
    $is_manager = $account['role'] === 'manager';
    $page_count = max(1, (int) ceil($result['total'] / ITEMS_PER_PAGE));
    ?>
    <?php if ($result['items'] === []): ?>
      <div class="panel">
        <?php render_empty_state('package', 'لا توجد قطع', 'No items',
            $can_register ? 'لا توجد قطع تطابق البحث. سجّل القطع بالإدخال السريع أو باستيراد ملف Excel / CSV.' : 'لا توجد قطع تطابق البحث.',
            $can_register ? 'No items match the search. Register items with Quick entry or by importing an Excel / CSV file.' : 'No items match the search.'); ?>
      </div>
    <?php else: ?>
      <div class="panel table-wrapper">
        <table class="data-table inventory-table">
          <thead>
            <tr>
              <th><input type="checkbox" id="select-all-items" aria-label="<?= tx('تحديد الكل', 'Select all') ?>"></th>
              <th><?= translated('item.photo') ?></th>
              <th><?= translated('item.code') ?></th>
              <th><?= translated('item.type') ?></th>
              <th><?= translated('item.description') ?></th>
              <th class="num-col"><?= translated('item.karat') ?></th>
              <th class="num-col"><?= translated('item.weight') ?></th>
              <?php if ($can_view_cost): ?><th class="num-col"><?= bilingual('تكلفة الشراء (د.ب)', 'Purchase cost (BHD)') ?></th><?php endif; ?>
              <th><?= translated('common.status') ?></th>
              <?php if ($is_manager): ?><th><?= translated('common.branch') ?></th><?php endif; ?>
              <?php if ($can_register): ?><th><span class="visually-hidden"><?= translated('common.actions') ?></span></th><?php endif; ?>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($result['items'] as $item): ?>
              <tr>
                <td><input type="checkbox" class="item-checkbox" value="<?= (int) $item['id'] ?>" aria-label="<?= escape_html($item['code']) ?>"></td>
                <td><?php render_item_thumbnail($item, 40); ?></td>
                <td><a class="code-text" href="/item.php?id=<?= (int) $item['id'] ?>" data-drawer=".item-layout" data-drawer-title="<?= escape_html($item['code']) ?>"><?= escape_html($item['code']) ?></a></td>
                <td><?= item_type_label($types, $item['item_type']) ?></td>
                <td><?= bilingual_field($item, 'description') ?></td>
                <?php // Numbers are isolated left-to-right inside the cell; the cell itself keeps the table's direction and aligns with its heading ?>
                <td class="num-col"><bdi dir="ltr" class="num"><?= (int) $item['karat'] ?>K</bdi></td>
                <td class="num-col"><bdi dir="ltr" class="num"><?= format_mg_as_grams((int) $item['weight_mg']) ?></bdi> <?= tx('غ', 'g') ?></td>
                <?php if ($can_view_cost): ?><td class="num-col"><bdi dir="ltr" class="num"><?= format_fils_as_bhd((int) $item['cost_fils']) ?></bdi></td><?php endif; ?>
                <td><?= status_badge('status', $item['status']) ?></td>
                <?php if ($is_manager): ?><td><?= bilingual_field($item, 'branch_name') ?></td><?php endif; ?>
                <?php if ($can_register): ?>
                  <td>
                    <?php if (item_can_be_edited($item)): ?>
                      <a class="button button-ghost button-icon" href="/item-edit.php?id=<?= (int) $item['id'] ?>"
                         data-ar-title="تعديل <?= escape_html($item['code']) ?>" data-en-title="Edit <?= escape_html($item['code']) ?>"
                         title="<?= escape_html(tx('تعديل', 'Edit') . ' ' . $item['code']) ?>"><?= icon('pencil') ?></a>
                    <?php endif; ?>
                  </td>
                <?php endif; ?>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>

    <div class="pagination">
      <span class="muted-text small-text">
        <?= bilingual('عدد القطع: ', 'Items: ') ?><span class="num" id="inventory-total"><?= $result['total'] ?></span>
      </span>
      <?php if ($page_count > 1): ?>
        <span class="pagination-links">
          <?php if ($filters['page'] > 1): ?><a class="button button-outline button-small" data-page="<?= $filters['page'] - 1 ?>" href="<?= escape_html(page_link($filters['page'] - 1)) ?>"><?= translated('common.previous') ?></a><?php endif; ?>
          <span class="small-text num"><?= $filters['page'] ?> / <?= $page_count ?></span>
          <?php if ($filters['page'] < $page_count): ?><a class="button button-outline button-small" data-page="<?= $filters['page'] + 1 ?>" href="<?= escape_html(page_link($filters['page'] + 1)) ?>"><?= translated('common.next') ?></a><?php endif; ?>
        </span>
      <?php endif; ?>
    </div>
    <?php
}

$filters = read_inventory_filters(get_item_type_keys($types));
$result = list_items($account, $filters);

// The browser asked for the results only (filters changed without reloading the page)
if (($_GET['partial'] ?? '') === '1') {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    render_inventory_results($account, $result, $filters, $types);
    exit;
}

$header_actions = '';
if ($can_register) {
    $header_actions = '<a class="button button-outline" href="/inventory-import.php">' . icon('arrow-left-right') . bilingual('استيراد Excel / CSV', 'Import Excel / CSV') . '</a>'
        . '<a class="button button-primary" href="/inventory-new.php">' . icon('plus') . bilingual('إدخال سريع', 'Quick entry') . '</a>';
}

render_app_start($account, '/inventory.php', 'Inventory');
render_page_header('المخزون', 'Inventory',
    'كل قطعة ذهب مسجلة برمز وباركود خاص بها.', 'Every gold piece is registered with its own code and barcode.', $header_actions);
?>

<form class="panel filter-bar" id="inventory-filters" method="get" action="/inventory.php" role="search">
  <div class="form-field filter-search">
    <label class="visually-hidden" for="filter-q"><?= translated('common.search') ?></label>
    <input class="form-input form-input-small" id="filter-q" name="q" type="search" value="<?= escape_html($filters['search']) ?>"
           autocomplete="off" autofocus
           data-ar-placeholder="امسح الباركود أو ابحث بالرمز أو الوصف أو المورد" data-en-placeholder="Scan a barcode, or search code, description or supplier"
           placeholder="<?= tx('امسح الباركود أو ابحث بالرمز أو الوصف أو المورد', 'Scan a barcode, or search code, description or supplier') ?>">
  </div>
  <select class="form-input form-input-small" name="status" aria-label="<?= t('common.status') ?>">
    <option value="" data-ar="كل الحالات" data-en="All statuses"><?= tx('كل الحالات', 'All statuses') ?></option>
    <?php render_options(ITEM_STATUSES, 'status', $filters['status']); ?>
  </select>
  <select class="form-input form-input-small" name="type" aria-label="<?= t('item.type') ?>">
    <option value="" data-ar="كل الأنواع" data-en="All types"><?= tx('كل الأنواع', 'All types') ?></option>
    <?php render_item_type_options($types, $filters['type'], false); ?>
  </select>
  <select class="form-input form-input-small" name="karat" aria-label="<?= t('item.karat') ?>">
    <option value="" data-ar="كل العيارات" data-en="All karats"><?= tx('كل العيارات', 'All karats') ?></option>
    <?php foreach (KARATS as $karat): ?>
      <option value="<?= $karat ?>" <?= $filters['karat'] === $karat ? 'selected' : '' ?>><?= $karat ?>K</option>
    <?php endforeach; ?>
  </select>
  <?php if ($account['role'] === 'manager' && count($branches) > 1): ?>
    <select class="form-input form-input-small" name="branch" aria-label="<?= t('common.branch') ?>">
      <option value="" data-i18n="common.allBranches"><?= t('common.allBranches') ?></option>
      <?php foreach ($branches as $branch): ?>
        <option value="<?= (int) $branch['id'] ?>" <?= $filters['branch_id'] === (int) $branch['id'] ? 'selected' : '' ?>
                data-ar="<?= escape_html($branch['name_ar']) ?>" data-en="<?= escape_html($branch['name_en']) ?>"><?= escape_html(tx($branch['name_ar'], $branch['name_en'])) ?></option>
      <?php endforeach; ?>
    </select>
  <?php endif; ?>
  <!-- Only needed without JavaScript; inventory.js hides it because results update by themselves -->
  <button type="submit" class="button button-outline button-small" id="filter-submit"><?= translated('common.filter') ?></button>
  <button type="button" class="button button-ghost button-small" id="clear-filters" hidden><?= icon('x') ?><?= bilingual('مسح الفلاتر', 'Clear filters') ?></button>
</form>

<div class="selection-bar" id="selection-bar" hidden>
  <span id="selection-count"></span>
  <button type="button" class="button button-primary button-small" id="print-selected-labels"><?= icon('scan-barcode') ?><?= bilingual('طباعة الملصقات', 'Print labels') ?></button>
</div>

<p class="visually-hidden" id="inventory-status" role="status"></p>
<div id="inventory-results">
  <?php render_inventory_results($account, $result, $filters, $types); ?>
</div>
<?php
render_app_end(['/assets/js/inventory.js', '/assets/js/drawer.js']);
