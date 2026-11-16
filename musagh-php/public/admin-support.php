<?php
/*
 * Platform administrator: support tickets from all shops (FR28).
 * List with search (short reference TKT-000014, stored ticket number, subject, shop name, CR number) and status filter.
 * Opening a ticket shows the conversation (admin-ticket.php), where the administrator replies
 * and changes the status. The shops' own support page (support.php) is separate.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/support.php';

$account = require_capability_page('admin');

$status_filter = $_GET['status'] ?? '';
$filters = [
    'search' => mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 60),
    'status' => in_array($status_filter, TICKET_STATUSES, true) ? $status_filter : null,
];
$tickets = list_tickets_for_admin($filters);
$counts = count_tickets_by_status();
$has_filters = $filters['search'] !== '' || $filters['status'] !== null;

render_app_start($account, '/admin-support.php', 'Support');
render_page_header('الدعم الفني', 'Support',
    'طلبات الدعم من كل المحلات: اقرأ المحادثة، ورد، وحدّث الحالة.',
    'Support requests from all shops: read the conversation, reply and update the status.');
?>

<div class="stat-grid">
  <?php foreach (TICKET_STATUSES as $status): ?>
    <?php $label = get_translations()['tic.' . $status]; ?>
    <?php render_stat($label[0], $label[1], (string) $counts[$status]); ?>
  <?php endforeach; ?>
</div>

<form class="panel filter-bar" id="ticket-filters" method="get" action="/admin-support.php" role="search">
  <div class="form-field filter-search">
    <label class="visually-hidden" for="filter-q"><?= translated('common.search') ?></label>
    <input class="form-input form-input-small" id="filter-q" name="q" type="search" value="<?= escape_html($filters['search']) ?>"
           data-ar-placeholder="بحث برقم الطلب أو الموضوع أو اسم المحل أو السجل التجاري" data-en-placeholder="Search ticket number, subject, shop name or CR number"
           placeholder="<?= tx('بحث برقم الطلب أو الموضوع أو اسم المحل أو السجل التجاري', 'Search ticket number, subject, shop name or CR number') ?>">
  </div>
  <select class="form-input form-input-small" name="status" aria-label="<?= t('common.status') ?>" onchange="this.form.submit()">
    <option value="" data-ar="كل الحالات" data-en="All statuses"><?= tx('كل الحالات', 'All statuses') ?></option>
    <?php foreach (TICKET_STATUSES as $status): ?>
      <?php $label = get_translations()['tic.' . $status]; ?>
      <option value="<?= $status ?>" <?= $filters['status'] === $status ? 'selected' : '' ?>
              data-ar="<?= escape_html($label[0]) ?>" data-en="<?= escape_html($label[1]) ?>"><?= escape_html(tx($label[0], $label[1])) ?></option>
    <?php endforeach; ?>
  </select>
  <button type="submit" class="button button-outline button-small"><?= translated('common.filter') ?></button>
  <?php if ($has_filters): ?>
    <a class="button button-ghost button-small" href="/admin-support.php"><?= icon('x') ?><?= bilingual('مسح الفلاتر', 'Clear filters') ?></a>
  <?php endif; ?>
</form>

<?php if ($tickets === []): ?>
  <div class="panel">
    <?php if ($has_filters): ?>
      <?php render_empty_state('life-buoy', 'لا توجد طلبات مطابقة', 'No matching tickets',
          'لا توجد طلبات دعم تطابق البحث أو الحالة المختارة. جرّب مسح الفلاتر.', 'No support tickets match the search or the chosen status. Try clearing the filters.'); ?>
    <?php else: ?>
      <?php render_empty_state('life-buoy', 'لا توجد طلبات دعم بعد', 'No support tickets yet',
          'عندما ترسل المحلات طلبات دعم ستظهر هنا.', 'When shops send support requests, they will appear here.'); ?>
    <?php endif; ?>
  </div>
<?php else: ?>
  <div class="panel table-wrapper">
    <table class="data-table">
      <thead>
        <tr>
          <th><?= bilingual('رقم الطلب', 'Ticket') ?></th>
          <th><?= bilingual('المحل', 'Shop') ?></th>
          <th><?= translated('common.branch') ?></th>
          <th><?= bilingual('الموضوع', 'Subject') ?></th>
          <th><?= translated('common.status') ?></th>
          <th><?= bilingual('آخر تحديث', 'Last update') ?></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($tickets as $ticket): ?>
          <tr data-ticket-row="<?= (int) $ticket['id'] ?>">
            <td><a class="code-text" href="/admin-ticket.php?id=<?= (int) $ticket['id'] ?>"><?= ltr_text(ticket_reference((int) $ticket['id'])) ?></a></td>
            <td>
              <?= bilingual_field($ticket, 'shop_name', 'div', 'strong-text') ?>
              <div class="muted-text small-text"><?= ltr_text($ticket['cr_number']) ?></div>
            </td>
            <td><?= $ticket['branch_id'] !== null ? bilingual_field($ticket, 'branch_name') : '<span class="muted-text">—</span>' ?></td>
            <td><a href="/admin-ticket.php?id=<?= (int) $ticket['id'] ?>" dir="auto"><?= escape_html($ticket['subject']) ?></a></td>
            <td><?= status_badge('tic', $ticket['status']) ?></td>
            <td class="nowrap"><?= ltr_text(date('Y-m-d H:i', strtotime($ticket['updated_at']))) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
<?php
render_app_end();
