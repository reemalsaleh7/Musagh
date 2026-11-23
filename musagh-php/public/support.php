<?php
require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/views/employee_views.php';
require_once __DIR__ . '/../src/support_attachments.php';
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
  <?php foreach (list_support_screenshots((int) $detail['ticket']['id']) as $screenshot): ?>
    <p><a href="/support-screenshot.php?id=<?= (int) $screenshot['id'] ?>" target="_blank" rel="noopener noreferrer"><?= bilingual('عرض لقطة الشاشة', 'View screenshot') ?> · <?= employee_time($screenshot['uploaded_at']) ?></a></p>
  <?php endforeach; ?>
  <?php if ($detail['ticket']['status'] !== 'closed'): ?>
    <form class="employee-operation" data-operation="support_reply">
      <input type="hidden" name="ticket_id" value="<?= (int) $detail['ticket']['id'] ?>">
      <label><?= bilingual('ردك', 'Your reply') ?><textarea class="form-input" name="message" required maxlength="2000" dir="auto"></textarea></label>
      <?php employee_submit('إرسال الرد', 'Send reply'); ?>
    </form>
    <form id="support-screenshot-form" data-ticket-id="<?= (int) $detail['ticket']['id'] ?>">
      <label><?= bilingual('إرفاق لقطة شاشة (JPEG / PNG / WebP، حتى 3 MB)', 'Attach screenshot (JPEG / PNG / WebP, up to 3 MB)') ?>
        <input class="form-input" type="file" name="screenshot" accept="image/jpeg,image/png,image/webp" required></label>
      <button type="submit" class="button button-outline"><?= bilingual('إرفاق', 'Attach') ?></button>
    </form>
  <?php else: ?><p><?= bilingual('هذا الطلب مغلق ولا يقبل ردودًا أو مرفقات جديدة.', 'This ticket is closed to new replies and attachments.') ?></p><?php endif; ?>
</section><?php endif; ?>
<section class="panel"><table class="data-table"><thead><tr><th><?= bilingual('الطلب', 'Request') ?></th><th><?= translated('common.status') ?></th><th><?= bilingual('التاريخ', 'Date') ?></th></tr></thead><tbody>
<?php foreach ($list['rows'] as $ticket): ?><tr><td><a href="/support.php?id=<?= (int) $ticket['id'] ?>"><?= escape_html($ticket['ticket_number'] . ' · ' . $ticket['subject']) ?></a></td>
<td><?= status_badge('tkt', $ticket['status']) ?></td><td><?= employee_time($ticket['created_at']) ?></td></tr><?php endforeach; ?>
</tbody></table><?php employee_empty($list); employee_pagination($list); ?></section>
<?php render_app_end(['/assets/js/employee-workflows.js', '/assets/js/support-attachments.js']); ?>
