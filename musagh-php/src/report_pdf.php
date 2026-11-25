<?php
/*
 * Real PDF files for the reports (public/report-pdf.php). A report document (src/report_documents.php) is written as
 * a print-only HTML page - the site's own font (Tajawal) and the shop's logo / stamp embedded as data, no menus, buttons,
 * scroll bars or web address - and headless Chrome turns it into a PDF on the server:
 *   - real text (selectable and searchable), embedded Arabic font, numbers left-to-right with 3 decimals for money;
 *   - page numbers ("Page 2 of 5"), table headers repeated on every page, titles kept with their content, wide tables on
 *     landscape pages;
 *   - the shop's saved stamp only when it was chosen; without a saved stamp: "No shop stamp has been added".
 * The Chrome / Edge program: config.local.php 'chrome_path', or the MUSAGH_CHROME_PATH environment variable, or the
 * usual install folders. Without it the download says so clearly (no print window instead).
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/branding.php';
require_once __DIR__ . '/invoice_identity.php';
require_once __DIR__ . '/views/i18n.php';

const REPORT_PDF_TIMEOUT_SECONDS = 90;

function report_pdf_browser_path(): ?string
{
    $candidates = array_filter([
        (load_config() ?? [])['chrome_path'] ?? null,
        getenv('MUSAGH_CHROME_PATH') ?: null,
        'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
        'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
        'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
        'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
        '/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser', '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    ]);
    foreach ($candidates as $path) {
        if (is_string($path) && is_file($path)) {
            return $path;
        }
    }
    return null;
}

/** The site font as embedded @font-face rules (Arabic and Latin parts, regular and bold). */
function report_pdf_fonts(): string
{
    $folder = __DIR__ . '/../public/assets/fonts/tajawal/';
    $ranges = ['arabic' => 'U+0600-06FF, U+0750-077F, U+0870-08FF, U+FB50-FDFF, U+FE70-FEFF',
        'latin' => 'U+0000-00FF, U+0131, U+0152-0153, U+02BB-02BC, U+02C6, U+02DA, U+02DC, U+2000-206F, U+20AC, U+2122, U+2191, U+2193, U+2212, U+2215, U+FEFF, U+FFFD'];
    $css = '';
    foreach ($ranges as $script => $range) {
        foreach ([400, 700] as $weight) {
            $file = $folder . "tajawal-{$script}-{$weight}.woff2";
            if (is_file($file)) {
                $css .= '@font-face{font-family:"Tajawal";font-weight:' . $weight . ';src:url(data:font/woff2;base64,' . base64_encode((string) file_get_contents($file))
                    . ') format("woff2");unicode-range:' . $range . ';}';
            }
        }
    }
    return $css;
}

function report_pdf_image(?array $file): ?string
{
    return $file === null ? null : 'data:' . $file['type'] . ';base64,' . base64_encode($file['bytes']);
}

/** "1298.102 د.ب" -> the number isolated left-to-right, then the unit, in the right order in both languages. */
function report_pdf_value(string $value): string
{
    $e = fn (string $t) => htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    if (preg_match('/^(-?[0-9][0-9.,]*%?)(\s+.+)$/u', $value, $m)) {
        return '<bdi dir="ltr">' . $e($m[1]) . '</bdi>' . $e($m[2]);
    }
    return '<bdi>' . $e($value) . '</bdi>';
}

/** "12.345" stays one left-to-right run inside Arabic text. */
function report_pdf_cell(string $text, string $align): string
{
    $html = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return $align === 'num' ? '<bdi dir="ltr">' . $html . '</bdi>' : '<bdi>' . $html . '</bdi>';
}

/** One table (title kept with it; header repeated on each page; wide tables on landscape pages). */
function report_pdf_table(array $table, bool $landscape): string
{
    $e = fn (string $t) => htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html = '<section class="block' . ($landscape ? ' landscape' : '') . (count($table['rows']) <= 12 ? ' keep' : '') . '"><h2>' . $e($table['title']) . '</h2>';
    if ($table['rows'] === []) {
        return $html . '<p class="empty">' . $e(tx('لا توجد بيانات لهذه الفلاتر.', 'No data for these filters.')) . '</p></section>';
    }
    $html .= '<table><thead><tr>';
    foreach ($table['columns'] as $i => [$label, $align]) {
        $html .= '<th class="' . ($i === 0 ? 'first' : $align) . '">' . $e($label) . '</th>';
    }
    $html .= '</tr></thead><tbody>';
    foreach ($table['rows'] as $row) {
        $html .= '<tr>';
        foreach ($row as $i => $cell) {
            $align = $table['columns'][$i][1] ?? 'text';
            $html .= '<td class="' . ($i === 0 ? 'first' : $align) . '">' . report_pdf_cell((string) $cell, $align) . '</td>';
        }
        $html .= '</tr>';
    }
    $html .= '</tbody>';
    if (!empty($table['foot'])) {
        $html .= '<tfoot><tr>';
        foreach ($table['foot'] as $i => $cell) {
            $align = $table['columns'][$i][1] ?? 'text';
            $html .= '<td class="' . ($i === 0 ? 'first' : $align) . '">' . report_pdf_cell((string) $cell, $align) . '</td>';
        }
        $html .= '</tr></tfoot>';
    }
    return $html . '</table></section>';
}

/** A horizontal bar chart: name, a calm bar, the value at a fixed place. A zero is written as zero, with no bar. */
function report_pdf_chart(array $chart): string
{
    $e = fn (string $t) => htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $max = max(1, ...array_map(fn ($r) => (int) $r[1], $chart['rows'] ?: [[0, 0]]));
    $html = '<section class="block chart"><h2>' . $e($chart['title']) . '</h2>';
    if ($chart['rows'] === []) {
        return $html . '<p class="empty">' . $e(tx('لا توجد بيانات لهذه الفلاتر.', 'No data for these filters.')) . '</p></section>';
    }
    $html .= '<div class="bars">';
    foreach ($chart['rows'] as [$label, $value, $display]) {
        $width = $value > 0 ? max(0.6, round($value * 100 / $max, 2)) : 0;
        $html .= '<div class="bar-row"><span class="bar-label"><bdi>' . $e((string) $label) . '</bdi></span><span class="bar-track">'
            . ($width > 0 ? '<span class="bar" style="width:' . $width . '%"></span>' : '') . '</span>'
            . '<span class="bar-value' . ($value === 0 ? ' zero' : '') . '"><bdi dir="ltr">' . $e((string) $display) . '</bdi></span></div>';
    }
    return $html . '</div></section>';
}

/**
 * The print HTML for a document. $sections: chosen keys (summary, charts, table:<key>, details); $with_stamp: the stamp
 * block was chosen. $shop: the shop row (names, contact, CR, logo / stamp files).
 */
function render_report_pdf_html(array $doc, array $shop, array $sections, bool $with_stamp, string $language): string
{
    $e = fn (?string $t) => htmlspecialchars((string) $t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $rtl = $language === 'ar';
    $logo = report_pdf_image(resolve_logo((int) $shop['id'], null) ? read_logo_file((string) resolve_logo((int) $shop['id'], null)['file'], 'shop') : null);
    $shop_name = $rtl ? $shop['name_ar'] : ($shop['name_en'] ?: $shop['name_ar']);
    $address = $rtl ? ($shop['address_ar'] ?? '') : (($shop['address_en'] ?? '') ?: ($shop['address_ar'] ?? ''));
    $contact = array_filter([$address, $shop['phone'] ?? '', $shop['email'] ?? '', ($shop['cr_number'] ?? '') !== '' ? tx('س.ت ', 'CR ') . $shop['cr_number'] : '']);
    $generated = (new DateTimeImmutable('now', new DateTimeZone('Asia/Bahrain')))->format('Y-m-d H:i');
    $footer = $e($shop_name . ' · ' . $doc['title']);
    $page_word = $rtl ? '"صفحة " counter(page) " من " counter(pages)' : '"Page " counter(page) " of " counter(pages)';

    $body = '<header class="doc-head">'
        . ($logo ? '<img class="logo" src="' . $logo . '" alt="">' : '')
        . '<div class="shop"><div class="shop-name">' . $e($shop_name) . '</div>'
        . ($contact !== [] ? '<div class="contact">' . implode(' · ', array_map(fn ($c) => '<bdi>' . $e($c) . '</bdi>', $contact)) . '</div>' : '') . '</div></header>'
        . '<div class="doc-title"><h1>' . $e($doc['title']) . '</h1><dl>'
        . '<div><dt>' . $e(tx('النطاق', 'Scope')) . '</dt><dd>' . $e($doc['scope']) . '</dd></div>'
        . ($doc['period'] ? '<div><dt>' . $e(tx('الفترة', 'Period')) . '</dt><dd><bdi>' . $e($doc['period']) . '</bdi></dd></div>' : '')
        . '<div><dt>' . $e(tx('تاريخ الإنشاء', 'Generated')) . '</dt><dd><bdi dir="ltr">' . $e($generated) . '</bdi></dd></div></dl>'
        . implode('', array_map(fn ($note) => '<p class="note">' . $e($note) . '</p>', $doc['notes'])) . '</div>';

    if (in_array('summary', $sections, true) && $doc['kpis'] !== []) {
        $body .= '<section class="block"><h2>' . $e(tx('ملخص المؤشرات', 'Key figures')) . '</h2><div class="kpis">';
        foreach ($doc['kpis'] as [$label, $value, $hint]) {
            $body .= '<div class="kpi"><div class="kpi-label">' . $e($label) . '</div><div class="kpi-value">' . report_pdf_value($value) . '</div>'
                . ($hint !== '' ? '<div class="kpi-hint"><bdi>' . $e($hint) . '</bdi></div>' : '') . '</div>';
        }
        $body .= '</div></section>';
    }
    if (in_array('charts', $sections, true)) {
        foreach ($doc['charts'] as $chart) {
            $body .= report_pdf_chart($chart);
        }
    }
    foreach ($doc['tables'] as $table) {
        if (in_array('table:' . $table['key'], $sections, true)) {
            $body .= report_pdf_table($table, $table['wide'] && count($table['columns']) > 6);
        }
    }
    if (in_array('details', $sections, true) && $doc['details'] !== null) {
        $body .= report_pdf_table($doc['details'], count($doc['details']['columns']) > 6);
    }
    if ($with_stamp) {
        $stamp = shop_stamp((int) $shop['id']);
        $stamp_image = $stamp === null ? null : report_pdf_image(read_logo_file($stamp['file'], 'stamp'));
        $body .= '<section class="stamp-block"><div class="stamp-label">' . $e(tx('ختم المحل', 'Shop stamp')) . '</div>'
            . ($stamp_image ? '<img class="stamp" src="' . $stamp_image . '" alt="">' : '<p class="empty">' . $e(tx('لم يُضف ختم للمحل.', 'No shop stamp has been added.')) . '</p>')
            . '</section>';
    }

    $css = report_pdf_fonts() . '
      @page { size: A4; margin: 16mm 14mm 18mm;
        @bottom-center { content: ' . $page_word . '; font-family: "Tajawal", sans-serif; font-size: 8.5pt; color: #6b7280; }
        @bottom-' . ($rtl ? 'right' : 'left') . ' { content: "' . addslashes($footer) . '"; font-family: "Tajawal", sans-serif; font-size: 8pt; color: #9ca3af; } }
      @page wide { size: A4 landscape; }
      * { box-sizing: border-box; }
      html { font-family: "Tajawal", "Segoe UI", sans-serif; font-size: 10pt; color: #111827; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
      body { margin: 0; font-variant-numeric: tabular-nums; line-height: 1.45; }
      bdi { unicode-bidi: isolate; }
      .doc-head { display: flex; align-items: center; gap: 12px; padding-bottom: 10px; border-bottom: 2px solid #e5e7eb; }
      .logo { max-height: 46px; max-width: 120px; object-fit: contain; }
      .shop-name { font-size: 14pt; font-weight: 700; }
      .contact { font-size: 8.5pt; color: #4b5563; }
      .doc-title { margin: 12px 0 6px; }
      h1 { font-size: 16pt; margin: 0 0 6px; }
      .doc-title dl { margin: 0; display: grid; gap: 2px; font-size: 9pt; }
      .doc-title dl div { display: flex; gap: 6px; } .doc-title dt { color: #6b7280; min-width: 70px; } .doc-title dd { margin: 0; }
      .block { margin-top: 16px; break-inside: auto; }
      .block.landscape { page: wide; }
      h2 { font-size: 11.5pt; margin: 0 0 6px; break-after: avoid; }
      .chart, .kpis, .stamp-block, .block.keep { break-inside: avoid; }
      .kpis { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; }
      .kpi { border: 1px solid #e5e7eb; border-radius: 6px; padding: 7px 9px; }
      .kpi-label { font-size: 8.5pt; color: #4b5563; } .kpi-value { font-size: 13pt; font-weight: 700; } .kpi-hint { font-size: 8pt; color: #6b7280; }
      .bars { display: grid; gap: 4px; }
      .bar-row { display: grid; grid-template-columns: 34% 1fr 22%; align-items: center; gap: 8px; break-inside: avoid; }
      .bar-label { overflow-wrap: anywhere; }
      .bar-track { height: 9px; }
      .bar { display: block; height: 9px; background: #3d5a80; border-radius: 2px; }
      .bar-value { text-align: ' . ($rtl ? 'left' : 'right') . '; font-weight: 700; } .bar-value.zero { color: #9ca3af; font-weight: 400; }
      table { width: 100%; border-collapse: collapse; font-size: 9pt; }
      thead { display: table-header-group; } tfoot { display: table-row-group; }
      tr { break-inside: avoid; }
      th { background: #f3f4f6; font-weight: 700; color: #374151; }
      th, td { border-bottom: 1px solid #e5e7eb; padding: 4px 6px; text-align: ' . ($rtl ? 'right' : 'left') . '; vertical-align: top; }
      th.num, td.num { text-align: ' . ($rtl ? 'left' : 'right') . '; white-space: nowrap; }
      td.first { font-weight: 600; } tfoot td { font-weight: 700; border-top: 1.5px solid #9ca3af; background: #fafafa; }
      .empty, .note { color: #6b7280; font-size: 8.5pt; }
      .note { margin: 6px 0 0; }
      .stamp-block { margin-top: 22px; display: flex; flex-direction: column; align-items: ' . ($rtl ? 'flex-start' : 'flex-end') . '; gap: 4px; }
      .stamp-label { font-size: 9pt; color: #4b5563; } .stamp { width: 34mm; height: 34mm; object-fit: contain; }';

    return '<!doctype html><html lang="' . $language . '" dir="' . ($rtl ? 'rtl' : 'ltr') . '"><head><meta charset="utf-8"><title>' . $e($doc['title'])
        . '</title><style>' . $css . '</style></head><body>' . $body . '</body></html>';
}

/** Runs headless Chrome on the HTML and returns the PDF bytes, or ['error' => code]. */
function report_html_to_pdf(string $html): array
{
    $browser = report_pdf_browser_path();
    if ($browser === null) {
        return ['error' => 'PDF_BROWSER_MISSING'];
    }
    $work = rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'musagh-report-' . bin2hex(random_bytes(8));
    if (!mkdir($work, 0700, true)) {
        return ['error' => 'PDF_FAILED'];
    }
    $source = $work . DIRECTORY_SEPARATOR . 'report.html';
    $target = $work . DIRECTORY_SEPARATOR . 'report.pdf';
    file_put_contents($source, $html);
    $url = 'file:///' . str_replace('\\', '/', $source);
    $process = proc_open([$browser, '--headless=new', '--disable-gpu', '--no-first-run', '--no-default-browser-check', '--disable-extensions',
        '--disable-background-networking', '--user-data-dir=' . $work . DIRECTORY_SEPARATOR . 'profile', '--no-pdf-header-footer',
        '--print-to-pdf=' . $target, $url], [1 => ['file', $work . DIRECTORY_SEPARATOR . 'out.txt', 'w'], 2 => ['file', $work . DIRECTORY_SEPARATOR . 'err.txt', 'w']], $pipes);
    $result = ['error' => 'PDF_FAILED'];
    if (is_resource($process)) {
        $started = time();
        while (proc_get_status($process)['running'] && time() - $started < REPORT_PDF_TIMEOUT_SECONDS) {
            usleep(150000);
        }
        if (proc_get_status($process)['running']) {
            proc_terminate($process);
            $result = ['error' => 'PDF_TIMEOUT'];
        }
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($process);
        if (is_file($target) && filesize($target) > 0) {
            $result = ['pdf' => (string) file_get_contents($target)];
        }
    }
    report_pdf_remove_folder($work);
    return $result;
}

function report_pdf_remove_folder(string $folder): void
{
    if (!is_dir($folder)) {
        return;
    }
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        @($item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname()));
    }
    @rmdir($folder);
}
