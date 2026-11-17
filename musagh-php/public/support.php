<?php
require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/views/employee_views.php';
$account = employee_page('use_support', '/support.php', 'nav.support');
$list = employee_records($account, 'support', (int) ($_GET['page'] ?? 1));
$detail = null;
if (isset($_GET['id'])) {
    try { $detail = employee_support_detail($account, employee_id($_GET['id'])); }
    catch (EmployeeWorkflowError $error) { http_response_code($error->http_status); }
}
render_app_start($account, '/support.php', 'Support');
render_page_header('طلبات الدعم', 'Support requests');
?>
<form class="panel employee-operation" data-operation="support_create">
  <?php employee_input('subject', 'الموضوع', 'Subject', 'text', true); ?>
  <label class="form-label"><?= bilingual('وصف المشكلة', 'Problem description') ?><textarea class="form-input" name="description" required maxlength="5000"></textarea></label>
  <?php employee_submit('إرسال طلب الدعم', 'Submit support request'); ?>
</form>
<?php if (isset($_GET['id']) && !$detail): ?><p class="panel"><?= bilingual('الطلب غير متاح لهذا الحساب.', 'Request unavailable for this account.') ?></p><?php endif; ?>
<?php if ($detail): ?><section class="panel">
  <h2><?= escape_html($detail['ticket']['ticket_number'] . ' · ' . $detail['ticket']['subject']) ?></h2>
  <p><?= status_badge('tkt', $detail['ticket']['status']) ?></p><p style="white-space:pre-wrap"><?= escape_html($detail['ticket']['description']) ?></p>
  <?php foreach ($detail['replies'] as $reply): ?><article><p><?= employee_time($reply['created_at']) ?></p><p style="white-space:pre-wrap"><?= escape_html($reply['message']) ?></p></article><?php endforeach; ?>
</section><?php endif; ?>
<section class="panel"><table class="data-table"><thead><tr><th><?= bilingual('الطلب', 'Request') ?></th><th><?= translated('common.status') ?></th><th><?= bilingual('التاريخ', 'Date') ?></th></tr></thead><tbody>
<?php foreach ($list['rows'] as $ticket): ?><tr><td><a href="/support.php?id=<?= (int) $ticket['id'] ?>"><?= escape_html($ticket['ticket_number'] . ' · ' . $ticket['subject']) ?></a></td>
<td><?= status_badge('tkt', $ticket['status']) ?></td><td><?= employee_time($ticket['created_at']) ?></td></tr><?php endforeach; ?>
</tbody></table><?php employee_empty($list); employee_pagination($list); ?></section>
<?php render_app_end(['/assets/js/employee-workflows.js']); ?>
