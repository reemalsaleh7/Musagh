<?php
/*
 * Platform administrator's support inbox: the ticket list and the conversation pane.
 * Used by admin-support.php (the inbox, also as JSON pieces for the instant updates) and admin-ticket.php
 * (the same inbox opened on one ticket). Only data that exists is shown: no unread marks, priorities or
 * response-time figures. The status timeline comes from the activity log (support_status_changed).
 */

require_once __DIR__ . '/../support.php';
require_once __DIR__ . '/../support_attachments.php';

/** Date and time as written everywhere in the app (left-to-right inside Arabic). */
function support_time(string $time): string
{
    $text = date('Y-m-d H:i', strtotime($time));
    return '<time datetime="' . escape_html(date('c', strtotime($time))) . '">' . ltr_text($text) . '</time>';
}

/** Recorded status changes of a ticket, oldest first: [created_at, from, to, actor names]. */
function support_status_timeline(int $ticket_id): array
{
    $statement = get_database_connection()->prepare(
        "SELECT l.created_at, l.details, a.display_name_ar, a.display_name_en
           FROM activity_log l LEFT JOIN accounts a ON a.id = l.account_id
          WHERE l.record_type = 'support_ticket' AND l.record_id = :id AND l.action = 'support_status_changed'
          ORDER BY l.created_at, l.id"
    );
    $statement->execute(['id' => (string) $ticket_id]);
    $events = [];
    foreach ($statement->fetchAll() as $row) {
        // details end with "<old> → <new>" (set_ticket_status)
        if (preg_match('/(\w+) → (\w+)$/u', (string) $row['details'], $m) && in_array($m[1], TICKET_STATUSES, true) && in_array($m[2], TICKET_STATUSES, true)) {
            $events[] = ['created_at' => $row['created_at'], 'from' => $m[1], 'to' => $m[2],
                'name_ar' => (string) $row['display_name_ar'], 'name_en' => (string) $row['display_name_en']];
        }
    }
    return $events;
}

/** The list of tickets (one page) with its pagination. $link(array $changes) builds a URL keeping the filters. */
function render_support_list(array $rows, ?int $selected_id, callable $link, int $page, int $pages, bool $filtered): void
{
    if ($rows === []) {
        echo '<div class="inbox-empty">';
        if ($filtered) {
            render_empty_state('search', 'لا توجد طلبات مطابقة', 'No matching tickets', 'غيّر البحث أو الحالة.', 'Change the search or the status.');
        } else {
            render_empty_state('life-buoy', 'لا توجد طلبات دعم بعد', 'No support tickets yet', 'عندما ترسل المحلات طلبات دعم ستظهر هنا.', 'When shops send support requests, they will appear here.');
        }
        echo '</div>';
        return;
    }
    ?>
    <ul class="ticket-list" aria-label="<?= escape_html(tx('طلبات الدعم', 'Support tickets')) ?>">
      <?php foreach ($rows as $ticket): ?>
        <?php $id = (int) $ticket['id']; $is_selected = $id === $selected_id; ?>
        <li class="ticket-item<?= $is_selected ? ' is-selected' : '' ?>" data-ticket-row="<?= $id ?>">
          <a class="ticket-link" href="<?= escape_html($link(['ticket' => $id])) ?>" data-ticket-id="<?= $id ?>" <?= $is_selected ? 'aria-current="true"' : '' ?>>
            <span class="ticket-item-top">
              <span class="ticket-subject" dir="auto"><?= escape_html($ticket['subject']) ?></span>
              <?= status_badge('tic', $ticket['status']) ?>
            </span>
            <span class="ticket-item-meta">
              <?= bilingual_field($ticket, 'shop_name', 'span', 'ticket-shop') ?>
              <span class="ticket-ref"><?= ltr_text(ticket_reference($id)) ?></span>
              <span class="ticket-time"><?= support_time($ticket['updated_at']) ?></span>
            </span>
          </a>
        </li>
      <?php endforeach; ?>
    </ul>
    <?php if ($pages > 1): ?>
      <nav class="inbox-pagination" aria-label="<?= escape_html(tx('صفحات الطلبات', 'Ticket pages')) ?>">
        <?php if ($page > 1): ?><a class="button button-ghost button-small" data-page="<?= $page - 1 ?>" href="<?= escape_html($link(['page' => $page - 1])) ?>"><?= bilingual('السابق', 'Previous') ?></a><?php endif; ?>
        <span class="num"><?= bilingual('صفحة ' . $page . ' من ' . $pages, 'Page ' . $page . ' of ' . $pages) ?></span>
        <?php if ($page < $pages): ?><a class="button button-ghost button-small" data-page="<?= $page + 1 ?>" href="<?= escape_html($link(['page' => $page + 1])) ?>"><?= bilingual('التالي', 'Next') ?></a><?php endif; ?>
      </nav>
    <?php endif; ?>
    <?php
}

/**
 * The selected ticket: compact header, expandable details, the conversation (the description first, then the replies,
 * oldest first) with the recorded status changes between the messages, then the reply composer and the status action.
 * $ticket = null shows the empty state. $saved = 'reply' | 'status' shows the success note (after the server saved).
 */
function render_support_conversation(?array $ticket, string $saved, string $back_link): void
{
    if ($ticket === null) {
        ?>
        <div class="conversation-empty">
          <?= icon('life-buoy', 'icon conversation-empty-icon') ?>
          <p><?= bilingual('اختر طلبًا لعرض المحادثة', 'Select a request to view the conversation') ?></p>
        </div>
        <?php
        return;
    }
    $id = (int) $ticket['id'];
    $reference = ticket_reference($id);
    $messages = list_ticket_messages($ticket);
    $timeline = support_status_timeline($id);
    $screenshots = count_ticket_screenshots($id);
    $allowed = ADMIN_TICKET_STATUS_CHANGES[$ticket['status']];
    $labels = get_translations();
    // Messages and status changes in one time order
    $items = [];
    foreach ($messages as $i => $message) {
        $items[] = ['kind' => 'message', 'at' => strtotime($message['created_at']), 'order' => $i, 'data' => $message, 'first' => $i === 0];
    }
    foreach ($timeline as $i => $event) {
        $items[] = ['kind' => 'event', 'at' => strtotime($event['created_at']), 'order' => 1000 + $i, 'data' => $event];
    }
    usort($items, fn ($a, $b) => [$a['at'], $a['order']] <=> [$b['at'], $b['order']]);
    ?>
    <article class="conversation-pane-inner" data-ticket-id="<?= $id ?>" data-status="<?= escape_html($ticket['status']) ?>" aria-labelledby="conversation-title">
      <header class="conversation-header">
        <a class="button button-ghost button-small conversation-back" href="<?= escape_html($back_link) ?>" data-action="back-to-list"><?= icon('chevron-left', 'icon back-icon') ?><?= bilingual('الطلبات', 'Tickets') ?></a>
        <div class="conversation-title-row">
          <h2 class="conversation-title" id="conversation-title" tabindex="-1" dir="auto"><?= escape_html($ticket['subject']) ?></h2>
          <?= status_badge('tic', $ticket['status']) ?>
        </div>
        <p class="conversation-meta"><span class="ticket-ref"><?= ltr_text($reference) ?></span><span aria-hidden="true">·</span><?= bilingual_field($ticket, 'shop_name') ?></p>
        <details class="ticket-details">
          <summary><?= bilingual('تفاصيل الطلب', 'Ticket details') ?></summary>
          <dl class="ticket-details-list">
            <div><dt><?= bilingual('المحل', 'Shop') ?></dt><dd><?= bilingual_field($ticket, 'shop_name') ?></dd></div>
            <div><dt><?= bilingual('السجل التجاري', 'CR number') ?></dt><dd><?= ltr_text($ticket['cr_number']) ?></dd></div>
            <div><dt><?= translated('common.branch') ?></dt><dd><?= $ticket['branch_id'] !== null ? bilingual_field($ticket, 'branch_name') : '—' ?></dd></div>
            <div><dt><?= bilingual('أرسله', 'Sent by') ?></dt><dd><?= bilingual_field($ticket, 'opened_by_name') ?> (<?= translated('role.' . $ticket['opened_by_role']) ?>)</dd></div>
            <div><dt><?= bilingual('تاريخ الإرسال', 'Sent on') ?></dt><dd><?= support_time($ticket['created_at']) ?></dd></div>
            <div><dt><?= bilingual('آخر تحديث', 'Last update') ?></dt><dd><?= support_time($ticket['updated_at']) ?></dd></div>
            <div><dt><?= bilingual('الرقم المخزّن', 'Stored number') ?></dt><dd><?= ltr_text($ticket['ticket_number']) ?></dd></div>
            <?php if ($screenshots > 0): ?>
              <div><dt><?= bilingual('لقطات الشاشة', 'Screenshots') ?></dt>
                <dd><?php foreach (list_support_screenshots($id) as $screenshot): ?>
                  <a href="/support-screenshot.php?id=<?= (int) $screenshot['id'] ?>" target="_blank" rel="noopener noreferrer"><?= bilingual('عرض المرفق', 'View attachment') ?> #<?= (int) $screenshot['id'] ?></a>
                <?php endforeach; ?></dd></div>
            <?php endif; ?>
          </dl>
        </details>
      </header>

      <?php if ($saved === 'reply' || $saved === 'status'): ?>
        <p class="admin-msg conversation-note" data-tone="success" role="status"><?= icon('circle-check', 'icon admin-msg-icon') ?>
          <?= $saved === 'reply' ? bilingual('تم إرسال الرد وحفظه.', 'The reply was sent and saved.') : bilingual('تم تحديث حالة الطلب.', 'The ticket status was updated.') ?></p>
      <?php endif; ?>

      <ol class="conversation" aria-label="<?= escape_html(tx('المحادثة', 'Conversation')) ?>">
        <?php foreach ($items as $item): ?>
          <?php if ($item['kind'] === 'event'): ?>
            <?php $e = $item['data']; ?>
            <li class="timeline-event">
              <span><?= bilingual('تغيّرت الحالة', 'Status changed') ?>: <?= bilingual(...$labels['tic.' . $e['from']]) ?> <?= bilingual('←', '→', 'span', 'timeline-arrow') ?> <?= bilingual($labels['tic.' . $e['to']][0], $labels['tic.' . $e['to']][1], 'strong') ?></span>
              <span class="timeline-meta"><?= $e['name_ar'] . $e['name_en'] !== '' ? bilingual($e['name_ar'], $e['name_en']) . ' · ' : '' ?><?= support_time(date('c', $item['at'])) ?></span>
            </li>
          <?php else: ?>
            <?php $m = $item['data']; $from_admin = $m['sender_role'] === 'admin'; ?>
            <li class="message <?= $from_admin ? 'message-admin' : 'message-shop' ?>"<?= isset($m['id']) ? ' id="reply-' . (int) $m['id'] . '" tabindex="-1"' : '' ?>>
              <div class="message-meta">
                <strong><?= bilingual_field($m, 'sender_name') ?></strong>
                <span class="message-role"><?= $from_admin ? bilingual('دعم المنصة', 'Platform support') : bilingual('فريق المحل', 'Shop staff') ?> · <?= translated('role.' . $m['sender_role']) ?></span>
                <span class="message-time"><?= support_time($m['created_at']) ?></span>
              </div>
              <?php if ($item['first']): ?><span class="message-tag"><?= bilingual('الطلب الأصلي', 'Original request') ?></span><?php endif; ?>
              <p class="message-text" dir="auto"><?= nl2br(escape_html($m['message'])) ?></p>
            </li>
          <?php endif; ?>
        <?php endforeach; ?>
      </ol>

      <footer class="composer">
        <p class="admin-msg composer-message" id="composer-message" role="status" hidden></p>
        <?php if ($ticket['status'] === 'closed'): ?>
          <p class="closed-note"><?= icon('info') ?><?= bilingual('هذا الطلب مغلق: لا يمكن إضافة ردود أو تغيير حالته، لأن الإغلاق نهائي.',
              'This ticket is closed, so no replies can be added and its status cannot change: closing is final.') ?></p>
        <?php else: ?>
          <form id="reply-form" class="reply-form" data-ticket-id="<?= $id ?>" novalidate>
            <div class="form-field">
              <label class="visually-hidden" for="reply-message"><?= bilingual('ردك', 'Your reply') ?></label>
              <textarea class="form-input form-textarea" id="reply-message" name="message" rows="3" maxlength="<?= MAX_SUPPORT_REPLY_LENGTH ?>" dir="auto" required
                        placeholder="<?= escape_html(tx('اكتب ردك…', 'Write your reply…')) ?>" data-ar-placeholder="اكتب ردك…" data-en-placeholder="Write your reply…"
                        aria-describedby="reply-hint reply-error"></textarea>
              <p class="field-error" id="reply-error" role="alert"></p>
            </div>
            <div class="composer-row">
              <p class="composer-hint" id="reply-hint"><?= bilingual('الإرسال لا يغيّر حالة الطلب.', 'Sending does not change the status.') ?>
                <span class="composer-count num" id="reply-count" aria-hidden="true"></span></p>
              <button type="submit" class="button button-primary button-small" id="reply-send"><?= icon('send') ?><?= bilingual('إرسال', 'Send') ?></button>
            </div>
          </form>
        <?php endif; ?>
        <?php if ($allowed !== []): ?>
          <form id="status-form" class="status-form" data-ticket-id="<?= $id ?>" novalidate>
            <label class="status-label" for="ticket-status"><?= bilingual('تغيير الحالة إلى', 'Change status to') ?></label>
            <select class="form-input form-input-small" id="ticket-status" name="status">
              <?php foreach ($allowed as $status): ?>
                <?php [$st_ar, $st_en] = $labels['tic.' . $status]; ?>
                <option value="<?= $status ?>" data-ar="<?= escape_html($st_ar) ?>" data-en="<?= escape_html($st_en) ?>"><?= escape_html(tx($st_ar, $st_en)) ?></option>
              <?php endforeach; ?>
            </select>
            <button type="submit" class="button button-outline button-small" id="status-submit"><?= bilingual('تحديث الحالة', 'Update status') ?></button>
            <p class="field-error" role="alert"></p>
            <?php if (in_array('closed', $allowed, true)): ?>
              <p class="status-final-note" id="status-final-note" hidden><?= icon('info') ?><?= bilingual('الإغلاق نهائي: لا ردود ولا تغيير للحالة بعده. اضغط "تأكيد الإغلاق" للمتابعة.',
                  'Closing is final: no replies or status changes afterwards. Press "Confirm closing" to continue.') ?></p>
            <?php endif; ?>
          </form>
        <?php endif; ?>
      </footer>
    </article>
    <?php
}
