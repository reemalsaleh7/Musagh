<?php
/*
 * Shop manager: every transfer between the shop's branches (read only). Status tabs with counts, a branch filter and
 * an item-code search (applied at once, the search after a short pause); the row shows what matters (item, from -> to,
 * status, when); the dispatcher, note and issue / resolution details open in the row. Transfer issues are resolved
 * on the Returns & approvals page (link), dispatch and receipt stay with the branch accounts.
 */

require_once __DIR__ . '/app_shell.php';
require_once __DIR__ . '/../manager_records.php';
require_once __DIR__ . '/../dashboard.php';

function render_manager_transfers(array $account): void
{
    $shop_id = (int) $account['shop_id'];
    $branches = list_shop_branches($shop_id);
    $filters = read_manager_transfer_filters($_GET, array_map(fn ($b) => (int) $b['id'], $branches));
    $list = list_manager_transfers($shop_id, $filters);
    $link = function (array $change) use ($filters): string {
        $query = array_filter(array_merge(['status' => $filters['status'], 'branch' => $filters['branch'], 'q' => $filters['q']], $change),
            fn ($v) => $v !== null && $v !== '');
        return '/transfers.php' . ($query === [] ? '' : '?' . http_build_query($query));
    };
    $time = fn (?string $t) => $t === null ? '—' : format_date_time($t);

    render_app_start($account, '/transfers.php', 'Transfers');
    render_page_header('التحويلات بين الفروع', 'Transfers between branches');
    ?>
    <?php if ($list['counts']['issue_reported'] > 0): ?>
      <p class="msg" data-tone="warning" id="transfer-issues-note"><?= bilingual('توجد تحويلات عليها مشكلة بانتظار قرارك.', 'Some transfers have a reported issue waiting for your decision.') ?>
        <a href="/approvals.php"><?= bilingual('حلّها في المرتجعات والموافقات', 'Resolve them in Returns & approvals') ?></a></p>
    <?php endif; ?>

    <nav class="status-tabs" aria-label="<?= escape_html(tx('حالة التحويل', 'Transfer status')) ?>">
      <?php foreach (array_merge([null], TRANSFER_STATUSES) as $status): ?>
        <?php $count = $status === null ? array_sum($list['counts']) : $list['counts'][$status]; ?>
        <a class="status-tab" href="<?= escape_html($link(['status' => $status, 'page' => null])) ?>"<?= $filters['status'] === $status ? ' aria-current="page"' : '' ?>>
          <?= $status === null ? bilingual('الكل', 'All') : translated('trf.' . $status) ?> <span class="status-tab-count num"><?= $count ?></span></a>
      <?php endforeach; ?>
    </nav>

    <form class="panel filter-bar list-filters" method="get" action="/transfers.php" data-auto-filter>
      <?php if ($filters['status'] !== null): ?><input type="hidden" name="status" value="<?= escape_html($filters['status']) ?>"><?php endif; ?>
      <label class="visually-hidden" for="tr-q"><?= bilingual('رمز القطعة', 'Item code') ?></label>
      <input class="form-input form-input-small" id="tr-q" name="q" type="search" maxlength="60" value="<?= escape_html($filters['q']) ?>"
             data-ar-placeholder="ابحث برمز القطعة" data-en-placeholder="Search by item code" placeholder="<?= escape_html(tx('ابحث برمز القطعة', 'Search by item code')) ?>">
      <label class="visually-hidden" for="tr-branch"><?= translated('common.branch') ?></label>
      <select class="form-input form-input-small" id="tr-branch" name="branch">
        <option value="" data-ar="كل الفروع" data-en="All branches"><?= tx('كل الفروع', 'All branches') ?></option>
        <?php foreach ($branches as $branch): ?>
          <option value="<?= (int) $branch['id'] ?>"<?= $filters['branch'] === (int) $branch['id'] ? ' selected' : '' ?> data-ar="<?= escape_html($branch['name_ar']) ?>" data-en="<?= escape_html($branch['name_en']) ?>"><?= escape_html(tx($branch['name_ar'], $branch['name_en'])) ?></option>
        <?php endforeach; ?>
      </select>
      <noscript><button type="submit" class="button button-primary button-small"><?= translated('common.filter') ?></button></noscript>
      <?php if ($filters['branch'] !== null || $filters['q'] !== ''): ?>
        <a class="button button-ghost button-small" href="<?= escape_html($link(['branch' => null, 'q' => null, 'page' => null])) ?>"><?= icon('x') ?><?= bilingual('مسح الفلاتر', 'Clear filters') ?></a>
      <?php endif; ?>
    </form>

    <section class="panel">
      <?php if ($list['rows'] === []): ?>
        <?php render_empty_state('arrow-left-right', 'لا توجد تحويلات', 'No transfers',
            'التحويلات يرسلها ويستلمها حساب الفرع، وتظهر هنا لكل فروع المحل.', 'Branch accounts send and receive transfers; they appear here for every branch of the shop.'); ?>
      <?php else: ?>
        <div class="table-wrapper">
          <table class="data-table compact-table" id="manager-transfers">
            <thead><tr>
              <th scope="col"><?= translated('item.code') ?></th><th scope="col"><?= bilingual('من ← إلى', 'From → To') ?></th>
              <th scope="col"><?= translated('common.status') ?></th><th scope="col"><?= bilingual('أُرسلت', 'Sent') ?></th>
              <th scope="col"><span class="visually-hidden"><?= bilingual('التفاصيل', 'Details') ?></span></th>
            </tr></thead>
            <tbody>
              <?php foreach ($list['rows'] as $t): ?>
                <tr>
                  <td><span class="code-text ltr"><?= escape_html($t['code']) ?></span> <span class="muted-text small-text num"><?= (int) $t['karat'] ?>K · <?= format_mg_as_grams((int) $t['weight_mg']) ?> <?= tx('غ', 'g') ?></span></td>
                  <td><?= bilingual_field($t, 'from_name') ?> <span class="dir-arrow" aria-hidden="true">→</span><span class="visually-hidden"><?= tx('إلى', 'to') ?></span> <?= bilingual_field($t, 'to_name') ?></td>
                  <td><?= status_badge('trf', $t['status']) ?></td>
                  <td><?= $time($t['dispatched_at']) ?></td>
                  <td>
                    <details class="row-details">
                      <summary><?= bilingual('التفاصيل', 'Details') ?></summary>
                      <dl class="row-details-list">
                        <div><dt><?= bilingual('أرسلها', 'Sent by') ?></dt><dd><?= $t['dispatched_by_en'] !== null ? bilingual((string) $t['dispatched_by_ar'], (string) $t['dispatched_by_en']) : '—' ?></dd></div>
                        <?php if ($t['note'] !== ''): ?><div><dt><?= bilingual('ملاحظة', 'Note') ?></dt><dd><?= escape_html($t['note']) ?></dd></div><?php endif; ?>
                        <div><dt><?= bilingual('الاستلام', 'Received') ?></dt><dd><?= $time($t['received_at']) ?></dd></div>
                        <?php if ($t['issue_reason'] !== null): ?>
                          <div><dt><?= bilingual('المشكلة', 'Issue') ?></dt><dd><?= escape_html((string) $t['issue_reason']) ?> · <?= $time($t['issue_reported_at']) ?></dd></div>
                        <?php endif; ?>
                        <?php if ($t['resolved_at'] !== null): ?>
                          <div><dt><?= bilingual('الحل', 'Resolution') ?></dt><dd><?= $t['resolution_outcome'] === 'returned_to_source' ? bilingual('أُعيدت للفرع المرسل', 'Returned to the sending branch') : bilingual('استُلمت', 'Received') ?>
                            <?= $t['resolution_note'] ? ' · ' . escape_html((string) $t['resolution_note']) : '' ?> · <?= $time($t['resolved_at']) ?></dd></div>
                        <?php endif; ?>
                      </dl>
                    </details>
                    <?php if ($t['status'] === 'issue_reported'): ?><a class="button button-outline button-small" href="/approvals.php"><?= bilingual('حلّ المشكلة', 'Resolve') ?></a><?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
      <div class="pagination">
        <span class="muted-text small-text"><?= bilingual('عدد التحويلات: ', 'Transfers: ') ?><span class="num"><?= $list['total'] ?></span></span>
        <?php if ($list['pages'] > 1): ?>
          <span class="pagination-links">
            <?php if ($list['page'] > 1): ?><a class="button button-outline button-small" rel="prev" href="<?= escape_html($link(['page' => $list['page'] - 1])) ?>"><?= translated('common.previous') ?></a><?php endif; ?>
            <span class="small-text num"><?= $list['page'] ?> / <?= $list['pages'] ?></span>
            <?php if ($list['page'] < $list['pages']): ?><a class="button button-outline button-small" rel="next" href="<?= escape_html($link(['page' => $list['page'] + 1])) ?>"><?= translated('common.next') ?></a><?php endif; ?>
          </span>
        <?php endif; ?>
      </div>
    </section>
    <?php
    render_app_end(['/assets/js/list-filters.js']);
}
