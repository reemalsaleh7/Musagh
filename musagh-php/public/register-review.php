<?php
/*
 * Cash registers of the shop's branches, for the manager (capability 'register_review'; src/cash_register_review.php).
 *
 *   list:        overview (now: open, open past their day, awaiting review, returned, unresolved differences;
 *                period: balanced / shortage / surplus closings) + filters (branch from the top bar, business-day range,
 *                status) + sessions table
 *   ?session=ID: the closing statement (printable), the review form (approve / return for correction) when the latest
 *                count is waiting, the session's invoices, refunds and cash movements with their reasons
 *
 * The manager decides through /api/register/review.php (assets/js/register-review.js); nothing on this page changes a
 * count or a figure. Read only otherwise. Every query is limited to the manager's shop.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/branch_scope.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/views/app_shell.php';
require_once __DIR__ . '/../src/dashboard.php';
require_once __DIR__ . '/../src/views/register_views.php';
require_once __DIR__ . '/../src/cash_register_review.php';

$manager = require_capability_page('register_review');
$shop_id = (int) $manager['shop_id'];
$db = get_database_connection();
$scripts = ['/assets/js/register.js', '/assets/js/register-review.js'];

if (!register_schema_ready()) {
    render_app_start($manager, '/register-review.php', 'Cash registers');
    render_page_header('الصناديق', 'Cash registers');
    echo '<div class="panel">' . bilingual('الصناديق غير متاحة بعد في هذا النظام.', 'Cash registers are not available on this system yet.', 'p') . '</div>';
    render_app_end();
    exit;
}
register_monitor_sweep($shop_id);
$branches = list_shop_branches($shop_id);
$shop = get_account_shop($manager) ?? ['name_ar' => '', 'name_en' => ''];

const REGM_STATUS_LABELS = [
    'all' => ['كل الحالات', 'All statuses'], 'attention' => ['تحتاج انتباهي', 'Needs my attention'], 'pending' => ['بانتظار المراجعة', 'Awaiting review'],
    'open' => ['مفتوحة الآن', 'Open now'], 'overnight' => ['مفتوحة من يوم سابق', 'Open past their day'], 'returned' => ['أُعيدت للتصحيح', 'Returned for correction'],
    'unresolved' => ['فروق غير محسومة', 'Unresolved differences'], 'approved' => ['معتمدة', 'Approved'],
    'balanced' => ['مطابقة', 'Balanced'], 'shortage' => ['عجز', 'Shortage'], 'surplus' => ['زيادة', 'Surplus'],
];

function regm_date(string $value, string $fallback): string
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('Asia/Bahrain'));
    return $date !== false && $date->format('Y-m-d') === $value ? $value : $fallback;
}

function regm_option(string $value, bool $selected, array $label): string
{
    return '<option value="' . escape_html($value) . '"' . ($selected ? ' selected' : '') . ' data-ar="' . escape_html($label[0])
        . '" data-en="' . escape_html($label[1]) . '">' . escape_html(tx($label[0], $label[1])) . '</option>';
}

/* ---------------------------------------------------------------- One session ---------------------------------------------------------------- */
if (isset($_GET['session'])) {
    $detail = register_session_detail($db, $shop_id, null, (int) $_GET['session']);
    if ($detail === null) {
        http_response_code(404);
        render_app_start($manager, '/register-review.php', 'Cash registers');
        render_page_header('الصناديق', 'Cash registers');
        echo '<div class="panel">' . bilingual('هذه الوردية غير موجودة في محلك.', 'This session was not found in your shop.', 'p') . '</div>';
        render_app_end();
        exit;
    }
    $session = $detail['session'];
    $current = $detail['closings'][0] ?? null;
    $tx = register_session_transactions($db, (int) $session['id']);
    $actions = '<a class="button button-ghost no-print" href="/register-review.php">' . icon('chevron-left') . bilingual('الصناديق', 'Cash registers') . '</a>'
        . '<button type="button" class="button button-outline no-print" data-action="print-register">' . icon('printer') . bilingual('طباعة', 'Print') . '</button>';
    render_app_start($manager, '/register-review.php', 'Register closing');
    render_page_header('كشف إقفال الصندوق', 'Register closing statement', '', '', $actions);
    if ($session['status'] === 'open') {
        echo '<div class="reg-alert" role="status">' . icon('info') . '<div>'
            . ($session['business_date'] < register_business_date() ? bilingual('هذا الصندوق ما زال مفتوحًا من يوم سابق. الأرقام مباشرة حتى يُقفل.', 'This register is still open from an earlier day. Figures are live until it is closed.')
                : bilingual('الصندوق مفتوح. الأرقام مباشرة حتى يُقفل من الفرع.', 'The register is open. Figures are live until the branch closes it.')) . '</div></div>';
    }
    render_reg_report($detail, $shop);

    if ($current !== null && $session['status'] === 'closed' && $current['review_status'] === 'pending'):
        $difference = (int) $current['difference_fils']; ?>
      <section class="panel reg-review no-print" id="review" aria-labelledby="reg-review-title">
        <h2 class="reg-card-title" id="reg-review-title"><?= icon('circle-check') ?><?= bilingual('مراجعة المدير', 'Manager review') ?></h2>
        <p class="reg-review-line"><?= bilingual('العدّ', 'Count') ?> <span class="num"><?= (int) $current['revision'] ?></span> ·
          <?= bilingual('المتوقع', 'Expected') ?> <?= reg_money((int) $current['expected_cash_fils']) ?> ·
          <?= bilingual('المعدود', 'Counted') ?> <?= reg_money((int) $current['counted_cash_fils']) ?> ·
          <?= $difference === 0 ? reg_result_badge('balanced') : reg_money($difference, true) . ' ' . reg_result_badge($current['result'], $difference, false) ?></p>
        <form id="reg-review-form" data-closing="<?= (int) $current['id'] ?>" data-difference="<?= $difference ?>" novalidate>
          <fieldset class="reg-decision">
            <legend class="visually-hidden"><?= bilingual('القرار', 'Decision') ?></legend>
            <label><input type="radio" name="decision" value="approve" checked><span><?= icon('check') ?><?= bilingual('اعتماد الإقفال', 'Approve the closing') ?></span></label>
            <label><input type="radio" name="decision" value="return"><span><?= icon('refresh-ccw') ?><?= bilingual('إعادة للتصحيح', 'Return for correction') ?></span></label>
          </fieldset>
          <div class="form-field">
            <label class="form-label" for="reg-review-note">
              <span data-label="approve-optional" <?= $difference !== 0 ? 'hidden' : '' ?>><?= bilingual('ملاحظة (اختياري)', 'Note (optional)') ?></span>
              <span data-label="approve-required" <?= $difference === 0 ? 'hidden' : '' ?>><?= bilingual('مبرر اعتماد الفرق (مطلوب)', 'Justification for approving the difference (required)') ?></span>
              <span data-label="return" hidden><?= bilingual('سبب الإعادة للتصحيح (مطلوب)', 'Reason for returning it (required)') ?></span>
            </label>
            <textarea class="form-input" id="reg-review-note" name="note" rows="2" maxlength="<?= REGISTER_NOTE_MAX ?>" dir="auto"></textarea>
          </div>
          <p class="reg-footnote"><?= bilingual('لا يمكن تعديل المبلغ المعدود أو الأرقام. الإعادة للتصحيح تطلب من الفرع عدًّا جديدًا ولا تعيد فتح الوردية للبيع.',
              'Counted cash and figures cannot be changed. Returning asks the branch for a new count; it does not reopen the shift for sales.') ?></p>
          <p class="reg-error" role="alert" data-review-error hidden></p>
          <div class="reg-actions">
            <button type="submit" class="button button-primary" data-review-submit>
              <span data-submit="approve"><?= bilingual('اعتماد الإقفال', 'Approve closing') ?></span>
              <span data-submit="return" hidden><?= bilingual('إعادة للتصحيح', 'Return for correction') ?></span>
            </button>
          </div>
        </form>
      </section>
    <?php endif; ?>

    <?php if ($tx['sales'] !== [] || $tx['refunds'] !== []): ?>
      <section class="panel reg-card reg-wide no-print" aria-labelledby="reg-sales-list-title">
        <h2 class="reg-card-title" id="reg-sales-list-title"><?= icon('receipt-text') ?><?= bilingual('عمليات الوردية', 'Shift transactions') ?></h2>
        <?php if ($tx['refunds'] !== []): ?>
          <h3 class="reg-sub-title"><?= bilingual('المرتجعات والمبيعات الملغاة', 'Refunds and cancelled sales') ?></h3>
          <div class="table-wrapper"><table class="data-table reg-table">
            <thead><tr><th scope="col"><?= bilingual('الوقت', 'Time') ?></th><th scope="col"><?= bilingual('الفاتورة', 'Invoice') ?></th>
              <th scope="col"><?= bilingual('القطعة', 'Item') ?></th><th scope="col"><?= bilingual('الطريقة', 'Method') ?></th>
              <th scope="col"><?= bilingual('المبلغ (د.ب)', 'Amount (BHD)') ?></th><th scope="col"><?= bilingual('السبب', 'Reason') ?></th></tr></thead>
            <tbody>
              <?php foreach ($tx['refunds'] as $r): ?>
                <tr><td><?= reg_time($r['refunded_at']) ?></td><td class="ltr"><?= escape_html($r['invoice_no']) ?></td><td class="ltr"><?= escape_html($r['item_code']) ?></td>
                  <?php // A cancelled sale (no money received) is listed here but is not a payout: it is taken off this shift's sales ?>
                  <td><?= $r['refund_method'] === null ? bilingual('إلغاء بيع (بدون صرف)', 'Sale cancelled (no payout)') : translated('pay.' . $r['refund_method']) ?></td><td><?= reg_money((int) $r['refund_fils']) ?></td>
                  <td class="reg-wrap"><span dir="auto"><?= escape_html($r['reason']) ?></span></td></tr>
              <?php endforeach; ?>
            </tbody>
          </table></div>
        <?php endif; ?>
        <?php if ($tx['sales'] !== []): ?>
          <details class="reg-sales-details" <?= count($tx['sales']) <= 8 ? 'open' : '' ?>>
            <summary><?= bilingual('الفواتير', 'Invoices') ?> <span class="reg-count">(<span class="num"><?= count($tx['sales']) ?></span>)</span></summary>
            <div class="table-wrapper"><table class="data-table reg-table">
              <thead><tr><th scope="col"><?= bilingual('الوقت', 'Time') ?></th><th scope="col"><?= bilingual('الفاتورة', 'Invoice') ?></th>
                <th scope="col"><?= bilingual('الدفع', 'Payment') ?></th><th scope="col"><?= bilingual('المرجع', 'Reference') ?></th>
                <th scope="col"><?= bilingual('الإجمالي (د.ب)', 'Total (BHD)') ?></th></tr></thead>
              <tbody>
                <?php foreach ($tx['sales'] as $s): ?>
                  <tr><td><?= reg_time($s['created_at']) ?></td>
                    <td><a class="ltr" href="/invoice.php?id=<?= (int) $s['id'] ?>" data-drawer=".invoice-document" data-drawer-title="<?= escape_html($s['invoice_no']) ?>"><?= escape_html($s['invoice_no']) ?></a></td>
                    <td><?= translated('pay.' . $s['payment_method']) ?></td><td class="ltr"><?= $s['payment_reference'] !== '' ? escape_html($s['payment_reference']) : '—' ?></td>
                    <td><?= reg_money((int) $s['total_fils']) ?></td></tr>
                <?php endforeach; ?>
              </tbody>
            </table></div>
          </details>
        <?php endif; ?>
      </section>
    <?php endif;
    render_reg_movements($detail['movements']);
    render_app_end(array_merge($scripts, ['/assets/js/drawer.js']));
    exit;
}

/* ---------------------------------------------------------------- List ---------------------------------------------------------------- */
$today = register_business_date();
$month_start = substr($today, 0, 8) . '01';
$from = regm_date(is_string($_GET['from'] ?? null) ? $_GET['from'] : '', $month_start);
$to = regm_date(is_string($_GET['to'] ?? null) ? $_GET['to'] : '', $today);
if ($from > $to) {
    [$from, $to] = [$to, $from];
}
$status = in_array($_GET['status'] ?? '', REGISTER_REVIEW_STATUSES, true) ? $_GET['status'] : 'all';
$branch_id = null;
foreach ($branches as $branch) {
    if ((string) $branch['id'] === (string) ($_GET['branch'] ?? '')) {
        $branch_id = (int) $branch['id'];
    }
}
$overview = register_monitor_overview($shop_id, $branch_id, $from, $to);
$list = register_review_list($shop_id, $branch_id, $from, $to, $status, (int) ($_GET['page'] ?? 1));
$link = fn (array $changes) => '/register-review.php?' . http_build_query(array_filter(['from' => $from, 'to' => $to, 'status' => $status] + $changes,
    fn ($v) => $v !== '' && $v !== null && $v !== 'all'));
$now = $overview['now'];
$period = $overview['period'];

/** One overview figure: a link that filters the list. */
function regm_stat(string $href, array $label, string $value_html, string $tone = '', bool $active = false, string $extra = ''): string
{
    return '<a class="regm-stat' . ($tone !== '' ? ' is-' . $tone : '') . ($active ? ' is-active' : '') . '" href="' . escape_html($href) . '"'
        . ($active ? ' aria-current="true"' : '') . '><span class="regm-stat-value">' . $value_html . '</span>'
        . bilingual($label[0], $label[1], 'span', 'regm-stat-label') . $extra . '</a>';
}

render_app_start($manager, '/register-review.php', 'Cash registers');
render_page_header('الصناديق', 'Cash registers', 'متابعة صناديق الفروع ومراجعة إقفالاتها.', 'Monitor the branches\' registers and review their closings.',
    '<a class="button button-outline no-print" id="regm-reports-link" href="/register-reports.php">' . icon('chart-column') . bilingual('تقارير الإقفال', 'Closing reports') . '</a>');
?>
<section class="panel regm-overview" aria-label="<?= escape_html(tx('نظرة عامة', 'Overview')) ?>">
  <div class="regm-group">
    <h2 class="regm-group-title"><?= bilingual('الآن', 'Now') ?></h2>
    <div class="regm-stats">
      <?= regm_stat($link(['status' => 'pending']), ['بانتظار المراجعة', 'Awaiting review'], '<span class="num">' . $now['pending'] . '</span>', $now['pending'] > 0 ? 'warning' : '', $status === 'pending') ?>
      <?= regm_stat($link(['status' => 'open']), ['مفتوحة الآن', 'Open now'], '<span class="num">' . $now['open_now'] . '</span>', '', $status === 'open') ?>
      <?= regm_stat($link(['status' => 'overnight']), ['مفتوحة من يوم سابق', 'Open past their day'], '<span class="num">' . $now['overnight'] . '</span>', $now['overnight'] > 0 ? 'danger' : '', $status === 'overnight') ?>
      <?= regm_stat($link(['status' => 'returned']), ['أُعيدت للتصحيح', 'Returned for correction'], '<span class="num">' . $now['returned'] . '</span>', '', $status === 'returned') ?>
      <?= regm_stat($link(['status' => 'unresolved']), ['فروق غير محسومة', 'Unresolved differences'], '<span class="num">' . $now['unresolved'] . '</span>', $now['unresolved'] > 0 ? 'danger' : '', $status === 'unresolved',
          $now['unresolved'] > 0 ? '<span class="regm-stat-sub">' . bilingual('عجز', 'Shortage') . ' ' . reg_money($now['unresolved_shortage_fils']) . ' · ' . bilingual('زيادة', 'Surplus') . ' ' . reg_money($now['unresolved_surplus_fils']) . '</span>' : '') ?>
    </div>
  </div>
  <div class="regm-group">
    <h2 class="regm-group-title"><?= bilingual('إقفالات الفترة', 'Closings in the period') ?> <span class="regm-range ltr num"><?= escape_html($from) ?> – <?= escape_html($to) ?></span></h2>
    <div class="regm-stats">
      <?= regm_stat($link(['status' => 'balanced']), ['مطابقة', 'Balanced'], '<span class="num">' . $period['balanced'] . '</span>', 'success', $status === 'balanced') ?>
      <?= regm_stat($link(['status' => 'shortage']), ['عجز', 'Shortage'], '<span class="num">' . $period['shortage'] . '</span>', $period['shortage'] > 0 ? 'danger' : '', $status === 'shortage',
          '<span class="regm-stat-sub">' . reg_money($period['shortage_fils']) . ' ' . bilingual('د.ب', 'BHD') . '</span>') ?>
      <?= regm_stat($link(['status' => 'surplus']), ['زيادة', 'Surplus'], '<span class="num">' . $period['surplus'] . '</span>', $period['surplus'] > 0 ? 'warning' : '', $status === 'surplus',
          '<span class="regm-stat-sub">' . reg_money($period['surplus_fils']) . ' ' . bilingual('د.ب', 'BHD') . '</span>') ?>
      <?= regm_stat($link(['status' => 'approved']), ['معتمدة', 'Approved'], '<span class="num">' . $period['approved'] . '</span> <span class="regm-of">/ <span class="num">' . $period['closed'] . '</span></span>', '', $status === 'approved') ?>
    </div>
  </div>
</section>

<form class="panel filter-bar report-filters no-print" method="get" action="/register-review.php" id="regm-filters">
  <?= branch_scope_chip($branches, $branch_id) ?>
  <label class="small-text muted-text" for="regm-from"><?= translated('common.from') ?></label>
  <input class="form-input form-input-small" type="date" id="regm-from" name="from" value="<?= escape_html($from) ?>">
  <label class="small-text muted-text" for="regm-to"><?= translated('common.to') ?></label>
  <input class="form-input form-input-small" type="date" id="regm-to" name="to" value="<?= escape_html($to) ?>">
  <label class="visually-hidden" for="regm-status"><?= bilingual('الحالة', 'Status') ?></label>
  <select class="form-input form-input-small" id="regm-status" name="status">
    <?php foreach (REGM_STATUS_LABELS as $key => $label): ?><?= regm_option($key, $status === $key, $label) ?><?php endforeach; ?>
  </select>
  <button type="submit" class="button button-primary button-small"><?= translated('common.filter') ?></button>
  <?php if ($status !== 'all' || $from !== $month_start || $to !== $today): ?>
    <a class="button button-ghost button-small" href="/register-review.php"><?= icon('x') ?><?= bilingual('مسح الفلاتر', 'Clear filters') ?></a>
  <?php endif; ?>
</form>

<section class="panel reg-card reg-wide" aria-labelledby="regm-list-title">
  <h2 class="reg-card-title" id="regm-list-title"><?= bilingual('الورديات', 'Sessions') ?> <span class="reg-count">(<span class="num"><?= $list['total'] ?></span>)</span>
    <?php if (in_array($status, ['open', 'pending', 'returned', 'overnight', 'unresolved', 'attention'], true)): ?>
      <span class="regm-note"><?= bilingual('حالة حالية: لا تتقيد بالفترة', 'Current state: not limited to the period') ?></span><?php endif; ?></h2>
  <?php if ($list['rows'] === []): ?>
    <p class="muted-text small-text"><?= bilingual('لا توجد ورديات تطابق الفلاتر.', 'No sessions match the filters.') ?></p>
  <?php else: ?>
    <div class="table-wrapper"><table class="data-table reg-table regm-table">
      <thead><tr>
        <th scope="col"><?= translated('common.branch') ?></th><th scope="col"><?= bilingual('يوم العمل', 'Business day') ?></th>
        <th scope="col"><?= bilingual('الوردية', 'Shift') ?></th><th scope="col"><?= bilingual('المتوقع', 'Expected') ?></th>
        <th scope="col"><?= bilingual('المعدود', 'Counted') ?></th><th scope="col"><?= bilingual('الفرق', 'Difference') ?></th>
        <th scope="col"><?= bilingual('الحالة', 'Status') ?></th><th scope="col"><span class="visually-hidden"><?= bilingual('مراجعة', 'Review') ?></span></th>
      </tr></thead>
      <tbody>
        <?php foreach ($list['rows'] as $r):
            $overnight = $r['status'] === 'open' && $r['business_date'] < $today;
            $needs = $r['status'] === 'closed' && $r['review_status'] === 'pending'; ?>
          <tr<?= $needs ? ' class="is-pending"' : '' ?>>
            <td><?= bilingual_field(['name_ar' => $r['branch_name_ar'], 'name_en' => $r['branch_name_en']], 'name') ?></td>
            <td class="ltr num"><?= escape_html($r['business_date']) ?></td>
            <td><?= reg_time($r['opened_at']) ?> – <?= $r['closed_at'] === null ? bilingual('الآن', 'now') : reg_time($r['closed_at']) ?>
              <span class="reg-count">· <?= reg_duration_text($r['opened_at'], $r['closed_at']) ?></span></td>
            <td><?= $r['expected_cash_fils'] === null ? '—' : reg_money((int) $r['expected_cash_fils']) ?></td>
            <td><?= $r['counted_cash_fils'] === null ? '—' : reg_money((int) $r['counted_cash_fils']) ?></td>
            <td class="regm-diff regm-<?= escape_html((string) $r['result']) ?>"><?= $r['difference_fils'] === null ? '—' : reg_money((int) $r['difference_fils'], true) ?></td>
            <td><?= $overnight ? bilingual('مفتوح من يوم سابق', 'Open past its day', 'span', 'badge badge-danger') : reg_status_badge($r['status'], $r['review_status']) ?>
              <?php if ((int) $r['revision'] > 1): ?><span class="reg-count"><?= bilingual('العدّ', 'count') ?> <span class="num"><?= (int) $r['revision'] ?></span></span><?php endif; ?></td>
            <td><a class="button <?= $needs ? 'button-primary' : 'button-ghost' ?> button-small" href="/register-review.php?session=<?= (int) $r['id'] ?><?= $needs ? '#review' : '' ?>"><?= $needs ? bilingual('مراجعة', 'Review') : bilingual('عرض', 'View') ?></a></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php if ($list['pages'] > 1): ?>
      <div class="pagination">
        <span class="muted-text small-text num"><?= $list['page'] ?> / <?= $list['pages'] ?></span>
        <span class="pagination-links">
          <?php if ($list['page'] > 1): ?><a class="button button-outline button-small" href="<?= escape_html($link(['page' => $list['page'] - 1])) ?>"><?= translated('common.previous') ?></a><?php endif; ?>
          <?php if ($list['page'] < $list['pages']): ?><a class="button button-outline button-small" href="<?= escape_html($link(['page' => $list['page'] + 1])) ?>"><?= translated('common.next') ?></a><?php endif; ?>
        </span>
      </div>
    <?php endif; ?>
  <?php endif; ?>
</section>
<?php
render_app_end($scripts);
