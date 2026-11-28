<?php
/*
 * Shop manager approvals (capability 'approve', manager only): discount requests, return requests,
 * transfer issues and items waiting for inspection, with the decision history.
 *
 * - Filters (GET): type, branch (the shop's own only), status (pending by default / decided / all).
 * - Decisions are sent by assets/js/approvals.js to /api/approvals/*.php (POST + CSRF token); the
 *   server checks everything again (src/approvals.php).
 * - Requests are created by the branch modules; this page never creates one.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/branch_scope.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/dashboard.php';
require_once __DIR__ . '/../src/approvals.php';

$account = require_capability_page('approve');
$shop_id = (int) $account['shop_id'];
$branches = list_shop_branches($shop_id);
$filters = read_approval_filters($_GET, $branches);
$pending = count_pending_approvals($shop_id);
$show = fn (string $type) => $filters['type'] === null || $filters['type'] === $type;

const APPROVAL_TYPE_LABELS = [
    'discount'   => ['طلبات الخصم', 'Discount requests'],
    'return'     => ['طلبات المرتجعات', 'Return requests'],
    'transfer'   => ['مشكلات التحويل', 'Transfer issues'],
    'inspection' => ['قطع بانتظار الفحص', 'Items awaiting inspection'],
];

const ITEM_CONDITION_LABELS = [
    'good'             => ['سليمة', 'Good'],
    'damaged'          => ['تالفة', 'Damaged'],
    'needs_inspection' => ['تحتاج فحصًا', 'Needs inspection'],
];

function person_html(array $row, string $prefix): string
{
    return ($row[$prefix . '_name_en'] ?? null) === null ? '—' : bilingual_field($row, $prefix . '_name');
}

function money_text(int $fils): string
{
    return '<span class="ltr num">' . format_fils_as_bhd_display($fils) . '</span> ' . bilingual('د.ب', 'BHD');
}

function grams_text(int $mg): string
{
    return '<span class="ltr num">' . format_mg_as_grams($mg) . '</span> ' . bilingual('غ', 'g');
}

function option_tag(string $value, bool $selected, string $label_ar, string $label_en): string
{
    return '<option value="' . escape_html($value) . '"' . ($selected ? ' selected' : '') . ' data-ar="' . escape_html($label_ar)
        . '" data-en="' . escape_html($label_en) . '">' . escape_html(tx($label_ar, $label_en)) . '</option>';
}

/** The decision form (approve / reject with a reason). $reason_rule: 'reject' (needed to reject) or 'always'. */
function render_decision_form(string $endpoint, string $id_field, int $id, string $reason_rule, bool $can_approve): void
{
    $label = $reason_rule === 'always' ? ['السبب (مطلوب)', 'Reason (required)'] : ['السبب (مطلوب عند الرفض)', 'Reason (required to reject)'];
    $field_id = 'reason-' . $id_field . '-' . $id;
    ?>
    <form class="approval-form no-print" data-endpoint="<?= $endpoint ?>" data-id-field="<?= $id_field ?>" data-id="<?= $id ?>"
          data-reason-rule="<?= $reason_rule ?>" novalidate>
      <?php // A reason only needed to reject opens when "Reject" is chosen (the first click shows the field, the next one sends) ?>
      <div class="approval-reason-wrap"<?= $reason_rule === 'reject' ? ' hidden' : '' ?>>
        <label class="form-label" for="<?= $field_id ?>"><?= bilingual($label[0], $label[1]) ?></label>
        <textarea class="form-input approval-reason" id="<?= $field_id ?>" name="reason" rows="2" maxlength="<?= APPROVAL_REASON_MAX_LENGTH ?>"></textarea>
      </div>
      <p class="field-error approval-error" role="alert"></p>
      <div class="approval-actions">
        <button type="submit" class="button button-primary button-small" name="decision" value="approve"<?= $can_approve ? '' : ' disabled' ?>>
          <?= icon('check') ?><?= translated('common.approve') ?>
        </button>
        <button type="submit" class="button button-outline button-small approval-reject" name="decision" value="reject">
          <?= icon('x') ?><?= translated('common.reject') ?>
        </button>
      </div>
    </form>
    <?php
}

/** Who decided, when, and why (for decided requests). */
function render_decision_summary(array $row, ?string $time, ?string $reason): void
{
    ?>
    <p class="approval-decision small-text">
      <?= bilingual('القرار:', 'Decision:') ?> <?= person_html($row, 'decider') ?> · <?= format_date_time($time) ?>
      <?php if ($reason !== null && $reason !== ''): ?><br><?= bilingual('السبب:', 'Reason:') ?> <span class="approval-reason-text"><?= escape_html($reason) ?></span><?php endif; ?>
    </p>
    <?php
}

render_app_start($account, '/approvals.php', 'Approvals');
render_page_header('المرتجعات والموافقات', 'Returns & Approvals');
?>

<!-- ---------- Pending counts ---------- -->
<section class="dashboard-stats dashboard-stats-4" aria-label="<?= tx('بانتظار قرارك', 'Waiting for your decision') ?>" data-ar-title="بانتظار قرارك" data-en-title="Waiting for your decision">
  <?php
  $icons = ['discount' => 'scan-barcode', 'return' => 'undo-2', 'transfer' => 'arrow-left-right', 'inspection' => 'package'];
  foreach (APPROVAL_TYPE_LABELS as $type => [$label_ar, $label_en]) {
      $link = '<a class="small-link" href="/approvals.php?type=' . $type . '">' . bilingual('عرض', 'View') . '</a>';
      render_stat_card($icons[$type], $label_ar, $label_en, '<span class="ltr">' . $pending[$type] . '</span>',
          ($pending[$type] > 0 ? bilingual('بانتظار قرارك', 'Waiting for you') . ' · ' : '') . $link,
          $pending[$type] > 0 ? 'warning' : '', 'pending-' . $type);
  }
  ?>
</section>

<!-- ---------- Filters ---------- -->
<form class="panel filter-bar section no-print" id="approval-filters" method="get" action="/approvals.php" data-auto-filter>
  <label class="visually-hidden" for="approval-type" data-ar="نوع الطلب" data-en="Request type"><?= tx('نوع الطلب', 'Request type') ?></label>
  <select class="form-input form-input-small" id="approval-type" name="type">
    <?= option_tag('', $filters['type'] === null, 'كل الأنواع', 'All types') ?>
    <?php foreach (APPROVAL_TYPE_LABELS as $type => [$label_ar, $label_en]): ?>
      <?= option_tag($type, $filters['type'] === $type, $label_ar, $label_en) ?>
    <?php endforeach; ?>
  </select>
  <?= branch_scope_chip($branches, $filters['branch_id']) ?>
  <label class="visually-hidden" for="approval-status"><?= translated('common.status') ?></label>
  <select class="form-input form-input-small" id="approval-status" name="status">
    <?= option_tag('pending', $filters['status'] === 'pending', 'بانتظار القرار', 'Waiting for a decision') ?>
    <?= option_tag('decided', $filters['status'] === 'decided', 'سجل القرارات', 'Decision history') ?>
    <?= option_tag('all', $filters['status'] === 'all', 'الكل', 'All') ?>
  </select>
  <button type="submit" class="button button-primary button-small" data-filter-submit><?= translated('common.filter') ?></button>
  <?php if ($filters['type'] !== null || $filters['branch_id'] !== null || $filters['status'] !== 'pending'): ?>
    <a class="button button-ghost button-small" href="/approvals.php" id="approval-clear"><?= icon('x') ?><?= bilingual('مسح الفلاتر', 'Clear filters') ?></a>
  <?php endif; ?>
</form>

<?php
/*
 * One look for every request card (discounts, returns, transfer issues, inspection):
 *   head    a tinted strip: type icon, a title that says what is asked ("Item return request"), the number as a minor
 *           detail, the branch ("From: Manama" / "To: Riffa" for transfers - no arrow that flips in Arabic) and the status
 *           badge (colour + icon + text: waiting amber, problem / rejected red, done green, other blue)
 *   summary the one fact the manager needs first (reason / issue / discount), next to the item's photo, name and code
 *   details secondary facts, folded
 * Decisions (forms, endpoints, rules) are unchanged.
 */
function request_status_badge(string $status): string
{
    $tone = match ($status) {
        'pending' => 'warning',
        'issue_reported', 'rejected' => 'danger',
        'approved', 'refunded', 'resolved', 'released', 'used' => 'success',
        default => 'info',
    };
    $icon_name = ['warning' => 'clock', 'danger' => 'x', 'success' => 'check', 'info' => 'info'][$tone];
    return '<span class="req-status" data-tone="' . $tone . '">' . icon($icon_name) . translated('approval.' . $status) . '</span>';
}

function render_request_head(string $icon_name, array $title, int $number, string $where_html, string $status): void
{
    ?>
    <header class="req-head">
      <span class="req-icon" aria-hidden="true"><?= icon($icon_name) ?></span>
      <div class="req-head-text">
        <h3 class="req-title"><?= bilingual(...$title) ?> <span class="req-number num" dir="ltr">#<?= $number ?></span></h3>
        <p class="req-where"><?= $where_html ?></p>
      </div>
      <?= request_status_badge($status) ?>
    </header>
    <?php
}

/** The key fact, with the item's photo, name and code next to it. $item: id, photo_path (may be null). */
function render_request_summary(?array $item, string $name_html, string $code, string $specs_html, array $label, string $value_html): void
{
    ?>
    <div class="req-summary">
      <?php if ($item !== null): ?><?php render_item_thumbnail($item, 52); ?><?php endif; ?>
      <div class="req-summary-text">
        <p class="req-key"><span class="req-key-label"><?= bilingual(...$label) ?>:</span> <strong class="req-key-value"><?= $value_html ?></strong></p>
        <p class="req-item"><?= $name_html ?><?php if ($code !== ''): ?> <span class="code-text ltr"><?= escape_html($code) ?></span><?php endif; ?>
          <?php if ($specs_html !== ''): ?><span class="muted-text small-text">(<?= $specs_html ?>)</span><?php endif; ?></p>
      </div>
    </div>
    <?php
}

function request_branch_html(array $row): string
{
    return '<span>' . bilingual('الفرع: ', 'Branch: ') . '<strong>' . bilingual_field($row, 'branch_name') . '</strong></span>';
}
?>

<?php if ($show('discount')): ?>
<!-- ---------- Discount requests ---------- -->
<section class="section" id="approvals-discount">
  <?= bilingual(...APPROVAL_TYPE_LABELS['discount'], ...['h2', 'section-title']) ?>
  <?php $requests = list_discount_requests($shop_id, $filters); ?>
  <?php if ($requests === []): ?>
    <p class="panel list-empty"><?= bilingual('لا توجد طلبات خصم هنا', 'No discount requests here') ?></p>
  <?php else: ?>
    <div class="approval-list">
      <?php foreach ($requests as $request): ?>
        <?php
        $percent_bp = (int) $request['subtotal_fils'] > 0 ? (int) round((int) $request['discount_fils'] * 10000 / (int) $request['subtotal_fils']) : 0;
        $limit_bp = (int) $request['discount_limit_bp'];
        $rid = (int) $request['id'];
        $codes = array_map(fn ($item) => $item['code'], $request['items']);
        $first = $request['items'][0] ?? null;
        $actionable = $request['status'] === 'pending';
        ?>
        <article class="panel approval-card req-card decision-card<?= $actionable ? '' : ' is-closed' ?>" id="request-discount-<?= $rid ?>" tabindex="-1" data-request="discount-<?= $rid ?>" data-type="discount">
          <?php render_request_head('receipt-text', ['طلب خصم', 'Discount request'], $rid, request_branch_html($request), $request['status']); ?>
          <?php render_request_summary($first, $first ? bilingual_field($first, 'description') : '', $codes[0] ?? '',
              $first ? (int) $first['karat'] . 'K · ' . grams_text((int) $first['weight_mg']) : '',
              ['الخصم المطلوب', 'Discount asked'], money_text((int) $request['discount_fils']) . ' <span class="muted-text">(' . format_percent($percent_bp) . ')</span>'); ?>
          <?php if (count($codes) > 1): ?>
            <details class="row-details decision-items"><summary><?= bilingual('+' . (count($codes) - 1) . ' قطع', '+' . (count($codes) - 1) . ' items') ?></summary>
              <span class="ltr small-text"><?= escape_html(implode('، ', $codes)) ?></span></details>
          <?php endif; ?>
          <dl class="decision-prices">
            <div><dt><?= bilingual('السعر الأصلي', 'Original price') ?></dt><dd><?= money_text((int) $request['subtotal_fils']) ?></dd></div>
            <div><dt><?= bilingual('السعر المقترح', 'Proposed price') ?></dt><dd><strong><?= money_text((int) $request['subtotal_fils'] - (int) $request['discount_fils']) ?></strong></dd></div>
            <div><dt><?= bilingual('الخصم', 'Discount') ?></dt><dd><?= money_text((int) $request['discount_fils']) ?> <span class="muted-text">(<?= format_percent($percent_bp) ?>)</span></dd></div>
          </dl>
          <?php if ($percent_bp > $limit_bp): ?><?php $pct = fn (int $bp) => rtrim(rtrim(number_format($bp / 100, 2, '.', ''), '0'), '.') . '%'; ?>
            <p class="msg decision-limit" data-tone="warning"><?= bilingual('يتجاوز حد الفرع بـ ' . $pct($percent_bp - $limit_bp) . ' (حد الفرع ' . $pct($limit_bp) . ')', 'Over the branch limit by ' . $pct($percent_bp - $limit_bp) . ' (branch limit ' . $pct($limit_bp) . ')') ?></p>
          <?php endif; ?>
          <p class="decision-reason"><span class="muted-text"><?= bilingual('سبب الطلب:', 'Reason:') ?></span>
            <?= $request['note'] !== '' ? '<span dir="auto">' . escape_html($request['note']) . '</span>' : bilingual('لم يُذكر', 'Not given', 'span', 'muted-text') ?></p>
          <?php if ($actionable && (!$request['items_ready'] || !$request['branch_is_active'])): ?>
            <p class="msg" data-tone="warning"><?= bilingual('القطعة لم تعد متاحة في الفرع أو الفرع موقوف: يمكن الرفض فقط.', 'The item is no longer available in the branch, or the branch is inactive: it can only be rejected.') ?></p>
          <?php endif; ?>
          <?php if ($request['status'] === 'superseded'): ?>
            <p class="msg" data-tone="info"><?= bilingual('استُبدل هذا الطلب: أُعيد مسح القطعة أو أُرسل طلب أحدث، فلا يمكن اتخاذ قرار عليه.', 'This request was replaced (the item was scanned again or a newer request was sent), so it cannot be decided.') ?></p>
          <?php endif; ?>
          <div class="decision-foot">
            <button type="button" class="button button-ghost button-small" data-open-drawer="discount-drawer-<?= $rid ?>" aria-expanded="false"
                    aria-controls="discount-drawer-<?= $rid ?>"><?= icon('info') ?><?= bilingual('التفاصيل', 'Details') ?></button>
          </div>
          <?php if ($actionable): ?>
            <?php render_decision_form('/api/approvals/decide-discount.php', 'request_id', $rid, 'reject', $request['items_ready'] && $request['branch_is_active']); ?>
          <?php elseif ($request['status'] !== 'superseded'): ?>
            <?php render_decision_summary($request, $request['decided_at'], $request['decision_reason']); ?>
          <?php endif; ?>
          <dialog class="drawer" id="discount-drawer-<?= $rid ?>" aria-labelledby="discount-drawer-title-<?= $rid ?>">
            <div class="drawer-header">
              <h2 class="drawer-title" id="discount-drawer-title-<?= $rid ?>"><?= bilingual('طلب خصم', 'Discount request') ?> <span class="ltr num">#<?= $rid ?></span></h2>
              <button type="button" class="button button-ghost button-small" data-action="close-dialog" aria-label="<?= escape_html(tx('إغلاق', 'Close')) ?>"><?= icon('x') ?></button>
            </div>
            <div class="drawer-body">
              <dl class="drawer-list">
                <div><dt><?= bilingual('الفرع', 'Branch') ?></dt><dd><?= bilingual_field($request, 'branch_name') ?></dd></div>
                <div><dt><?= bilingual('طلبه', 'Requested by') ?></dt><dd><?= person_html($request, 'requester') ?></dd></div>
                <div><dt><?= bilingual('وقت الطلب', 'Requested at') ?></dt><dd><?= format_date_time($request['requested_at']) ?></dd></div>
                <div><dt><?= bilingual('حد خصم الفرع', 'Branch discount limit') ?></dt><dd><?= format_percent($limit_bp) ?></dd></div>
                <div><dt><?= bilingual('القطع', 'Items') ?></dt><dd>
                  <?php foreach ($request['items'] as $item): ?>
                    <a class="code-text ltr" href="/item.php?id=<?= (int) $item['id'] ?>"><?= escape_html($item['code']) ?></a>
                    <span class="muted-text small-text">(<?= (int) $item['karat'] ?>K · <?= grams_text((int) $item['weight_mg']) ?>)</span>
                    <?php if ($item['status'] !== 'available'): ?><?= status_badge('status', $item['status']) ?><?php endif; ?><br>
                  <?php endforeach; ?></dd></div>
                <?php if ($request['decided_at']): ?>
                  <div><dt><?= bilingual('القرار', 'Decision') ?></dt><dd><?= person_html($request, 'decider') ?> · <?= format_date_time($request['decided_at']) ?>
                    <?= $request['decision_reason'] ? '<div dir="auto">' . escape_html($request['decision_reason']) . '</div>' : '' ?></dd></div>
                <?php endif; ?>
              </dl>
              <p class="msg" data-tone="info"><?= bilingual('الموافقة تخص هذا الطلب بالضبط (نفس القطعة والمبلغ ومسح القطعة)، والبيع يتحقق من كل شروطه عند إتمامه.',
                  'An approval covers this exact request (same item, amount and scan); the sale still checks all its rules when it is completed.') ?></p>
            </div>
          </dialog>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($show('return')): ?>
<!-- ---------- Return requests ---------- -->
<section class="section" id="approvals-return">
  <?= bilingual(...APPROVAL_TYPE_LABELS['return'], ...['h2', 'section-title']) ?>
  <?php $requests = list_return_requests($shop_id, $filters); ?>
  <?php if ($requests === []): ?>
    <p class="panel list-empty"><?= bilingual('لا توجد طلبات مرتجعات هنا', 'No return requests here') ?></p>
  <?php else: ?>
    <div class="approval-list">
      <?php foreach ($requests as $request): ?>
        <?php $item = ['id' => (int) $request['item_id'], 'photo_path' => $request['photo_path']]; ?>
        <article class="panel approval-card req-card" id="request-return-<?= (int) $request['id'] ?>" tabindex="-1" data-request="return-<?= (int) $request['id'] ?>" data-type="return">
          <?php render_request_head('undo-2', ['طلب إرجاع قطعة', 'Item return request'], (int) $request['id'], request_branch_html($request), $request['status']); ?>
          <?php render_request_summary($item, bilingual_field($request, 'item_description'), (string) $request['item_code'],
              (int) $request['karat'] . 'K · ' . grams_text((int) $request['weight_mg']),
              ['سبب الإرجاع', 'Reason for return'], '<span dir="auto">' . escape_html($request['reason']) . '</span>'); ?>
          <dl class="req-facts">
            <div><dt><?= bilingual('المبلغ المدفوع', 'Amount paid') ?></dt><dd><?= money_text((int) $request['paid_fils']) ?></dd></div>
            <div><dt><?= bilingual('الفاتورة', 'Invoice') ?></dt><dd><span class="code-text ltr"><?= escape_html($request['invoice_no']) ?></span></dd></div>
            <?php if ($request['status'] === 'refunded'): ?>
              <div><dt><?= bilingual('الاسترداد', 'Refund') ?></dt>
                <dd><?= money_text((int) $request['refund_fils']) ?><?php if ($request['item_condition'] !== null): ?> · <?= bilingual(...ITEM_CONDITION_LABELS[$request['item_condition']]) ?><?php endif; ?></dd></div>
            <?php endif; ?>
          </dl>
          <details class="req-more">
            <summary><?= bilingual('تفاصيل أخرى', 'More details') ?></summary>
            <dl class="approval-details">
              <div><dt><?= bilingual('طلبه', 'Requested by') ?></dt><dd><?= person_html($request, 'requester') ?> · <?= format_date_time($request['requested_at']) ?></dd></div>
              <div><dt><?= bilingual('وقت البيع', 'Sold at') ?></dt><dd><?= format_date_time($request['sold_at']) ?></dd></div>
              <?php if ($request['status'] === 'refunded'): ?><div><dt><?= bilingual('وقت الاسترداد', 'Refunded at') ?></dt><dd><?= format_date_time($request['refunded_at']) ?></dd></div><?php endif; ?>
            </dl>
          </details>
          <?php if ($request['status'] === 'pending'): ?>
            <?php if ($request['item_status'] !== 'sold'): ?>
              <div class="note note-warning"><?= icon('info') ?><?= bilingual(
                  'القطعة لم تعد بحالة "مباعة"، فلا يمكن الموافقة على هذا المرتجع؛ يمكن رفضه فقط.',
                  'The item is no longer "sold", so this return cannot be approved; it can only be rejected.', 'div') ?></div>
            <?php endif; ?>
            <?php render_decision_form('/api/approvals/decide-return.php', 'request_id', (int) $request['id'], 'always', $request['item_status'] === 'sold'); ?>
            <p class="small-text muted-text"><?= bilingual('بعد الموافقة يُتم الفرع الاسترداد ويحدد حالة القطعة.',
                'After approval, the branch completes the refund and records the item\'s condition.') ?></p>
          <?php else: ?>
            <?php render_decision_summary($request, $request['decided_at'], $request['decision_reason']); ?>
          <?php endif; ?>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($show('transfer')): ?>
<!-- ---------- Transfer issues ---------- -->
<section class="section" id="approvals-transfer">
  <?= bilingual(...APPROVAL_TYPE_LABELS['transfer'], ...['h2', 'section-title']) ?>
  <?php $transfers = list_transfer_issues($shop_id, $filters); ?>
  <?php if ($transfers === []): ?>
    <p class="panel list-empty"><?= bilingual('لا توجد مشكلات تحويل هنا', 'No transfer issues here') ?></p>
  <?php else: ?>
    <div class="approval-list">
      <?php foreach ($transfers as $transfer): ?>
        <?php $item = ['id' => (int) $transfer['item_id'], 'photo_path' => $transfer['photo_path']]; ?>
        <article class="panel approval-card req-card" id="request-transfer-<?= (int) $transfer['id'] ?>" tabindex="-1" data-request="transfer-<?= (int) $transfer['id'] ?>" data-type="transfer">
          <?php render_request_head('arrow-left-right', ['مشكلة في تحويل قطعة', 'Problem with an item transfer'], (int) $transfer['id'],
              '<span class="req-route">' . bilingual('من: ', 'From: ') . '<strong>' . bilingual_field($transfer, 'from_name') . '</strong></span>'
              . '<span class="req-route">' . bilingual('إلى: ', 'To: ') . '<strong>' . bilingual_field($transfer, 'to_name') . '</strong></span>', $transfer['status']); ?>
          <?php render_request_summary($item, bilingual_field($transfer, 'item_description'), (string) $transfer['item_code'],
              (int) $transfer['karat'] . 'K · ' . grams_text((int) $transfer['weight_mg']),
              ['المشكلة', 'Issue'], '<span dir="auto">' . escape_html((string) $transfer['issue_reason']) . '</span>'); ?>
          <details class="req-more">
            <summary><?= bilingual('تفاصيل أخرى', 'More details') ?></summary>
            <dl class="approval-details">
              <div><dt><?= bilingual('أُرسلت', 'Dispatched') ?></dt><dd><?= person_html($transfer, 'dispatcher') ?> · <?= format_date_time($transfer['dispatched_at']) ?></dd></div>
              <div><dt><?= bilingual('أبلغ عنها', 'Reported by') ?></dt><dd><?= person_html($transfer, 'reporter') ?> · <?= format_date_time($transfer['issue_reported_at']) ?></dd></div>
            </dl>
          </details>
          <?php if ($transfer['status'] === 'issue_reported'): ?>
            <form class="approval-form no-print" data-endpoint="/api/approvals/resolve-transfer.php" data-id-field="transfer_id"
                  data-id="<?= (int) $transfer['id'] ?>" data-reason-rule="always" data-reason-name="note" novalidate>
              <fieldset class="approval-outcomes">
                <legend class="form-label"><?= bilingual('الحل', 'Resolution') ?></legend>
                <label><input type="radio" name="outcome" value="returned_to_source" checked>
                  <?= bilingual('إرجاع القطعة إلى الفرع المرسِل', 'Return the item to the sending branch') ?> (<?= bilingual_field($transfer, 'from_name') ?>)</label>
                <label><input type="radio" name="outcome" value="received">
                  <?= bilingual('اعتبارها مستلمة في الفرع المستلِم', 'Accept it at the receiving branch') ?> (<?= bilingual_field($transfer, 'to_name') ?>)</label>
              </fieldset>
              <label class="form-label" for="note-transfer-<?= (int) $transfer['id'] ?>"><?= bilingual('ملاحظة (مطلوبة)', 'Note (required)') ?></label>
              <textarea class="form-input approval-reason" id="note-transfer-<?= (int) $transfer['id'] ?>" name="note" rows="2" maxlength="<?= APPROVAL_REASON_MAX_LENGTH ?>"></textarea>
              <p class="field-error approval-error" role="alert"></p>
              <div class="approval-actions">
                <button type="submit" class="button button-primary button-small" name="decision" value="resolve"><?= icon('check') ?><?= bilingual('حسم المشكلة', 'Resolve') ?></button>
              </div>
            </form>
          <?php else: ?>
            <p class="approval-decision small-text">
              <?= $transfer['resolution_outcome'] === 'received'
                  ? bilingual('الحل: اعتُبرت مستلمة في الفرع المستلِم', 'Resolution: accepted at the receiving branch')
                  : bilingual('الحل: أُعيدت إلى الفرع المرسِل', 'Resolution: returned to the sending branch') ?><br>
              <?= person_html($transfer, 'decider') ?> · <?= format_date_time($transfer['resolved_at']) ?>
              <?php if ($transfer['resolution_note'] !== null): ?><br><?= bilingual('ملاحظة:', 'Note:') ?> <span class="approval-reason-text"><?= escape_html($transfer['resolution_note']) ?></span><?php endif; ?>
            </p>
          <?php endif; ?>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($show('inspection')): ?>
<!-- ---------- Items awaiting inspection ---------- -->
<section class="section" id="approvals-inspection">
  <?= bilingual(...APPROVAL_TYPE_LABELS['inspection'], ...['h2', 'section-title']) ?>
  <?php $items = list_inspection_items($shop_id, $filters); ?>
  <?php if ($items === []): ?>
    <p class="panel list-empty"><?= bilingual('لا توجد قطع بانتظار الفحص هنا', 'No items awaiting inspection here') ?></p>
  <?php else: ?>
    <div class="approval-list">
      <?php foreach ($items as $item): ?>
        <article class="panel approval-card req-card" id="request-inspection-<?= (int) $item['id'] ?>" tabindex="-1" data-request="inspection-<?= (int) $item['id'] ?>-<?= $item['state'] ?>" data-type="inspection">
          <?php render_request_head('package', ['قطعة بانتظار الفحص', 'Item waiting for inspection'], (int) $item['id'], request_branch_html($item), $item['state']); ?>
          <?php render_request_summary($item, bilingual_field($item, 'description'), (string) $item['code'],
              (int) $item['karat'] . 'K · ' . grams_text((int) $item['weight_mg']),
              ['حالة القطعة', 'Item condition'], $item['item_condition'] !== null ? bilingual(...ITEM_CONDITION_LABELS[$item['item_condition']]) : bilingual('تحتاج فحصًا', 'Needs inspection')); ?>
          <?php if ($item['state'] === 'pending' && $item['refunded_at'] !== null): ?>
            <dl class="req-facts">
              <div><dt><?= bilingual('سبب الإرجاع', 'Reason for return') ?></dt><dd dir="auto"><?= escape_html((string) $item['return_reason']) ?></dd></div>
              <div><dt><?= bilingual('أُرجعت', 'Returned') ?></dt><dd><?= format_date_time($item['refunded_at']) ?></dd></div>
            </dl>
          <?php endif; ?>
          <p class="req-link"><a href="/item.php?id=<?= (int) $item['id'] ?>"><?= bilingual('صفحة القطعة', 'Item page') ?></a></p>
          <?php if ($item['state'] === 'pending'): ?>
            <form class="approval-form no-print" data-endpoint="/api/approvals/release-item.php" data-id-field="item_id"
                  data-id="<?= (int) $item['id'] ?>" data-reason-rule="always" data-reason-name="note" novalidate>
              <label class="form-label" for="note-item-<?= (int) $item['id'] ?>"><?= bilingual('نتيجة الفحص (مطلوبة)', 'Inspection result (required)') ?></label>
              <textarea class="form-input approval-reason" id="note-item-<?= (int) $item['id'] ?>" name="note" rows="2" maxlength="<?= APPROVAL_REASON_MAX_LENGTH ?>"></textarea>
              <p class="field-error approval-error" role="alert"></p>
              <div class="approval-actions">
                <button type="submit" class="button button-primary button-small" name="decision" value="release"<?= $item['branch_is_active'] ? '' : ' disabled' ?>>
                  <?= icon('check') ?><?= bilingual('إعادتها إلى المخزون المتاح', 'Release to available stock') ?>
                </button>
              </div>
            </form>
          <?php else: ?>
            <p class="approval-decision small-text"><?= bilingual('أُعيدت إلى المخزون:', 'Released to stock:') ?> <?= person_html($item, 'decider') ?>
              · <?= format_date_time($item['released_at']) ?><br><span class="approval-reason-text"><?= escape_html((string) $item['release_note']) ?></span></p>
          <?php endif; ?>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php
render_app_end(['/assets/js/approvals.js', '/assets/js/list-filters.js']);
