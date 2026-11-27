<?php
/*
 * Cash register of the branch (branch account with the Sell permission; src/cash_register.php).
 *
 * The branch account is shared by the branch's employees: everything here is recorded under the branch account, and a
 * typed name is only an unverified reference.
 *
 *   no open session  -> "Open the register" (opening cash, optional name) + previous sessions
 *   open session     -> status bar (opened at, duration, opening cash), cash in the drawer (expected cash), card / bank
 *                       and shift totals, cash in / cash out, the closing form (count, optional notes and coins,
 *                       live shortage / surplus, reason when different), previous sessions
 *   ?session=ID      -> printable summary of one session; a session the manager returned shows the closing form again
 *
 * Actions go through /api/employee.php (register_open / register_movement / register_close) with a retained
 * idempotency key (assets/js/register.js). Nothing here changes data without such a request.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/views/employee_views.php';
require_once __DIR__ . '/../src/cash_register.php';
require_once __DIR__ . '/../src/views/register_views.php';

$account = employee_page('sell', '/register.php', 'nav.register');

/* ---------------------------------------------------------------- Page ---------------------------------------------------------------- */

$shop_id = (int) $account['shop_id'];
$branch_id = (int) $account['branch_id'];
$db = get_database_connection();
$shop = get_account_shop($account) ?? ['name_ar' => '', 'name_en' => ''];
$branch = $db->query('SELECT name_ar, name_en FROM branches WHERE id = ' . $branch_id)->fetch();
$scripts = ['/assets/js/register.js'];

if (!register_schema_ready()) {
    render_app_start($account, '/register.php', 'Cash register');
    render_page_header('الصندوق', 'Cash register');
    echo '<div class="panel">' . bilingual('الصندوق غير متاح بعد في هذا النظام.', 'The cash register is not available on this system yet.', 'p') . '</div>';
    render_app_end();
    exit;
}

// ---------- One session (printable summary; a returned session can be counted again) ----------
if (isset($_GET['session'])) {
    $detail = register_session_detail($db, $shop_id, $branch_id, (int) $_GET['session']);
    if ($detail === null) {
        http_response_code(404);
        render_app_start($account, '/register.php', 'Cash register');
        render_page_header('الصندوق', 'Cash register');
        echo '<div class="panel">' . bilingual('هذه الوردية غير موجودة في فرعك.', 'This session was not found in your branch.', 'p') . '</div>';
        render_app_end();
        exit;
    }
    $session = $detail['session'];
    $actions = '<a class="button button-ghost no-print" href="/register.php">' . icon('chevron-left') . bilingual('الصندوق', 'Cash register') . '</a>'
        . '<button type="button" class="button button-outline no-print" data-action="print-register">' . icon('printer') . bilingual('طباعة', 'Print') . '</button>';
    render_app_start($account, '/register.php', 'Register session');
    render_page_header('ملخص الوردية', 'Session summary', '', '', $actions);
    if (isset($_GET['done']) && $session['status'] === 'closed') {
        $c = $detail['closings'][0];
        echo '<div class="reg-done no-print" role="status">' . icon('circle-check') . '<div>'
            . bilingual('تم إقفال الصندوق.', 'The register is closed.', 'strong') . ' '
            . bilingual('أُرسل الإقفال إلى المدير للمراجعة.', 'The closing was sent to the manager for review.') . ' ' . reg_result_badge($c['result'], (int) $c['difference_fils'])
            . '</div></div>';
    }
    render_reg_report($detail, $shop);
    if ($session['status'] === 'returned') {
        $figures = register_session_summary($db, $session);   // nothing can be added to a closed session: same figures
        render_reg_close_form($session, $figures, $detail['closings'][0] ?? null);
    }
    render_reg_movements($detail['movements']);
    render_app_end($scripts);
    exit;
}

// ---------- The register (current state) ----------
$open = register_open_session($db, $shop_id, $branch_id);
$returned = register_returned_sessions($db, $shop_id, $branch_id);
$history = register_branch_sessions($db, $shop_id, $branch_id, (int) ($_GET['page'] ?? 1));
$required = register_required($db, $shop_id);

render_app_start($account, '/register.php', 'Cash register');
render_page_header('الصندوق', 'Cash register', 'إدارة نقد الفرع خلال الوردية وإقفاله.', 'The branch\'s cash during the shift, and its closing.');

foreach ($returned as $r): ?>
  <div class="reg-alert" role="status"><?= icon('info') ?>
    <div><?= bilingual('أعاد المدير إقفال وردية ', 'The manager returned the closing of the session of ') ?><span class="ltr num"><?= escape_html($r['business_date']) ?></span>
      <?= bilingual(' للتصحيح.', ' for correction.') ?><?php if ($r['review_note'] !== ''): ?> <span dir="auto">«<?= escape_html($r['review_note']) ?>»</span><?php endif; ?></div>
    <a class="button button-outline button-small" href="/register.php?session=<?= (int) $r['id'] ?>#close"><?= bilingual('تصحيح العدّ', 'Correct the count') ?></a>
  </div>
<?php endforeach;

if ($open === null):
    $last = register_last_counted($db, $shop_id, $branch_id); ?>
  <section class="panel reg-open" aria-labelledby="reg-open-title">
    <div class="reg-open-head">
      <span class="reg-state reg-state-closed"><?= icon('lock') ?><?= bilingual('الصندوق مغلق', 'Register closed') ?></span>
      <?php if ($required): ?><p class="small-text muted-text"><?= bilingual('البيع والمرتجعات تحتاج صندوقًا مفتوحًا.', 'Sales and refunds need an open register.') ?></p><?php endif; ?>
    </div>
    <h2 class="reg-card-title" id="reg-open-title"><?= bilingual('فتح الصندوق', 'Open the register') ?></h2>
    <form class="reg-open-form" id="reg-open-form" novalidate>
      <div class="form-field">
        <label class="form-label" for="reg-opening"><?= bilingual('رصيد الافتتاح النقدي (د.ب)', 'Opening cash (BHD)') ?></label>
        <input class="form-input reg-amount" id="reg-opening" name="opening_cash_bhd" inputmode="decimal" autocomplete="off" dir="ltr" placeholder="0.000" required>
        <?php if ($last !== null): ?>
          <button type="button" class="reg-hint" data-fill="#reg-opening" data-value="<?= format_fils_as_bhd((int) $last['counted_cash_fils']) ?>">
            <?= bilingual('آخر نقد معدود:', 'Last counted cash:') ?> <?= reg_money((int) $last['counted_cash_fils']) ?> · <?= bilingual('استخدمه', 'Use it') ?></button>
        <?php endif; ?>
      </div>
      <div class="form-field">
        <label class="form-label" for="reg-opened-by"><?= bilingual('الاسم (اختياري، غير موثّق)', 'Your name (optional, not verified)') ?></label>
        <input class="form-input" id="reg-opened-by" name="opened_by_name" maxlength="<?= REGISTER_NAME_MAX ?>" autocomplete="off" dir="auto">
      </div>
      <button type="submit" class="button button-primary reg-open-submit"><?= icon('wallet') ?><?= bilingual('فتح الصندوق', 'Open register') ?></button>
    </form>
    <p class="reg-error" role="alert" data-open-error hidden></p>
  </section>
<?php else:
    $figures = register_session_summary($db, $open);
    $f = $figures; ?>
  <section class="panel reg-status" aria-label="<?= escape_html(tx('حالة الصندوق', 'Register status')) ?>" data-live data-opened-at="<?= escape_html((new DateTimeImmutable($open['opened_at']))->format(DATE_ATOM)) ?>">
    <div class="reg-status-main">
      <?= reg_status_badge('open') ?>
      <dl class="reg-status-facts">
        <div><dt><?= bilingual('فُتح', 'Opened') ?></dt><dd><?= reg_time($open['opened_at']) ?> <span class="muted-text">· <?= reg_date($open['opened_at']) ?></span></dd></div>
        <div><dt><?= bilingual('المدة', 'Duration') ?></dt><dd data-duration><?= reg_duration_text($open['opened_at']) ?></dd></div>
        <div><dt><?= bilingual('رصيد الافتتاح', 'Opening cash') ?></dt><dd><?= reg_money((int) $open['opening_cash_fils']) ?> <?= bilingual('د.ب', 'BHD', 'span', 'muted-text') ?></dd></div>
        <?php if ($open['opened_by_name'] !== ''): ?><div><dt><?= bilingual('فتحه', 'Opened by') ?></dt><dd><?= reg_unverified($open['opened_by_name']) ?></dd></div><?php endif; ?>
      </dl>
    </div>
    <div class="reg-status-actions">
      <button type="button" class="button button-outline" data-move="cash_in"><?= icon('plus') ?><?= bilingual('إيداع نقدي', 'Cash in') ?></button>
      <button type="button" class="button button-outline" data-move="cash_out"><?= icon('minus') ?><?= bilingual('سحب نقدي', 'Cash out') ?></button>
      <button type="button" class="button button-primary" data-close-open><?= icon('lock') ?><?= bilingual('إقفال الصندوق', 'Close register') ?></button>
    </div>

    <form class="reg-move-form" id="reg-move-form" hidden novalidate>
      <input type="hidden" name="kind" value="cash_in">
      <p class="reg-move-title"><strong data-move-title-in><?= bilingual('إيداع نقدي في الصندوق', 'Cash into the register') ?></strong>
        <strong data-move-title-out hidden><?= bilingual('سحب نقدي من الصندوق', 'Cash out of the register') ?></strong></p>
      <div class="reg-move-fields">
        <div class="form-field"><label class="form-label" for="reg-move-amount"><?= bilingual('المبلغ (د.ب)', 'Amount (BHD)') ?></label>
          <input class="form-input reg-amount" id="reg-move-amount" name="amount_bhd" inputmode="decimal" autocomplete="off" dir="ltr" placeholder="0.000" required></div>
        <div class="form-field reg-move-reason"><label class="form-label" for="reg-move-reason"><?= bilingual('السبب', 'Reason') ?></label>
          <input class="form-input" id="reg-move-reason" name="reason" maxlength="<?= REGISTER_REASON_MAX ?>" autocomplete="off" dir="auto" required
                 data-ar-placeholder="مثال: فكة من الخزنة" data-en-placeholder="e.g. Change from the safe" placeholder="<?= escape_html(tx('مثال: فكة من الخزنة', 'e.g. Change from the safe')) ?>"></div>
        <div class="form-field"><label class="form-label" for="reg-move-name"><?= bilingual('الاسم (اختياري)', 'Name (optional)') ?></label>
          <input class="form-input" id="reg-move-name" name="entered_by_name" maxlength="<?= REGISTER_NAME_MAX ?>" autocomplete="off" dir="auto"></div>
      </div>
      <p class="reg-error" role="alert" data-move-error hidden></p>
      <div class="reg-actions">
        <button type="submit" class="button button-primary button-small"><?= bilingual('حفظ', 'Save') ?></button>
        <button type="button" class="button button-ghost button-small" data-move-cancel><?= bilingual('إلغاء', 'Cancel') ?></button>
      </div>
    </form>
  </section>

  <div class="reg-grid">
    <?php render_reg_cash($f, true); render_reg_sales($f, true); ?>
  </div>
  <?php render_reg_close_form($open, $figures, null); ?>
  <?php render_reg_movements(register_session_detail($db, $shop_id, $branch_id, (int) $open['id'])['movements']); ?>
<?php endif;

render_reg_history($history);
render_app_end($scripts);
