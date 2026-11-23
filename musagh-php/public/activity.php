<?php
/*
 * Activity log (FR25): who did what and when in the manager's shop.
 *
 * - Manager only (capability 'activity'); only the manager's own shop is ever shown.
 * - Search and filters: text, event type, branch, user, from / to date (Bahrain time).
 *   Branch and user filters only accept the shop's own branches and accounts.
 * - 25 entries per page, newest first. Plain GET form: works without JavaScript and every
 *   filtered view has its own link.
 * - Read only.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/views/activity_views.php';
require_once __DIR__ . '/../src/activity_log.php';
require_once __DIR__ . '/../src/dashboard.php';

$account = require_capability_page('activity');
$shop_id = (int) $account['shop_id'];

$branches = list_shop_branches($shop_id);
$accounts = list_shop_accounts($shop_id);
$actions = list_activity_actions($shop_id);
$filters = read_activity_filters($_GET, [
    'actions'     => $actions,
    'branch_ids'  => array_map(fn ($branch) => (int) $branch['id'], $branches),
    'account_ids' => array_map(fn ($row) => (int) $row['id'], $accounts),
]);
$result = list_activity($shop_id, $filters);

/** Link to another page of results, keeping the filters. */
function activity_page_link(int $page): string
{
    $query = array_intersect_key($_GET, array_flip(['q', 'action', 'branch', 'account', 'from', 'to']));
    return '/activity.php?' . http_build_query($query + ['page' => $page]);
}

function option_tag(string $value, bool $selected, string $label_ar, string $label_en): string
{
    return '<option value="' . escape_html($value) . '"' . ($selected ? ' selected' : '')
        . ' data-ar="' . escape_html($label_ar) . '" data-en="' . escape_html($label_en) . '">'
        . escape_html(tx($label_ar, $label_en)) . '</option>';
}

render_app_start($account, '/activity.php', 'Activity');
render_page_header('سجل النشاط', 'Activity log');
?>

<form class="panel filter-bar activity-filters" id="activity-filters" method="get" action="/activity.php" role="search" data-auto-filter>
  <div class="form-field filter-search">
    <label class="visually-hidden" for="activity-q"><?= translated('common.search') ?></label>
    <input class="form-input form-input-small" id="activity-q" name="q" type="search" maxlength="<?= ACTIVITY_SEARCH_MAX_LENGTH ?>"
           value="<?= escape_html($filters['search']) ?>" autocomplete="off"
           data-ar-placeholder="ابحث في التفاصيل أو اسم المستخدم أو رقم السجل" data-en-placeholder="Search details, user name or record number"
           placeholder="<?= tx('ابحث في التفاصيل أو اسم المستخدم أو رقم السجل', 'Search details, user name or record number') ?>">
  </div>

  <label class="visually-hidden" for="activity-action" data-ar="نوع الحدث" data-en="Event type"><?= tx('نوع الحدث', 'Event type') ?></label>
  <select class="form-input form-input-small" id="activity-action" name="action">
    <?= option_tag('', $filters['action'] === null, 'كل الأحداث', 'All events') ?>
    <?php foreach ($actions as $action): ?>
      <?php $other = get_translations()['activity.other'];
      $label = get_translations()['activity.' . $action] ?? [$other[0] . ' (' . $action . ')', $other[1] . ' (' . $action . ')']; ?>
      <?= option_tag($action, $filters['action'] === $action, $label[0], $label[1]) ?>
    <?php endforeach; ?>
  </select>

  <?php if ($branches !== []): ?>
    <label class="visually-hidden" for="activity-branch"><?= translated('common.branch') ?></label>
    <select class="form-input form-input-small" id="activity-branch" name="branch">
      <?= option_tag('', $filters['branch_id'] === null, 'كل الفروع', 'All branches') ?>
      <?php foreach ($branches as $branch): ?>
        <?= option_tag((string) $branch['id'], $filters['branch_id'] === (int) $branch['id'], $branch['name_ar'], $branch['name_en']) ?>
      <?php endforeach; ?>
    </select>
  <?php endif; ?>

  <label class="visually-hidden" for="activity-account" data-ar="المستخدم" data-en="User"><?= tx('المستخدم', 'User') ?></label>
  <select class="form-input form-input-small" id="activity-account" name="account">
    <?= option_tag('', $filters['account_id'] === null, 'كل المستخدمين', 'All users') ?>
    <?php foreach ($accounts as $row): ?>
      <?php $role = get_translations()['role.' . $row['role']]; ?>
      <?= option_tag((string) $row['id'], $filters['account_id'] === (int) $row['id'],
          $row['display_name_ar'] . ' (' . $role[0] . ')', $row['display_name_en'] . ' (' . $role[1] . ')') ?>
    <?php endforeach; ?>
  </select>

  <div class="filter-date">
    <label class="small-text muted-text" for="activity-from"><?= translated('common.from') ?></label>
    <input class="form-input form-input-small" id="activity-from" name="from" type="date" value="<?= escape_html($filters['from'] ?? '') ?>">
  </div>
  <div class="filter-date">
    <label class="small-text muted-text" for="activity-to"><?= translated('common.to') ?></label>
    <input class="form-input form-input-small" id="activity-to" name="to" type="date" value="<?= escape_html($filters['to'] ?? '') ?>">
  </div>

  <button type="submit" class="button button-primary button-small"><?= translated('common.filter') ?></button>
  <?php if (activity_filters_active($filters)): ?>
    <a class="button button-ghost button-small" href="/activity.php" id="activity-clear"><?= icon('x') ?><?= bilingual('مسح الفلاتر', 'Clear filters') ?></a>
  <?php endif; ?>
</form>

<?php if ($result['entries'] === []): ?>
  <div class="panel" id="activity-empty">
    <?php if (activity_filters_active($filters)): ?>
      <?php render_empty_state('history', 'لا توجد أحداث تطابق البحث', 'No events match the search',
          'جرّب تغيير الفلاتر أو مسحها.', 'Try changing or clearing the filters.'); ?>
    <?php else: ?>
      <?php render_empty_state('history', 'لا يوجد نشاط بعد', 'No activity yet',
          'ستظهر هنا عمليات الدخول وتسجيل القطع وتعديل الفروع والإعدادات.', 'Sign-ins, item registrations and changes to branches and settings will appear here.'); ?>
    <?php endif; ?>
  </div>
<?php else: ?>
  <div class="panel table-wrapper">
    <table class="data-table" id="activity-table">
      <thead>
        <tr>
          <th scope="col"><?= bilingual('التاريخ والوقت', 'Date and time') ?></th>
          <th scope="col"><?= bilingual('المستخدم', 'User') ?></th>
          <th scope="col"><?= bilingual('الحدث', 'Event') ?></th>
          <th scope="col"><?= translated('common.details') ?></th>
          <th scope="col"><?= translated('common.branch') ?></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($result['entries'] as $entry): ?>
          <tr data-activity-id="<?= (int) $entry['id'] ?>">
            <td><?= format_date_time($entry['created_at']) ?></td>
            <td>
              <?php if ($entry['display_name_en'] === null): ?>
                —
              <?php else: ?>
                <?= bilingual_field($entry, 'display_name', 'div', 'strong-text') ?>
                <?= translated('role.' . $entry['role'], 'div', 'muted-text small-text') ?>
              <?php endif; ?>
            </td>
            <td><span class="badge badge-neutral"><?= activity_label($entry['action']) ?></span></td>
            <td class="activity-details">
              <?php $record = record_label($entry['record_type'], $entry['record_id']); ?>
              <?php if ($record !== ''): ?><div class="muted-text small-text"><?= $record ?></div><?php endif; ?>
              <?php // Long details open on demand; a short one is shown as it is ?>
              <?php if ($entry['details'] !== '' && mb_strlen($entry['details']) > 70): ?>
                <details class="row-details activity-more"><summary><?= activity_details_html($entry['action'], $entry['details'], 70) ?></summary><div><?= activity_details_html($entry['action'], $entry['details']) ?></div></details>
              <?php elseif ($entry['details'] !== ''): ?><div><?= activity_details_html($entry['action'], $entry['details']) ?></div><?php endif; ?>
            </td>
            <td><?= $entry['branch_id'] === null ? bilingual('المحل', 'Shop') : bilingual_field($entry, 'branch_name') ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>

<div class="pagination">
  <span class="muted-text small-text">
    <?= bilingual('عدد الأحداث: ', 'Events: ') ?><span class="num" id="activity-total"><?= $result['total'] ?></span>
  </span>
  <?php if ($result['page_count'] > 1): ?>
    <span class="pagination-links">
      <?php if ($result['page'] > 1): ?><a class="button button-outline button-small" rel="prev" href="<?= escape_html(activity_page_link($result['page'] - 1)) ?>"><?= translated('common.previous') ?></a><?php endif; ?>
      <span class="small-text num" id="activity-page"><?= $result['page'] ?> / <?= $result['page_count'] ?></span>
      <?php if ($result['page'] < $result['page_count']): ?><a class="button button-outline button-small" rel="next" href="<?= escape_html(activity_page_link($result['page'] + 1)) ?>"><?= translated('common.next') ?></a><?php endif; ?>
    </span>
  <?php endif; ?>
</div>
<?php
render_app_end(['/assets/js/list-filters.js']);
