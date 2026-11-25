<?php
/*
 * Shop manager's support page (support.php for role "manager"), in the same inbox look as the branch and admin pages:
 * status tabs, a branch filter, the shop's tickets (own and branches'), the conversation with a reply box, and a
 * "new request" form (for the whole shop or one branch). Data and scope: src/support_manager.php; actions:
 * /api/support/manager.php (assets/js/support-manager.js). Status changes stay with platform support.
 *   ?status=  ?branch=<id>|0 (shop-wide)  ?page=  ?id=<ticket>  ?new=1
 */

require_once __DIR__ . '/app_shell.php';
require_once __DIR__ . '/../support_manager.php';
require_once __DIR__ . '/../dashboard.php';

function render_manager_support(array $account): void
{
    $shop_id = (int) $account['shop_id'];
    $branches = list_shop_branches($shop_id);
    $branch_ids = array_map(fn ($b) => (int) $b['id'], $branches);
    $status = in_array($_GET['status'] ?? '', TICKET_STATUSES, true) ? $_GET['status'] : null;
    $branch_raw = (string) ($_GET['branch'] ?? '');
    $branch = $branch_raw === '0' ? 0 : (ctype_digit($branch_raw) && in_array((int) $branch_raw, $branch_ids, true) ? (int) $branch_raw : null);
    $counts = count_manager_tickets($account, $branch);
    $total = $status === null ? array_sum($counts) : $counts[$status];
    $pages = max(1, (int) ceil($total / MANAGER_TICKETS_PER_PAGE));
    $page = min(max(1, (int) ($_GET['page'] ?? 1)), $pages);
    $tickets = list_manager_tickets($account, $status, $branch, $page);
    $detail = null;
    $missing = false;
    if (isset($_GET['id'])) {
        $detail = ctype_digit((string) $_GET['id']) ? find_manager_ticket($account, (int) $_GET['id']) : null;   // Shop's tickets only
        if ($detail === null) {
            http_response_code(404);
            $missing = true;
        } else {
            mark_ticket_notifications_read($account, (int) $detail['ticket']['id']);   // viewing the conversation reads its replies
        }
    }
    $selected_id = $detail ? (int) $detail['ticket']['id'] : null;
    $link = function (array $changes = []) use ($status, $branch, $page, $selected_id): string {
        $values = array_merge(['status' => $status, 'branch' => $branch, 'page' => $page, 'id' => $selected_id], $changes);
        $query = http_build_query(array_filter($values, fn ($v, $k) => $v !== null && $v !== '' && !($k === 'page' && (int) $v === 1), ARRAY_FILTER_USE_BOTH));
        return '/support.php' . ($query === '' ? '' : '?' . $query);
    };
    $labels = get_translations();
    $time = fn (string $value) => '<time datetime="' . escape_html(date('c', strtotime($value))) . '">' . ltr_text(date('Y-m-d H:i', strtotime($value))) . '</time>';
    $where = fn (array $row) => $row['branch_id'] === null ? bilingual('المحل', 'Shop-wide') : bilingual_field($row, 'branch_name');

    render_app_start($account, '/support.php', 'Support');
    ?>
    <div class="support-inbox shop-support manager-support<?= $selected_id !== null || $missing ? ' has-selection' : '' ?>">
      <h1 class="page-title inbox-title"><?= bilingual('الدعم الفني', 'Support') ?></h1>
      <div class="inbox-panes">
        <section class="inbox-list-pane" aria-labelledby="inbox-list-title">
          <h2 class="visually-hidden" id="inbox-list-title"><?= bilingual('طلبات المحل', 'Shop requests') ?></h2>
          <nav class="status-tabs" aria-label="<?= escape_html(tx('حالة الطلب', 'Request status')) ?>">
            <?php foreach (array_merge(['' => ['الكل', 'All', array_sum($counts)]], array_map(fn ($s) => [$labels['tic.' . $s][0], $labels['tic.' . $s][1], $counts[$s]], array_combine(TICKET_STATUSES, TICKET_STATUSES))) as $value => [$ar, $en, $n]): ?>
              <a class="status-tab" href="<?= escape_html($link(['status' => $value, 'page' => 1, 'id' => null])) ?>" <?= ($status ?? '') === $value ? 'aria-current="page"' : '' ?>><?= bilingual($ar, $en) ?> <span class="status-tab-count num"><?= $n ?></span></a>
            <?php endforeach; ?>
          </nav>
          <div class="inbox-tools">
            <form method="get" action="/support.php" class="inbox-branch-filter" data-auto-filter>
              <?php if ($status !== null): ?><input type="hidden" name="status" value="<?= escape_html($status) ?>"><?php endif; ?>
              <label class="visually-hidden" for="ms-branch-filter"><?= translated('common.branch') ?></label>
              <select class="form-input form-input-small" id="ms-branch-filter" name="branch">
                <option value="" data-ar="كل الطلبات" data-en="All requests"><?= tx('كل الطلبات', 'All requests') ?></option>
                <option value="0"<?= $branch === 0 ? ' selected' : '' ?> data-ar="طلبات المحل العامة" data-en="Shop-wide requests"><?= tx('طلبات المحل العامة', 'Shop-wide requests') ?></option>
                <?php foreach ($branches as $b): ?>
                  <option value="<?= (int) $b['id'] ?>"<?= $branch === (int) $b['id'] ? ' selected' : '' ?> data-ar="<?= escape_html($b['name_ar']) ?>" data-en="<?= escape_html($b['name_en']) ?>"><?= escape_html(tx($b['name_ar'], $b['name_en'])) ?></option>
                <?php endforeach; ?>
              </select>
              <noscript><button type="submit" class="button button-outline button-small"><?= translated('common.filter') ?></button></noscript>
            </form>
            <a class="button button-primary button-small shop-new-request" href="<?= escape_html($link(['id' => null, 'new' => 1])) ?>"><?= icon('plus') ?><?= bilingual('طلب جديد', 'New request') ?></a>
          </div>
          <div class="inbox-list">
            <?php if ($tickets === []): ?>
              <p class="list-empty"><?= $status === null ? bilingual('لا توجد طلبات بعد.', 'No requests yet.') : bilingual('لا توجد طلبات بهذه الحالة.', 'No requests with this status.') ?></p>
            <?php else: ?>
              <ul class="ticket-list">
                <?php foreach ($tickets as $ticket): ?>
                  <?php $is = (int) $ticket['id'] === $selected_id; ?>
                  <li class="ticket-item<?= $is ? ' is-selected' : '' ?>" data-ticket-row="<?= (int) $ticket['id'] ?>">
                    <a class="ticket-link" href="<?= escape_html($link(['id' => (int) $ticket['id']])) ?>" <?= $is ? 'aria-current="true"' : '' ?>>
                      <span class="ticket-item-top"><span class="ticket-subject" dir="auto"><?= escape_html($ticket['subject']) ?></span><?= status_badge('tic', $ticket['status']) ?></span>
                      <span class="ticket-item-meta"><span><?= $where($ticket) ?></span><span class="ticket-ref"><?= ltr_text($ticket['ticket_number']) ?></span><span class="ticket-time"><?= $time($ticket['updated_at']) ?></span></span>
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
                <p class="conversation-meta"><span class="ticket-ref"><?= ltr_text($t['ticket_number']) ?></span><span aria-hidden="true">·</span><?= $where($t) ?><span aria-hidden="true">·</span><?= bilingual('أُرسل', 'Sent') ?> <?= $time($t['created_at']) ?></p>
              </header>
              <?php if (($_GET['created'] ?? '') === '1'): ?>
                <p class="msg conversation-note" data-tone="success"><?= bilingual('تم إرسال طلب الدعم.', 'The support request was sent.') ?></p>
              <?php endif; ?>
              <ol class="conversation" aria-label="<?= escape_html(tx('المحادثة', 'Conversation')) ?>">
                <li class="message message-shop">
                  <div class="message-meta"><strong><?= bilingual_field($t, 'opened_by_name') ?></strong><span class="message-role"><?= translated('role.' . $t['opened_by_role']) ?></span>
                    <span class="message-time"><?= $time($t['created_at']) ?></span></div>
                  <span class="message-tag"><?= bilingual('الطلب الأصلي', 'Original request') ?></span>
                  <p class="message-text" dir="auto"><?= nl2br(escape_html($t['description'])) ?></p>
                </li>
                <?php foreach ($detail['replies'] as $reply): ?>
                  <?php $from_admin = $reply['sender_role'] === 'admin'; ?>
                  <li class="message <?= $from_admin ? 'message-admin' : 'message-shop' ?>" id="reply-<?= (int) $reply['id'] ?>" tabindex="-1">
                    <div class="message-meta"><strong><?= $from_admin ? bilingual('دعم المنصة', 'Platform support') : bilingual_field($reply, 'sender_name') ?></strong>
                      <?php if (!$from_admin): ?><span class="message-role"><?= translated('role.' . $reply['sender_role']) ?></span><?php endif; ?>
                      <span class="message-time"><?= $time($reply['created_at']) ?></span></div>
                    <p class="message-text" dir="auto"><?= nl2br(escape_html($reply['message'])) ?></p>
                  </li>
                <?php endforeach; ?>
              </ol>
              <footer class="composer">
                <?php if ($t['status'] === 'closed'): ?>
                  <p class="closed-note"><?= icon('info') ?><?= bilingual('هذا الطلب مغلق. لمشكلة جديدة أرسل طلبًا جديدًا.', 'This request is closed. For a new problem, send a new request.') ?></p>
                <?php else: ?>
                  <form class="manager-reply" id="manager-reply" data-ticket-id="<?= (int) $t['id'] ?>" novalidate>
                    <div class="form-field"><label class="form-label" for="mr-message"><?= bilingual('ردّك', 'Your reply') ?></label>
                      <textarea class="form-input form-textarea" id="mr-message" name="message" required maxlength="<?= SUPPORT_TEXT_MAX ?>" rows="3" dir="auto"></textarea>
                      <p class="field-error" role="alert"></p></div>
                    <p class="msg" data-tone="" role="status" id="mr-status"></p>
                    <div class="composer-row"><p class="composer-hint"><?= bilingual('يصل ردّك إلى دعم المنصة. الحالة يغيّرها دعم المنصة.', 'Your reply goes to platform support; platform support changes the status.') ?></p>
                      <button type="submit" class="button button-primary button-small"><?= icon('send') ?><?= bilingual('إرسال الرد', 'Send reply') ?></button></div>
                  </form>
                <?php endif; ?>
              </footer>
            </article>
          <?php else: ?>
            <form class="new-request" id="manager-new-request" novalidate>
              <h2 class="section-title"><?= bilingual('طلب دعم جديد', 'New support request') ?></h2>
              <div class="form-field"><label class="form-label" for="ns-branch"><?= bilingual('يخص', 'About') ?></label>
                <select class="form-input" id="ns-branch" name="branch_id">
                  <option value="" data-ar="المحل كله" data-en="The whole shop"><?= tx('المحل كله', 'The whole shop') ?></option>
                  <?php foreach ($branches as $b): ?><option value="<?= (int) $b['id'] ?>" data-ar="<?= escape_html($b['name_ar']) ?>" data-en="<?= escape_html($b['name_en']) ?>"><?= escape_html(tx($b['name_ar'], $b['name_en'])) ?></option><?php endforeach; ?>
                </select><p class="field-error" role="alert"></p></div>
              <div class="form-field"><label class="form-label" for="ns-subject"><?= bilingual('الموضوع', 'Subject') ?></label>
                <input class="form-input" id="ns-subject" name="subject" required maxlength="<?= SUPPORT_SUBJECT_MAX ?>" dir="auto"
                  value="<?= escape_html(mb_substr(is_string($_GET['subject'] ?? null) ? trim($_GET['subject']) : '', 0, SUPPORT_SUBJECT_MAX)) ?>"><p class="field-error" role="alert"></p></div>
              <div class="form-field"><label class="form-label" for="ns-description"><?= bilingual('وصف المشكلة', 'Problem description') ?></label>
                <textarea class="form-input form-textarea" id="ns-description" name="description" required maxlength="<?= SUPPORT_TEXT_MAX ?>" rows="6" dir="auto"
                          placeholder="<?= escape_html(tx('ماذا حدث؟ وما الخطوات التي سبقت المشكلة؟', 'What happened, and what were the steps before it?')) ?>"></textarea><p class="field-error" role="alert"></p></div>
              <p class="msg" data-tone="" role="status" id="ns-status"></p>
              <div class="composer-row"><p class="composer-hint"><?= bilingual('يصل الطلب إلى دعم المنصة.', 'The request goes to platform support.') ?></p>
                <button type="submit" class="button button-primary button-small"><?= icon('send') ?><?= bilingual('إرسال الطلب', 'Send request') ?></button></div>
            </form>
          <?php endif; ?>
        </section>
      </div>
    </div>
    <?php
    render_app_end(['/assets/js/support-manager.js', '/assets/js/list-filters.js']);
}
