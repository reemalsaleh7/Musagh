<?php
/*
 * Platform administrator: one support ticket (FR28).
 * Ticket details, the full conversation (sender and time of each message), the reply form and
 * the status change. After saving, the page reloads with ?saved=reply or ?saved=status so the
 * success message stays visible. Sending is handled by assets/js/admin-ticket.js.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/support.php';

$account = require_capability_page('admin');
$ticket_id = ctype_digit((string) ($_GET['id'] ?? '')) ? (int) $_GET['id'] : 0;
$ticket = $ticket_id > 0 ? find_ticket_for_admin($ticket_id) : null;

if ($ticket === null) {
    http_response_code(404);
    render_app_start($account, '/admin-support.php', 'Support');
    echo '<div class="panel">';
    render_empty_state('life-buoy', 'الطلب غير موجود', 'Ticket not found', 'ربما أُدخل رقم خاطئ في الرابط.', 'The link may contain a wrong number.');
    echo '</div>';
    render_app_end();
    exit;
}

$messages = list_ticket_messages($ticket);
$screenshot_count = count_ticket_screenshots((int) $ticket['id']);
$allowed_statuses = ADMIN_TICKET_STATUS_CHANGES[$ticket['status']];
$saved = $_GET['saved'] ?? '';
$reference = ticket_reference((int) $ticket['id']);

render_app_start($account, '/admin-support.php', 'Ticket ' . $reference);
render_page_header('طلب الدعم ' . $reference, 'Support ticket ' . $reference, '', '',
    '<a class="button button-outline" href="/admin-support.php">' . translated('common.back') . '</a>');
?>

<?php if ($saved === 'reply' || $saved === 'status'): ?>
  <div class="note note-success" role="status">
    <?= icon('circle-check') ?>
    <?= $saved === 'reply'
        ? bilingual('تم إرسال الرد وحفظه.', 'The reply was sent and saved.', 'div')
        : bilingual('تم تحديث حالة الطلب.', 'The ticket status was updated.', 'div') ?>
  </div>
<?php endif; ?>

<div class="ticket-layout">
  <section class="panel details-panel">
    <div class="item-title-row">
      <h2 class="section-title" dir="auto"><?= escape_html($ticket['subject']) ?></h2>
      <?= status_badge('tic', $ticket['status']) ?>
    </div>
    <dl class="details-list">
      <div><dt><?= bilingual('رقم الطلب', 'Ticket') ?></dt><dd><?= ltr_text($reference) ?></dd></div>
      <div><dt><?= bilingual('الرقم المخزّن', 'Stored number') ?></dt><dd class="muted-text small-text"><?= ltr_text($ticket['ticket_number']) ?></dd></div>
      <div><dt><?= bilingual('المحل', 'Shop') ?></dt><dd><?= bilingual_field($ticket, 'shop_name') ?><div class="muted-text small-text"><?= ltr_text($ticket['cr_number']) ?></div></dd></div>
      <div><dt><?= translated('common.branch') ?></dt><dd><?= $ticket['branch_id'] !== null ? bilingual_field($ticket, 'branch_name') : '—' ?></dd></div>
      <div><dt><?= bilingual('أرسله', 'Sent by') ?></dt><dd><?= bilingual_field($ticket, 'opened_by_name') ?> (<?= translated('role.' . $ticket['opened_by_role']) ?>)</dd></div>
      <div><dt><?= bilingual('تاريخ الإرسال', 'Sent on') ?></dt><dd><?= ltr_text(date('Y-m-d H:i', strtotime($ticket['created_at']))) ?></dd></div>
      <div><dt><?= bilingual('آخر تحديث', 'Last update') ?></dt><dd><?= ltr_text(date('Y-m-d H:i', strtotime($ticket['updated_at']))) ?></dd></div>
      <?php if ($screenshot_count > 0): ?>
        <div><dt><?= bilingual('لقطات الشاشة', 'Screenshots') ?></dt>
          <dd><?= bilingual($screenshot_count . ' مرفقة (العرض غير متاح بعد)', $screenshot_count . ' attached (viewing not available yet)') ?></dd></div>
      <?php endif; ?>
    </dl>
  </section>

  <section class="panel ticket-conversation">
    <?= bilingual('المحادثة', 'Conversation', 'h2', 'section-title') ?>
    <ol class="conversation">
      <?php foreach ($messages as $message): ?>
        <li class="message <?= $message['sender_role'] === 'admin' ? 'message-admin' : 'message-shop' ?>">
          <div class="message-meta">
            <strong><?= bilingual_field($message, 'sender_name') ?></strong>
            <span class="muted-text">· <?= translated('role.' . $message['sender_role']) ?> ·</span>
            <span class="muted-text small-text"><?= ltr_text(date('Y-m-d H:i', strtotime($message['created_at']))) ?></span>
          </div>
          <!-- dir="auto": each message follows the language it is written in -->
          <p class="message-text" dir="auto"><?= nl2br(escape_html($message['message'])) ?></p>
        </li>
      <?php endforeach; ?>
    </ol>

    <?php if ($ticket['status'] === 'closed'): ?>
      <div class="note">
        <?= icon('info') ?>
        <?= bilingual('هذا الطلب مغلق، لذلك لا يمكن إضافة ردود أو تغيير حالته.', 'This ticket is closed, so no replies can be added and its status cannot change.', 'div') ?>
      </div>
    <?php else: ?>
      <form id="reply-form" class="reply-form" data-ticket-id="<?= (int) $ticket['id'] ?>" novalidate>
        <div class="form-field">
          <label class="form-label" for="reply-message"><?= bilingual('ردك', 'Your reply') ?></label>
          <textarea class="form-input form-textarea" id="reply-message" name="message" rows="4" maxlength="<?= MAX_SUPPORT_REPLY_LENGTH ?>" dir="auto" required></textarea>
          <p class="field-error" role="alert"></p>
        </div>
        <p class="muted-text small-text"><?= bilingual('إرسال الرد لا يغيّر حالة الطلب. لتغييرها استخدم "تغيير الحالة" أدناه.', 'Sending a reply does not change the ticket status. Use "Change status" below to change it.') ?></p>
        <div class="form-actions">
          <button type="submit" class="button button-primary"><?= bilingual('إرسال الرد', 'Send reply') ?></button>
        </div>
      </form>
    <?php endif; ?>

    <?php if ($allowed_statuses !== []): ?>
      <form id="status-form" class="status-form" data-ticket-id="<?= (int) $ticket['id'] ?>" novalidate>
        <div class="form-field">
          <label class="form-label" for="ticket-status"><?= bilingual('تغيير الحالة', 'Change status') ?></label>
          <select class="form-input" id="ticket-status" name="status">
            <?php foreach ($allowed_statuses as $status): ?>
              <?php $label = get_translations()['tic.' . $status]; ?>
              <option value="<?= $status ?>" data-ar="<?= escape_html($label[0]) ?>" data-en="<?= escape_html($label[1]) ?>"><?= escape_html(tx($label[0], $label[1])) ?></option>
            <?php endforeach; ?>
          </select>
          <p class="field-error" role="alert"></p>
        </div>
        <button type="submit" class="button button-outline"><?= bilingual('تحديث الحالة', 'Update status') ?></button>
      </form>
      <?php if (in_array('closed', $allowed_statuses, true)): ?>
        <p class="muted-text small-text"><?= bilingual('الإغلاق نهائي: لا ردود ولا تغيير للحالة بعده.', 'Closing is final: no replies or status changes afterwards.') ?></p>
      <?php endif; ?>
    <?php endif; ?>
  </section>
</div>
<?php
render_app_end(['/assets/js/admin-ticket.js']);
