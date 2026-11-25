<?php
/*
 * "Download report": the button in a report page's header and its window (assets/js/report-download.js). The window shows
 * the report name, branch scope and period, lets the manager choose the sections (key figures, charts, each table, the
 * details list, the shop stamp) and downloads a real PDF from /report-pdf.php. CSV stays available per section on the page.
 *   $kind: sales | inventory | movements;  $sections: [[key, label], ...] (what this report offers to this account);
 *   $query: the page's current filters (the branch comes from the manager's scope on the server).
 */

require_once __DIR__ . '/../invoice_identity.php';

function report_download_button(): string
{
    return '<button type="button" class="button button-primary no-print" data-report-download-open aria-haspopup="dialog">'
        . icon('receipt-text') . bilingual('تحميل التقرير', 'Download report') . '</button>';
}

function render_report_download_dialog(array $account, string $kind, array $title, string $scope_html, string $period_html, array $sections, array $query): void
{
    $has_stamp = shop_stamp((int) $account['shop_id']) !== null;
    $content = array_values(array_filter($sections, fn ($s) => !str_starts_with($s[0], 'table:')));
    $tables = array_values(array_filter($sections, fn ($s) => str_starts_with($s[0], 'table:')));
    $check = fn (string $key, string $label_html) => '<label class="check-row"><input type="checkbox" name="sections[]" value="' . escape_html($key) . '" checked data-content> <span>' . $label_html . '</span></label>';
    ?>
    <dialog class="dialog report-download" id="report-download" aria-labelledby="report-download-title"
            data-report="<?= escape_html($kind) ?>" data-query="<?= escape_html(http_build_query($query)) ?>">
      <form method="dialog" class="report-download-form" novalidate>
        <div class="dialog-header"><h2 id="report-download-title"><?= bilingual('تحميل التقرير', 'Download report') ?></h2></div>
        <div class="dialog-body">
          <dl class="report-download-facts">
            <div><dt><?= bilingual('التقرير', 'Report') ?></dt><dd><?= bilingual(...$title) ?></dd></div>
            <div><dt><?= bilingual('الفرع', 'Branch') ?></dt><dd><?= $scope_html ?></dd></div>
            <div><dt><?= bilingual('الفترة', 'Period') ?></dt><dd><?= $period_html ?></dd></div>
          </dl>
          <div class="report-download-tools">
            <button type="button" class="button button-ghost button-small" data-select="all"><?= bilingual('تحديد الكل', 'Select all') ?></button>
            <button type="button" class="button button-ghost button-small" data-select="none"><?= bilingual('إلغاء التحديد', 'Clear selection') ?></button>
          </div>
          <fieldset class="report-download-group">
            <legend><?= bilingual('محتوى الملف', 'Contents') ?></legend>
            <?php foreach ($content as [$key, $label]): if ($key === 'details') continue; ?><?= $check($key, escape_html($label)) ?><?php endforeach; ?>
          </fieldset>
          <?php if ($tables !== []): ?>
            <fieldset class="report-download-group">
              <legend><?= bilingual('الجداول التفصيلية', 'Detailed tables') ?></legend>
              <?php foreach ($tables as [$key, $label]): ?><?= $check($key, escape_html($label)) ?><?php endforeach; ?>
            </fieldset>
          <?php endif; ?>
          <?php foreach ($content as [$key, $label]): if ($key !== 'details') continue; ?>
            <fieldset class="report-download-group">
              <legend><?= bilingual('التفاصيل الكاملة', 'Full details') ?></legend>
              <?= $check($key, escape_html($label) . ' <span class="muted-text small-text">' . escape_html(tx('(كل النتائج المطابقة للفلاتر)', '(every result that matches the filters)')) . '</span>') ?>
            </fieldset>
          <?php endforeach; ?>
          <fieldset class="report-download-group">
            <legend><?= bilingual('الختم', 'Stamp') ?></legend>
            <label class="check-row"><input type="checkbox" name="stamp" value="1"<?= $has_stamp ? ' checked' : '' ?>>
              <span><?= bilingual('ختم المحل', 'Shop stamp') ?>
                <span class="muted-text small-text"><?= $has_stamp ? bilingual('(الختم المحفوظ في الإعدادات)', '(the stamp saved in Settings)')
                    : bilingual('(لم يُضف ختم للمحل — سيُكتب ذلك في الملف)', '(no shop stamp yet — the file will say so)') ?></span></span></label>
          </fieldset>
          <p class="field-error" data-report-download-error role="alert"></p>
          <p class="report-download-status" data-report-download-status role="status" aria-live="polite"></p>
        </div>
        <div class="dialog-footer">
          <button type="button" class="button button-outline" data-report-download-cancel><?= translated('common.cancel') ?></button>
          <button type="submit" class="button button-primary" data-report-download-submit><?= icon('receipt-text') ?><?= bilingual('تحميل PDF', 'Download PDF') ?></button>
        </div>
      </form>
    </dialog>
    <?php
}
