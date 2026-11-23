<?php
/*
 * Support requests of a branch account, in the same inbox look as the platform administrator's support page.
 * Access is unchanged: only branch accounts with "use_support" (employee_page), only their own tickets
 * (src/support_shop.php, employee_support_detail). Branch accounts create requests, read the replies and answer on
 * their own open requests (employee_support_reply); they have no status action. Platform support answers from admin-support.php.
 *   ?status=  open|in_progress|resolved|closed   ?page=   ?id=<ticket> (the open conversation)   ?new=1 (new request)
 */
require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/views/employee_views.php';
require_once __DIR__ . '/../src/support_shop.php';
require_once __DIR__ . '/../src/support_attachments.php';

// Shop manager: every ticket of the shop (own and branches'), new requests and replies (src/views/support_manager_view.php)
$viewer = require_capability_page('use_support');
if ($viewer['role'] === 'manager') {
    require_once __DIR__ . '/../src/views/support_manager_view.php';
    render_manager_support($viewer);
    return;
}
$actor = employee_page('use_support', '/support.php', 'nav.support');
$status = in_array($_GET['status'] ?? '', TICKET_STATUSES, true) ? $_GET['status'] : null;
$page = max(1, (int) ($_GET['page'] ?? 1));
$counts = count_branch_tickets($actor);
$total = $status === null ? array_sum($counts) : $counts[$status];
$pages = max(1, (int) ceil($total / SHOP_TICKETS_PER_PAGE));
$page = min($page, $pages);
$tickets = list_branch_tickets($actor, $status, $page);
$detail = null;
$missing = false;
if (isset($_GET['id'])) {
    try {
        $detail = employee_support_detail($actor, employee_id($_GET['id']));   // Own ticket only (server-checked)
        require_once __DIR__ . '/../src/notifications.php';
        mark_ticket_notifications_read($actor, (int) $detail['ticket']['id']);
    } catch (EmployeeWorkflowError $error) {
        http_response_code($error->http_status);
        $missing = true;
    }
}
$selected_id = $detail ? (int) $detail['ticket']['id'] : null;
$link = function (array $changes = []) use ($status, $page, $selected_id): string {
    $values = array_merge(['status' => $status, 'page' => $page, 'id' => $selected_id], $changes);
    $query = http_build_query(array_filter($values, fn ($v, $k) => $v !== null && $v !== '' && !($k === 'page' && (int) $v === 1), ARRAY_FILTER_USE_BOTH));
    return '/support.php' . ($query === '' ? '' : '?' . $query);
};
$labels = get_translations();
$time = fn (string $value) => '<time datetime="' . escape_html(date('c', strtotime($value))) . '">' . ltr_text(date('Y-m-d H:i', strtotime($value))) . '</time>';

render_app_start($actor, '/support.php', 'Support');
?>
<div class="support-inbox shop-support<?= $selected_id !== null || $missing ? ' has-selection' : '' ?>">
  <h1 class="page-title inbox-title"><?= bilingual('الدعم الفني', 'Support') ?></h1>
  <div class="inbox-panes">
    <section class="inbox-list-pane" aria-labelledby="inbox-list-title">
      <h2 class="visually-hidden" id="inbox-list-title"><?= bilingual('طلباتي', 'My requests') ?></h2>
      <nav class="status-tabs" aria-label="<?= escape_html(tx('حالة الطلب', 'Request status')) ?>">
        <?php foreach (array_merge(['' => ['الكل', 'All', array_sum($counts)]], array_map(fn ($s) => [$labels['tic.' . $s][0], $labels['tic.' . $s][1], $counts[$s]], array_combine(TICKET_STATUSES, TICKET_STATUSES))) as $value => [$ar, $en, $n]): ?>
          <a class="status-tab" href="<?= escape_html($link(['status' => $value, 'page' => 1, 'id' => null])) ?>" <?= ($status ?? '') === $value ? 'aria-current="page"' : '' ?>><?= bilingual($ar, $en) ?> <span class="status-tab-count num"><?= $n ?></span></a>
        <?php endforeach; ?>
      </nav>
      <div class="inbox-tools">
        <a class="button button-primary button-small shop-new-request" href="<?= escape_html($link(['id' => null, 'new' => 1])) ?>"><?= icon('plus') ?><?= bilingual('طلب جديد', 'New request') ?></a>
      </div>
      <div class="inbox-list">
        <?php if ($tickets === []): ?>
          <div class="inbox-empty"><?php render_empty_state('life-buoy', $status === null ? 'لا توجد طلبات بعد' : 'لا توجد طلبات بهذه الحالة', $status === null ? 'No requests yet' : 'No requests with this status',
              'أرسل طلبًا جديدًا عند وجود مشكلة.', 'Send a new request when something does not work.'); ?></div>
        <?php else: ?>
          <ul class="ticket-list">
            <?php foreach ($tickets as $ticket): ?>
              <?php $is = (int) $ticket['id'] === $selected_id; ?>
              <li class="ticket-item<?= $is ? ' is-selected' : '' ?>" data-ticket-row="<?= (int) $ticket['id'] ?>">
                <a class="ticket-link" href="<?= escape_html($link(['id' => (int) $ticket['id']])) ?>" <?= $is ? 'aria-current="true"' : '' ?>>
                  <span class="ticket-item-top"><span class="ticket-subject" dir="auto"><?= escape_html($ticket['subject']) ?></span><?= status_badge('tic', $ticket['status']) ?></span>
                  <span class="ticket-item-meta"><span class="ticket-ref"><?= ltr_text($ticket['ticket_number']) ?></span><span class="ticket-time"><?= $time($ticket['updated_at']) ?></span></span>
                </a>
              </li>
            <?php endforeach; ?>
          </ul>
          <?php if ($pages > 1): ?>
            <nav class="inbox-pagination" aria-label="<?= escape_html(tx('الصفحات', 'Pages')) ?>">
              <?php if ($page > 1): ?><a class="button button-ghost button-small" href="<?= escape_html($link(['page' => $page - 1, 'id' => null])) ?>"><?= bilingual('السابق', 'Previous') ?></a><?php endif; ?>
              <span class="num"><?= bilingual('صفحة ' . $page . ' من ' . $pages, 'Page ' . $page . ' of ' . $pages) ?></span>
              <?php if ($page < $pages): ?><a class="button button-ghost button-small" href="<?= escape_html($link(['page' => $page + 1, 'id' => null])) ?>"><?= bilingual('التالي', 'Next') ?></a><?php endif; ?>
            </nav>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </section>

    <section class="inbox-conversation-pane">
      <?php if ($missing): ?>
        <div class="conversation-empty">
          <?= icon('life-buoy', 'icon conversation-empty-icon') ?>
          <p class="msg" data-tone="error"><?= bilingual('الطلب غير متاح لهذا الحساب.', 'Request unavailable for this account.') ?></p>
          <a class="button button-outline button-small" href="<?= escape_html($link(['id' => null])) ?>"><?= bilingual('العودة إلى الطلبات', 'Back to requests') ?></a>
        </div>
      <?php elseif ($detail): ?>
        <?php $t = $detail['ticket']; ?>
        <article class="conversation-pane-inner" data-ticket-id="<?= (int) $t['id'] ?>">
          <header class="conversation-header">
            <a class="button button-ghost button-small conversation-back" href="<?= escape_html($link(['id' => null])) ?>"><?= icon('chevron-left', 'icon back-icon') ?><?= bilingual('الطلبات', 'Requests') ?></a>
            <div class="conversation-title-row"><h2 class="conversation-title" dir="auto"><?= escape_html($t['subject']) ?></h2><?= status_badge('tic', $t['status']) ?></div>
            <p class="conversation-meta"><span class="ticket-ref"><?= ltr_text($t['ticket_number']) ?></span><span aria-hidden="true">·</span><?= bilingual('أُرسل', 'Sent') ?> <?= $time($t['created_at']) ?></p>
          </header>
          <?php if (($_GET['created'] ?? '') === '1'): ?>
            <p class="msg conversation-note" data-tone="success"><?= bilingual('تم إرسال طلب الدعم.', 'The support request was sent.') ?></p>
          <?php endif; ?>
          <ol class="conversation" aria-label="<?= escape_html(tx('المحادثة', 'Conversation')) ?>">
            <li class="message message-shop">
              <div class="message-meta"><strong><?= bilingual_field($actor, 'display_name') ?></strong><span class="message-role"><?= bilingual('فريق المحل', 'Shop staff') ?></span>
                <span class="message-time"><?= $time($t['created_at']) ?></span></div>
              <span class="message-tag"><?= bilingual('الطلب الأصلي', 'Original request') ?></span>
              <p class="message-text" dir="auto"><?= nl2br(escape_html($t['description'])) ?></p>
            </li>
            <?php foreach ($detail['replies'] as $reply): ?>
              <?php $from_admin = $reply['role'] === 'admin'; ?>
              <li class="message <?= $from_admin ? 'message-admin' : 'message-shop' ?>" id="reply-<?= (int) $reply['id'] ?>" tabindex="-1">
                <div class="message-meta"><strong><?= $from_admin ? bilingual('دعم المنصة', 'Platform support') : bilingual('فريق المحل', 'Shop staff') ?></strong>
                  <span class="message-time"><?= $time($reply['created_at']) ?></span></div>
                <p class="message-text" dir="auto"><?= nl2br(escape_html($reply['message'])) ?></p>
              </li>
            <?php endforeach; ?>
          </ol>
          <?php $screenshots = list_support_screenshots((int) $t['id']); ?>
          <?php if ($screenshots !== []): ?>
            <section aria-labelledby="branch-attachments-title">
              <h3 class="section-title" id="branch-attachments-title"><?= bilingual('المرفقات', 'Attachments') ?></h3>
              <ul>
                <?php foreach ($screenshots as $screenshot): ?>
                  <li><a href="/support-screenshot.php?id=<?= (int) $screenshot['id'] ?>" target="_blank" rel="noopener noreferrer"><?= bilingual('عرض لقطة الشاشة', 'View screenshot') ?> · <?= employee_time($screenshot['uploaded_at']) ?></a></li>
                <?php endforeach; ?>
              </ul>
            </section>
          <?php endif; ?>
          <footer class="composer">
            <?php if ($t['status'] === 'closed'): ?>
              <p class="closed-note"><?= icon('info') ?><?= bilingual('هذا الطلب مغلق. لمشكلة جديدة أرسل طلبًا جديدًا.', 'This request is closed. For a new problem, send a new request.') ?></p>
            <?php else: ?>
              <?php // Answer platform support on this request (own ticket, server-checked); support and the shop's managers are notified ?>
              <form class="employee-operation branch-reply" data-operation="support_reply" novalidate>
                <input type="hidden" name="ticket_id" value="<?= (int) $t['id'] ?>">
                <div class="form-field"><label class="form-label" for="br-message"><?= bilingual('ردّك', 'Your reply') ?></label>
                  <textarea class="form-input form-textarea" id="br-message" name="message" required maxlength="2000" rows="3" dir="auto"></textarea></div>
                <div class="composer-row"><p class="composer-hint"><?= bilingual('يصل ردّك إلى دعم المنصة ومدير المحل.', 'Your reply goes to platform support and the shop manager.') ?></p>
                  <button type="submit" class="button button-primary button-small"><?= icon('send') ?><?= bilingual('إرسال الرد', 'Send reply') ?></button></div>
              </form>
              <details>
                <summary><?= bilingual('إرفاق لقطة شاشة', 'Attach screenshot') ?></summary>
                <form id="support-screenshot-form" data-ticket-id="<?= (int) $t['id'] ?>">
                  <label class="form-label" for="branch-screenshot"><?= bilingual('JPEG / PNG / WebP، حتى 3 MB', 'JPEG / PNG / WebP, up to 3 MB') ?></label>
                  <input class="form-input" id="branch-screenshot" type="file" name="screenshot" accept="image/jpeg,image/png,image/webp" required>
                  <button type="submit" class="button button-outline button-small"><?= bilingual('إرفاق', 'Attach') ?></button>
                </form>
              </details>
            <?php endif; ?>
          </footer>
        </article>
      <?php else: ?>
        <?php // No request open: the "new request" composer ?>
        <form class="new-request employee-operation" data-operation="support_create" novalidate>
          <h2 class="section-title"><?= bilingual('طلب دعم جديد', 'New support request') ?></h2>
          <div class="form-field"><label class="form-label" for="ns-subject"><?= bilingual('الموضوع', 'Subject') ?></label>
            <input class="form-input" id="ns-subject" name="subject" required maxlength="200" dir="auto"></div>
          <div class="form-field"><label class="form-label" for="ns-description"><?= bilingual('وصف المشكلة', 'Problem description') ?></label>
            <textarea class="form-input form-textarea" id="ns-description" name="description" required maxlength="5000" rows="6" dir="auto"
                      placeholder="<?= escape_html(tx('ماذا حدث؟ وما الخطوات التي سبقت المشكلة؟', 'What happened, and what were the steps before it?')) ?>"></textarea></div>
          <div class="composer-row"><p class="composer-hint"><?= bilingual('يصل الطلب إلى دعم المنصة.', 'The request goes to platform support.') ?></p>
            <button type="submit" class="button button-primary button-small"><?= icon('send') ?><?= bilingual('إرسال الطلب', 'Send request') ?></button></div>
        </form>
      <?php endif; ?>
    </section>
  </div>
</div>
<?php render_app_end(['/assets/js/employee-workflows.js', '/assets/js/support-attachments.js']); ?>
