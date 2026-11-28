<?php
/*
 * Shared views of the cash register (branch page public/register.php and manager page public/register-review.php):
 * money / time helpers, status and result badges, the figures cards, the closing form, the printable summary and the
 * branch history. Data comes from src/cash_register.php (and src/cash_register_review.php for the manager).
 */

require_once __DIR__ . '/../cash_register.php';

function reg_money(int $fils, bool $signed = false): string
{
    $text = format_fils_as_bhd_display($fils);
    if ($signed && $fils > 0) {
        $text = '+' . $text;
    }
    return '<span class="ltr num">' . $text . '</span>';
}

function reg_time(?string $time): string
{
    return $time === null ? '—' : '<span class="ltr num">' . (new DateTimeImmutable($time))->setTimezone(new DateTimeZone('Asia/Bahrain'))->format('H:i') . '</span>';
}

function reg_date(?string $time): string
{
    return $time === null ? '—' : '<span class="ltr num">' . (new DateTimeImmutable($time))->setTimezone(new DateTimeZone('Asia/Bahrain'))->format('Y-m-d') . '</span>';
}

function reg_duration_text(string $from, ?string $to = null): string
{
    $seconds = (new DateTimeImmutable($to ?? 'now'))->getTimestamp() - (new DateTimeImmutable($from))->getTimestamp();
    $minutes = max(0, intdiv($seconds, 60));
    $h = intdiv($minutes, 60);
    $m = $minutes % 60;
    return $h > 0 ? tx($h . ' س ' . $m . ' د', $h . ' h ' . $m . ' min') : tx($m . ' د', $m . ' min');
}

/** Result badge (balanced / shortage / surplus), with the amount unless it is already shown next to it. */
function reg_result_badge(?string $result, int $difference = 0, bool $with_amount = true): string
{
    $amount = $with_amount ? reg_money(abs($difference)) : '';
    return match ($result) {
        'balanced' => bilingual('مطابق', 'Balanced', 'span', 'badge badge-success'),
        'shortage' => '<span class="badge badge-danger reg-badge">' . bilingual('عجز', 'Shortage') . $amount . '</span>',
        'surplus' => '<span class="badge badge-warning reg-badge">' . bilingual('زيادة', 'Surplus') . $amount . '</span>',
        default => '<span class="muted-text">—</span>',
    };
}

function reg_status_badge(string $status, ?string $review = null): string
{
    if ($status === 'open') {
        return '<span class="reg-state reg-state-open"><span class="reg-dot" aria-hidden="true"></span>' . bilingual('مفتوح', 'Open') . '</span>';
    }
    return match ($status === 'returned' ? 'returned' : ($review ?? 'pending')) {
        'approved' => bilingual('معتمد', 'Approved', 'span', 'badge badge-success'),
        'returned' => bilingual('أُعيد للتصحيح', 'Returned for correction', 'span', 'badge badge-danger'),
        default => bilingual('بانتظار المراجعة', 'Pending review', 'span', 'badge badge-warning'),
    };
}

function reg_unverified(string $name): string
{
    return $name === '' ? '' : '<span dir="auto">' . escape_html($name) . '</span> <span class="reg-unverified">' . bilingual('(غير موثّق)', '(not verified)') . '</span>';
}

/** One "label · value" row of a figures list. $sign: '+', '−' or ''. */
function reg_row(string $ar, string $en, int $fils, string $sign = '', string $key = '', string $extra = ''): string
{
    return '<div class="reg-row"' . ($key !== '' ? ' data-row="' . $key . '"' : '') . '><dt>' . ($sign !== '' ? '<span class="reg-sign" aria-hidden="true">' . $sign . '</span>' : '')
        . bilingual($ar, $en) . $extra . '</dt><dd' . ($key !== '' ? ' data-fig="' . $key . '"' : '') . '>' . reg_money($fils) . '</dd></div>';
}

function reg_count(int $n, string $key = ''): string
{
    return ' <span class="reg-count"' . ($key !== '' ? ' data-fig-count="' . $key . '"' : '') . '>(<span class="num">' . $n . '</span>)</span>';
}

/** Cash in the drawer: opening + cash sales + cash in − cash refunds − cash out = expected. */
function render_reg_cash(array $f, bool $live): void
{
    ?>
    <section class="panel reg-card reg-cash" aria-labelledby="reg-cash-title">
      <h2 class="reg-card-title" id="reg-cash-title"><?= icon('banknote') ?><?= bilingual('النقد في الصندوق', 'Cash in the drawer') ?></h2>
      <dl class="reg-rows">
        <?= reg_row('رصيد الافتتاح', 'Opening cash', $f['opening_cash_fils'], '', $live ? 'opening_cash_fils' : '') ?>
        <?= reg_row('مبيعات نقدية', 'Cash sales', $f['cash_sales_fils'], '+', $live ? 'cash_sales_fils' : '', reg_count($f['cash_sales_count'], $live ? 'cash_sales_count' : '')) ?>
        <?= reg_row('إيداع نقدي', 'Cash in', $f['cash_in_fils'], '+', $live ? 'cash_in_fils' : '') ?>
        <?= reg_row('مرتجعات نقدية', 'Cash refunds', $f['cash_refunds_fils'], '−', $live ? 'cash_refunds_fils' : '') ?>
        <?= reg_row('سحب نقدي', 'Cash out', $f['cash_out_fils'], '−', $live ? 'cash_out_fils' : '') ?>
      </dl>
      <div class="reg-expected">
        <span><?= bilingual('النقد المتوقع', 'Expected cash') ?></span>
        <strong<?= $live ? ' data-fig="expected_cash_fils"' : '' ?>><?= reg_money($f['expected_cash_fils']) ?></strong>
        <?= bilingual('د.ب', 'BHD', 'span', 'reg-unit') ?>
      </div>
    </section>
    <?php
}

/** Card / bank (not in the drawer) and the shift's sales totals. */
function render_reg_sales(array $f, bool $live): void
{
    $refunds = $f['cash_refunds_fils'] + $f['card_refunds_fils'] + $f['bank_refunds_fils'];
    ?>
    <section class="panel reg-card" aria-labelledby="reg-sales-title">
      <h2 class="reg-card-title" id="reg-sales-title"><?= icon('credit-card') ?><?= bilingual('مبيعات الوردية', 'Shift sales') ?></h2>
      <dl class="reg-rows">
        <?= reg_row('مبيعات نقدية', 'Cash', $f['cash_sales_fils'], '', $live ? 'cash_sales_fils_2' : '', reg_count($f['cash_sales_count'], $live ? 'cash_sales_count_2' : '')) ?>
        <?= reg_row('بطاقة', 'Card', $f['card_sales_fils'], '', $live ? 'card_sales_fils' : '', reg_count($f['card_sales_count'], $live ? 'card_sales_count' : '')) ?>
        <?= reg_row('تحويل بنكي', 'Bank transfer', $f['bank_sales_fils'], '', $live ? 'bank_sales_fils' : '', reg_count($f['bank_sales_count'], $live ? 'bank_sales_count' : '')) ?>
      </dl>
      <dl class="reg-rows reg-rows-minor">
        <?= reg_row('إجمالي المبيعات', 'Gross sales', $f['gross_sales_fils'], '', $live ? 'gross_sales_fils' : '') ?>
        <?= reg_row('الخصومات', 'Discounts', $f['discount_fils'], '', $live ? 'discount_fils' : '') ?>
        <?= reg_row('ضريبة القيمة المضافة', 'VAT', $f['vat_fils'], '', $live ? 'vat_fils' : '') ?>
        <?= reg_row('المرتجعات (كل الطرق)', 'Refunds (all methods)', $refunds, '', $live ? 'refunds_all_fils' : '') ?>
        <?= reg_row('صافي المبيعات', 'Net sales', $f['net_sales_fils'], '', $live ? 'net_sales_fils' : '') ?>
      </dl>
      <p class="reg-footnote"><?= bilingual('البطاقة والتحويل البنكي لا يدخلان النقد في الصندوق.', 'Card and bank transfer amounts are not cash in the drawer.') ?></p>
    </section>
    <?php
}

function render_reg_movements(array $movements): void
{
    if ($movements === []) {
        return;
    }
    ?>
    <section class="panel reg-card reg-wide" aria-labelledby="reg-moves-title">
      <h2 class="reg-card-title" id="reg-moves-title"><?= bilingual('حركات النقد', 'Cash movements') ?></h2>
      <div class="table-wrapper"><table class="data-table reg-table">
        <thead><tr><th scope="col"><?= bilingual('الوقت', 'Time') ?></th><th scope="col"><?= bilingual('النوع', 'Type') ?></th>
          <th scope="col"><?= bilingual('المبلغ (د.ب)', 'Amount (BHD)') ?></th><th scope="col"><?= bilingual('السبب', 'Reason') ?></th></tr></thead>
        <tbody>
          <?php foreach ($movements as $m): ?>
            <tr><td><?= reg_time($m['created_at']) ?></td>
              <td><?= $m['kind'] === 'cash_in' ? bilingual('إيداع', 'Cash in', 'span', 'badge badge-info') : bilingual('سحب', 'Cash out', 'span', 'badge badge-neutral') ?></td>
              <td><?= reg_money((int) $m['amount_fils']) ?></td>
              <td><span dir="auto"><?= escape_html($m['reason']) ?></span><?php if ($m['entered_by_name'] !== ''): ?> · <?= reg_unverified($m['entered_by_name']) ?><?php endif; ?></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table></div>
    </section>
    <?php
}

/** The closing form (open session, or a session the manager returned for a corrected count). */
function render_reg_close_form(array $session, array $figures, ?array $returned_closing): void
{
    ?>
    <section class="panel reg-close" id="close" aria-labelledby="reg-close-title" <?= $returned_closing === null ? 'hidden' : '' ?>
             data-session="<?= (int) $session['id'] ?>" data-expected="<?= (int) $figures['expected_cash_fils'] ?>" data-key="<?= escape_html($figures['summary_key'] ?? '') ?>">
      <div class="reg-close-head">
        <h2 class="reg-card-title" id="reg-close-title"><?= icon('lock') ?><?= $returned_closing === null ? bilingual('إقفال الصندوق', 'Close the register')
            : bilingual('تصحيح العدّ', 'Correct the count') ?></h2>
        <?php if ($returned_closing !== null && $returned_closing['review_note'] !== ''): ?>
          <p class="reg-manager-note"><?= bilingual('ملاحظة المدير: ', 'Manager\'s note: ') ?><span dir="auto"><?= escape_html($returned_closing['review_note']) ?></span></p>
        <?php endif; ?>
      </div>
      <form class="reg-close-form" id="reg-close-form" novalidate>
        <div class="reg-close-count">
          <label class="form-label" for="reg-counted"><?= bilingual('النقد المعدود فعليًا (د.ب)', 'Cash counted (BHD)') ?></label>
          <input class="form-input reg-amount" id="reg-counted" name="counted_cash_bhd" inputmode="decimal" autocomplete="off" dir="ltr" placeholder="0.000" required>
          <details class="reg-denoms" id="reg-denoms">
            <summary><?= icon('banknote') ?><?= bilingual('عدّ الأوراق والعملات (اختياري)', 'Count notes and coins (optional)') ?></summary>
            <div class="reg-denom-grid">
              <?php foreach (REGISTER_DENOMINATIONS as $value): ?>
                <?php $label = $value >= 500 ? rtrim(rtrim(format_fils_as_bhd($value), '0'), '.') : (string) $value; ?>
                <label class="reg-denom">
                  <span class="reg-denom-face <?= $value >= 500 ? 'is-note' : 'is-coin' ?>"><span class="ltr num"><?= $label ?></span>
                    <small><?= $value >= 500 ? bilingual('د.ب', 'BHD') : bilingual('فلس', 'fils') ?></small></span>
                  <input class="form-input" type="number" min="0" step="1" inputmode="numeric" data-denom="<?= $value ?>" placeholder="0" aria-label="<?= escape_html($label . ' ' . ($value >= 500 ? tx('د.ب', 'BHD') : tx('فلس', 'fils'))) ?>">
                  <span class="reg-denom-sum ltr num" data-denom-sum>0.000</span>
                </label>
              <?php endforeach; ?>
            </div>
            <p class="reg-footnote"><?= bilingual('عند العدّ هنا يُحسب المبلغ المعدود تلقائيًا.', 'When you count here, the counted cash is filled in for you.') ?></p>
          </details>
        </div>
        <div class="reg-compare" aria-live="polite">
          <div><span><?= bilingual('المتوقع', 'Expected') ?></span><strong data-close-expected><?= reg_money($figures['expected_cash_fils']) ?></strong></div>
          <div><span><?= bilingual('المعدود', 'Counted') ?></span><strong data-close-counted>—</strong></div>
          <div class="reg-compare-diff"><span><?= bilingual('الفرق', 'Difference') ?></span><strong data-close-diff>—</strong><span data-close-result></span></div>
        </div>
        <div class="reg-close-fields">
          <div class="form-field">
            <label class="form-label" for="reg-note" data-note-label>
              <span data-note-optional><?= bilingual('ملاحظة (اختياري)', 'Note (optional)') ?></span>
              <span data-note-required hidden><?= bilingual('سبب الفرق (مطلوب)', 'Reason for the difference (required)') ?></span>
            </label>
            <textarea class="form-input" id="reg-note" name="note" rows="2" maxlength="<?= REGISTER_NOTE_MAX ?>" dir="auto"></textarea>
          </div>
          <div class="form-field">
            <label class="form-label" for="reg-counted-by"><?= bilingual('اسم من قام بالعدّ (اختياري، غير موثّق)', 'Counted by (optional, not verified)') ?></label>
            <input class="form-input" id="reg-counted-by" name="counted_by_name" maxlength="<?= REGISTER_NAME_MAX ?>" autocomplete="off" dir="auto">
          </div>
        </div>
        <p class="reg-error" role="alert" data-close-error hidden></p>
        <div class="reg-actions">
          <button type="submit" class="button button-primary" data-close-submit><?= icon('lock') ?><?= bilingual('تأكيد الإقفال', 'Confirm closing') ?></button>
          <?php if ($returned_closing === null): ?>
            <button type="button" class="button button-ghost" data-close-cancel><?= bilingual('إلغاء', 'Cancel') ?></button>
          <?php endif; ?>
        </div>
      </form>
    </section>
    <?php
}

/** Printable summary of one session (the latest count; earlier revisions listed under it). */
function render_reg_report(array $detail, array $shop): void
{
    $s = $detail['session'];
    $c = $detail['closings'][0] ?? null;
    $f = $detail['figures'];
    ?>
    <article class="panel reg-report" aria-labelledby="reg-report-title">
      <header class="reg-report-head">
        <div>
          <p class="reg-report-shop"><?= bilingual_field($shop, 'name') ?> · <?= bilingual_field(['name_ar' => $s['branch_name_ar'], 'name_en' => $s['branch_name_en']], 'name') ?></p>
          <h2 id="reg-report-title"><?= bilingual('ملخص إقفال الصندوق', 'Register closing summary') ?> <span class="ltr num">#<?= (int) $s['id'] ?></span></h2>
          <p class="reg-report-meta">
            <?= bilingual('يوم العمل', 'Business day') ?> <span class="ltr num"><?= escape_html($s['business_date']) ?></span> ·
            <?= bilingual('فُتح', 'Opened') ?> <?= reg_time($s['opened_at']) ?>
            <?php if ($s['closed_at'] !== null): ?> · <?= bilingual('أُقفل', 'Closed') ?> <?= reg_time($c['submitted_at'] ?? $s['closed_at']) ?>
              · <?= reg_duration_text($s['opened_at'], $s['closed_at']) ?><?php endif; ?>
          </p>
        </div>
        <div class="reg-report-status"><?= reg_status_badge($s['status'], $c['review_status'] ?? null) ?></div>
      </header>

      <div class="reg-report-body">
        <section>
          <h3><?= bilingual('النقد في الصندوق', 'Cash in the drawer') ?></h3>
          <dl class="reg-rows">
            <?= reg_row('رصيد الافتتاح', 'Opening cash', $f['opening_cash_fils']) ?>
            <?= reg_row('مبيعات نقدية', 'Cash sales', $f['cash_sales_fils'], '+', '', reg_count($f['cash_sales_count'])) ?>
            <?= reg_row('إيداع نقدي', 'Cash in', $f['cash_in_fils'], '+') ?>
            <?= reg_row('مرتجعات نقدية', 'Cash refunds', $f['cash_refunds_fils'], '−') ?>
            <?= reg_row('سحب نقدي', 'Cash out', $f['cash_out_fils'], '−') ?>
            <div class="reg-row reg-row-total"><dt><?= bilingual('النقد المتوقع', 'Expected cash') ?></dt><dd><?= reg_money($f['expected_cash_fils']) ?></dd></div>
            <?php if ($c !== null): ?>
              <div class="reg-row reg-row-total"><dt><?= bilingual('النقد المعدود', 'Cash counted') ?></dt><dd><?= reg_money((int) $c['counted_cash_fils']) ?></dd></div>
              <div class="reg-row reg-row-diff reg-<?= escape_html($c['result']) ?>"><dt><?= bilingual('الفرق', 'Difference') ?></dt>
                <dd><?= reg_money((int) $c['difference_fils'], true) ?> <?= reg_result_badge($c['result'], (int) $c['difference_fils'], false) ?></dd></div>
            <?php endif; ?>
          </dl>
        </section>
        <section>
          <h3><?= bilingual('مبيعات الوردية', 'Shift sales') ?></h3>
          <dl class="reg-rows">
            <?= reg_row('بطاقة', 'Card', $f['card_sales_fils'], '', '', reg_count($f['card_sales_count'])) ?>
            <?= reg_row('تحويل بنكي', 'Bank transfer', $f['bank_sales_fils'], '', '', reg_count($f['bank_sales_count'])) ?>
            <?= reg_row('إجمالي المبيعات', 'Gross sales', $f['gross_sales_fils']) ?>
            <?= reg_row('الخصومات', 'Discounts', $f['discount_fils']) ?>
            <?= reg_row('ضريبة القيمة المضافة', 'VAT', $f['vat_fils']) ?>
            <?= reg_row('المرتجعات (كل الطرق)', 'Refunds (all methods)', $f['cash_refunds_fils'] + $f['card_refunds_fils'] + $f['bank_refunds_fils']) ?>
            <?= reg_row('صافي المبيعات', 'Net sales', $f['net_sales_fils']) ?>
          </dl>
        </section>
      </div>

      <?php if ($c !== null && $c['denominations'] !== null): ?>
        <?php $pieces = json_decode((string) $c['denominations'], true) ?: []; krsort($pieces, SORT_NUMERIC);   // largest note first ?>
        <section class="reg-report-denoms">
          <h3><?= bilingual('الأوراق والعملات', 'Notes and coins') ?></h3>
          <ul>
            <?php foreach ($pieces as $value => $n): ?>
              <li><span class="ltr num"><?= $value >= 500 ? rtrim(rtrim(format_fils_as_bhd((int) $value), '0'), '.') . ' BHD' : (int) $value . ' fils' ?></span> × <span class="num"><?= (int) $n ?></span>
                = <?= reg_money((int) $value * (int) $n) ?></li>
            <?php endforeach; ?>
          </ul>
        </section>
      <?php endif; ?>

      <dl class="reg-report-people">
        <?php if ($s['opened_by_name'] !== ''): ?><div><dt><?= bilingual('فتحه', 'Opened by') ?></dt><dd><?= reg_unverified($s['opened_by_name']) ?></dd></div><?php endif; ?>
        <?php if ($c !== null && $c['counted_by_name'] !== ''): ?><div><dt><?= bilingual('عدّه', 'Counted by') ?></dt><dd><?= reg_unverified($c['counted_by_name']) ?></dd></div><?php endif; ?>
        <?php if ($c !== null && $c['note'] !== ''): ?><div><dt><?= bilingual('ملاحظة', 'Note') ?></dt><dd dir="auto"><?= escape_html($c['note']) ?></dd></div><?php endif; ?>
        <?php if ($c !== null && $c['review_note'] !== ''): ?><div><dt><?= bilingual('ملاحظة المدير', 'Manager\'s note') ?></dt><dd dir="auto"><?= escape_html($c['review_note']) ?></dd></div><?php endif; ?>
        <div><dt><?= bilingual('الحساب', 'Account') ?></dt><dd><?= bilingual('حساب الفرع المشترك', 'Shared branch account') ?></dd></div>
      </dl>

      <?php if (count($detail['closings']) > 1 || ($c !== null && $c['review_status'] !== 'pending')): ?>
        <section class="reg-report-revisions">
          <h3><?= bilingual('العدّات وسجل المراجعة', 'Counts and review history') ?></h3>
          <ol class="reg-timeline">
            <?php foreach (array_reverse($detail['closings']) as $rev): ?>
              <li>
                <p><strong><?= bilingual('العدّ', 'Count') ?> <span class="num"><?= (int) $rev['revision'] ?></span></strong>
                  · <?= reg_date($rev['submitted_at']) ?> <?= reg_time($rev['submitted_at']) ?>
                  · <?= reg_money((int) $rev['counted_cash_fils']) ?> <?= bilingual('د.ب', 'BHD') ?> · <?= reg_result_badge($rev['result'], (int) $rev['difference_fils']) ?></p>
                <?php if ($rev['review_status'] !== 'pending'): ?>
                  <p class="reg-timeline-review"><?= $rev['review_status'] === 'approved' ? bilingual('اعتمده', 'Approved by') : bilingual('أعاده للتصحيح', 'Returned by') ?>
                    <?= bilingual_field(['name_ar' => (string) $rev['reviewer_name_ar'], 'name_en' => (string) ($rev['reviewer_name_en'] ?: $rev['reviewer_name_ar'])], 'name') ?>
                    · <?= reg_date($rev['reviewed_at']) ?> <?= reg_time($rev['reviewed_at']) ?>
                    <?php if ($rev['review_note'] !== ''): ?> · <span dir="auto">«<?= escape_html($rev['review_note']) ?>»</span><?php endif; ?></p>
                <?php else: ?>
                  <p class="reg-timeline-review muted-text"><?= bilingual('بانتظار مراجعة المدير', 'Waiting for the manager\'s review') ?></p>
                <?php endif; ?>
              </li>
            <?php endforeach; ?>
          </ol>
        </section>
      <?php endif; ?>
      <div class="reg-signatures" aria-hidden="true">
        <div><span><?= bilingual('العدّ', 'Counted by') ?></span><i></i><small><?= $c !== null && $c['counted_by_name'] !== '' ? escape_html($c['counted_by_name']) : '&nbsp;' ?></small></div>
        <div><span><?= bilingual('المراجعة', 'Reviewed by') ?></span><i></i><small><?= $c !== null && $c['reviewer_name_ar'] !== null
            ? bilingual_field(['name_ar' => (string) $c['reviewer_name_ar'], 'name_en' => (string) ($c['reviewer_name_en'] ?: $c['reviewer_name_ar'])], 'name') : '&nbsp;' ?></small></div>
      </div>
      <p class="reg-print-foot"><?= bilingual('طُبع من مُصاغ', 'Printed from Musagh') ?> · <span class="ltr num"><?= (new DateTimeImmutable('now', new DateTimeZone('Asia/Bahrain')))->format('Y-m-d H:i') ?></span></p>
    </article>
    <?php
}

function render_reg_history(array $history): void
{
    ?>
    <section class="panel reg-card reg-wide reg-history no-print" aria-labelledby="reg-history-title">
      <h2 class="reg-card-title" id="reg-history-title"><?= icon('history') ?><?= bilingual('الورديات السابقة', 'Previous sessions') ?></h2>
      <?php if ($history['rows'] === []): ?>
        <p class="muted-text small-text"><?= bilingual('لا توجد ورديات بعد.', 'No sessions yet.') ?></p>
      <?php else: ?>
        <div class="table-wrapper"><table class="data-table reg-table">
          <thead><tr>
            <th scope="col"><?= bilingual('يوم العمل', 'Business day') ?></th><th scope="col"><?= bilingual('الوردية', 'Shift') ?></th>
            <th scope="col"><?= bilingual('الافتتاح', 'Opening') ?></th><th scope="col"><?= bilingual('المتوقع', 'Expected') ?></th>
            <th scope="col"><?= bilingual('المعدود', 'Counted') ?></th><th scope="col"><?= bilingual('النتيجة', 'Result') ?></th>
            <th scope="col"><?= bilingual('الحالة', 'Status') ?></th><th scope="col"><span class="visually-hidden"><?= bilingual('عرض', 'View') ?></span></th>
          </tr></thead>
          <tbody>
            <?php foreach ($history['rows'] as $r): ?>
              <tr>
                <td class="ltr num"><?= escape_html($r['business_date']) ?></td>
                <td><?= reg_time($r['opened_at']) ?> – <?= $r['closed_at'] === null ? bilingual('الآن', 'now') : reg_time($r['closed_at']) ?></td>
                <td><?= reg_money((int) $r['opening_cash_fils']) ?></td>
                <td><?= $r['expected_cash_fils'] === null ? '—' : reg_money((int) $r['expected_cash_fils']) ?></td>
                <td><?= $r['counted_cash_fils'] === null ? '—' : reg_money((int) $r['counted_cash_fils']) ?></td>
                <td><?= reg_result_badge($r['result'], (int) ($r['difference_fils'] ?? 0)) ?></td>
                <td><?= reg_status_badge($r['status'], $r['review_status']) ?></td>
                <td><a class="button button-ghost button-small" href="/register.php?session=<?= (int) $r['id'] ?>"><?= bilingual('عرض', 'View') ?></a></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table></div>
        <?php if ($history['pages'] > 1): ?>
          <div class="pagination">
            <span class="muted-text small-text num"><?= $history['page'] ?> / <?= $history['pages'] ?></span>
            <span class="pagination-links">
              <?php if ($history['page'] > 1): ?><a class="button button-outline button-small" href="/register.php?page=<?= $history['page'] - 1 ?>#reg-history-title"><?= translated('common.previous') ?></a><?php endif; ?>
              <?php if ($history['page'] < $history['pages']): ?><a class="button button-outline button-small" href="/register.php?page=<?= $history['page'] + 1 ?>#reg-history-title"><?= translated('common.next') ?></a><?php endif; ?>
            </span>
          </div>
        <?php endif; ?>
      <?php endif; ?>
    </section>
    <?php
}
