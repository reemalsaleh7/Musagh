<?php
/*
 * Platform administrator: the support inbox (FR28).
 *
 * Two panes: the ticket list (status tabs with counts, search, sort, pages) and the selected conversation, where the
 * administrator replies and changes the status (admin-support.js). The URL keeps everything:
 *   ?q=  search (short reference TKT-000014, stored ticket number, subject, shop name, CR number)
 *   ?status=open|in_progress|resolved|closed   ?sort=updated|oldest|created   ?page=   ?ticket=<id> (the open conversation)
 * With JavaScript: ?partial=list answers the list and the tabs as JSON, ?partial=ticket the conversation pane.
 * admin-ticket.php?id=N opens this same page on ticket N. The shops' own support page (support.php) is separate.
 * Only real data is shown: no unread marks, priorities or response-time figures.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/views/support_inbox.php';

$account = require_capability_page('admin');

$filters = [
    'q' => mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 60),
    'status' => in_array($_GET['status'] ?? '', TICKET_STATUSES, true) ? $_GET['status'] : '',
    'sort' => in_array($_GET['sort'] ?? '', ['updated', 'oldest', 'created'], true) ? $_GET['sort'] : 'updated',
];
// admin-ticket.php sets $support_selected_ticket (already found); otherwise ?ticket=
$selected_ticket = $support_selected_ticket ?? null;
if ($selected_ticket === null && ctype_digit((string) ($_GET['ticket'] ?? ''))) {
    $selected_ticket = find_ticket_for_admin((int) $_GET['ticket']);
}
$selected_id = $selected_ticket !== null ? (int) $selected_ticket['id'] : null;
$saved = in_array($_GET['saved'] ?? '', ['reply', 'status'], true) ? $_GET['saved'] : '';

// The search applies to every tab, so the counts match what each tab will show
$matching = list_tickets_for_admin(['search' => $filters['q'], 'status' => null]);
$counts = array_fill_keys(TICKET_STATUSES, 0);
foreach ($matching as $ticket) {
    $counts[$ticket['status']]++;
}
$rows = $filters['status'] === '' ? $matching : array_values(array_filter($matching, fn ($t) => $t['status'] === $filters['status']));
if ($filters['sort'] !== 'updated') {   // the query already gives "latest update first"
    usort($rows, fn ($a, $b) => $filters['sort'] === 'oldest'
        ? [strtotime($a['updated_at']), $a['id']] <=> [strtotime($b['updated_at']), $b['id']]
        : [strtotime($b['created_at']), $b['id']] <=> [strtotime($a['created_at']), $a['id']]);
}
$per_page = 20;
$pages = max(1, (int) ceil(count($rows) / $per_page));
$page = min($pages, max(1, (int) ($_GET['page'] ?? 1)));
$page_rows = array_slice($rows, ($page - 1) * $per_page, $per_page);
$filtered = $filters['q'] !== '' || $filters['status'] !== '';

/** A link to this page with the current filters (and selection), changed by $changes. */
$link = function (array $changes = []) use ($filters, $page, $selected_id): string {
    $values = array_merge($filters, ['page' => $page, 'ticket' => $selected_id], $changes);
    if (array_key_exists('status', $changes) || array_key_exists('q', $changes) || array_key_exists('sort', $changes)) {
        $values['page'] = 1;
    }
    $query = http_build_query(array_filter($values, fn ($v, $k) => $v !== '' && $v !== null
        && !($k === 'sort' && $v === 'updated') && !($k === 'page' && (int) $v === 1), ARRAY_FILTER_USE_BOTH));
    return '/admin-support.php' . ($query === '' ? '' : '?' . $query);
};

$render_tabs = function () use ($counts, $filters, $link): void {
    $labels = get_translations();
    $tabs = ['' => ['الكل', 'All', array_sum($counts)]];
    foreach (TICKET_STATUSES as $status) {
        $tabs[$status] = [$labels['tic.' . $status][0], $labels['tic.' . $status][1], $counts[$status]];
    }
    echo '<nav class="status-tabs" aria-label="' . escape_html(tx('حالة الطلب', 'Ticket status')) . '">';
    foreach ($tabs as $value => [$ar, $en, $n]) {
        $current = $filters['status'] === $value;
        echo '<a class="status-tab' . ($value !== '' ? ' status-tab-' . $value : '') . '" href="' . escape_html($link(['status' => $value, 'ticket' => null])) . '" data-status-tab="' . $value . '"'
            . ($current ? ' aria-current="page"' : '') . '>' . bilingual($ar, $en) . ' <span class="status-tab-count num">' . $n . '</span></a>';
    }
    echo '</nav>';
};

// Instant updates (admin-support.js)
if (($_GET['partial'] ?? '') === 'list') {
    ob_start(); $render_tabs(); $tabs_html = ob_get_clean();
    ob_start(); render_support_list($page_rows, $selected_id, $link, $page, $pages, $filtered); $list_html = ob_get_clean();
    send_json(['tabs' => $tabs_html, 'list' => $list_html, 'count' => count($rows)]);
}
if (($_GET['partial'] ?? '') === 'ticket') {
    if ($selected_ticket === null && ($_GET['ticket'] ?? '') !== '') {
        send_json(['error' => 'NOT_FOUND'], 404);
    }
    ob_start(); render_support_conversation($selected_ticket, $saved, $link(['ticket' => null])); $html = ob_get_clean();
    send_json(['html' => $html, 'status' => $selected_ticket['status'] ?? null]);
}

$title_reference = $selected_id !== null ? ' · ' . ticket_reference($selected_id) : '';
if ($selected_ticket !== null) {   // viewing a conversation reads its notifications (this administrator only)
    require_once __DIR__ . '/../src/notifications.php';
    mark_ticket_notifications_read($account, (int) $selected_ticket['id']);
}
render_app_start($account, '/admin-support.php', 'Support' . $title_reference);
?>
<div class="admin-page support-inbox<?= $selected_id !== null ? ' has-selection' : '' ?>" id="support-inbox">
  <h1 class="page-title inbox-title"><?= bilingual('الدعم الفني', 'Support') ?></h1>
  <div class="inbox-panes">
    <section class="inbox-list-pane" aria-labelledby="inbox-list-title">
      <h2 class="visually-hidden" id="inbox-list-title"><?= bilingual('طلبات الدعم', 'Support tickets') ?></h2>
      <div id="status-tabs"><?php $render_tabs(); ?></div>
      <form class="inbox-tools" id="ticket-filters" method="get" action="/admin-support.php" role="search">
        <input type="hidden" name="status" value="<?= escape_html($filters['status']) ?>">
        <div class="inbox-search">
          <label class="visually-hidden" for="filter-q"><?= bilingual('بحث في الطلبات', 'Search tickets') ?></label>
          <?= icon('search', 'icon inbox-search-icon') ?>
          <input class="form-input form-input-small" id="filter-q" name="q" type="search" value="<?= escape_html($filters['q']) ?>" maxlength="60" autocomplete="off"
                 data-ar-placeholder="رقم الطلب أو الموضوع أو المحل أو السجل" data-en-placeholder="Ticket no., subject, shop or CR"
                 placeholder="<?= escape_html(tx('رقم الطلب أو الموضوع أو المحل أو السجل', 'Ticket no., subject, shop or CR')) ?>">
        </div>
        <label class="visually-hidden" for="filter-sort"><?= bilingual('الترتيب', 'Sort') ?></label>
        <select class="form-input form-input-small" id="filter-sort" name="sort">
          <?php foreach (['updated' => ['آخر تحديث', 'Latest update'], 'oldest' => ['الأقدم تحديثًا', 'Oldest update'], 'created' => ['الأحدث إرسالًا', 'Newest sent']] as $value => [$ar, $en]): ?>
            <option value="<?= $value ?>" data-ar="<?= $ar ?>" data-en="<?= $en ?>" <?= $filters['sort'] === $value ? 'selected' : '' ?>><?= tx($ar, $en) ?></option>
          <?php endforeach; ?>
        </select>
        <button type="submit" class="button button-outline button-small filter-submit"><?= translated('common.filter') ?></button>
      </form>
      <p class="admin-msg inbox-error" data-tone="error" id="inbox-error" role="alert" hidden><?= icon('circle-x', 'icon admin-msg-icon') ?>
        <span><?= bilingual('تعذّر التحديث. تحقق من الاتصال ثم حاول مرة أخرى.', 'Could not update. Check the connection and try again.') ?></span></p>
      <div class="inbox-list" id="inbox-list"><?php render_support_list($page_rows, $selected_id, $link, $page, $pages, $filtered); ?></div>
    </section>
    <section class="inbox-conversation-pane" id="conversation-pane" aria-live="polite" aria-busy="false">
      <?php render_support_conversation($selected_ticket, $saved, $link(['ticket' => null])); ?>
    </section>
  </div>
</div>
<?php
render_app_end(['/assets/js/admin-support.js']);
