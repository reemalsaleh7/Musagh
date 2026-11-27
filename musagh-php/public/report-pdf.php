<?php
/*
 * GET /report-pdf.php?report=sales|inventory|movements|registers&sections[]=summary&sections[]=charts&sections[]=table:vat&sections[]=details&stamp=1
 *     + the report's own filters (period, from, to, payment, seller, q, karat, type, status; the branch is the manager's scope)
 * Downloads the report as a real PDF file (src/report_pdf.php), never a print window. Manager only (capability 'reports'),
 * the account's own shop only; purchase cost only with 'view_cost' (decided in src/report_documents.php, not by the page).
 * At least one content section is required. The shop stamp is the shop's saved stamp, independent of the invoice setting.
 */

require_once __DIR__ . '/../src/page_bootstrap.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/report_documents.php';
require_once __DIR__ . '/../src/report_pdf.php';
require_once __DIR__ . '/../src/navigation.php';

$kind = is_string($_GET['report'] ?? null) ? $_GET['report'] : '';
// Register closings belong to the register review (not a plan module); every other report needs 'reports'
$account = require_capability_page($kind === 'registers' ? 'register_review' : 'reports');

function report_pdf_fail(int $status, string $code, string $ar, string $en): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $code, 'message' => tx($ar, $en)], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!in_array($kind, REPORT_DOCUMENT_KINDS, true)) {
    report_pdf_fail(404, 'UNKNOWN_REPORT', 'التقرير غير معروف.', 'Unknown report.');
}
// One snapshot: every section below comes from this single build, with the same filters
$doc = build_report_document($kind, $account, $_GET);
$offered = array_column(report_document_sections($doc), 0);
$chosen = array_values(array_intersect(is_array($_GET['sections'] ?? null) ? array_filter($_GET['sections'], 'is_string') : [], $offered));
if ($chosen === []) {
    report_pdf_fail(422, 'NO_SECTIONS', 'اختر قسمًا واحدًا على الأقل من محتوى التقرير.', 'Choose at least one report section.');
}
$shop = get_database_connection()->prepare('SELECT * FROM shops WHERE id = :id');
$shop->execute(['id' => (int) $account['shop_id']]);
$shop = $shop->fetch();

$result = report_html_to_pdf(render_report_pdf_html($doc, $shop, $chosen, ($_GET['stamp'] ?? '') === '1', get_page_language()));
if (isset($result['error'])) {
    $result['error'] === 'PDF_BROWSER_MISSING'
        ? report_pdf_fail(503, 'PDF_BROWSER_MISSING', 'تعذر إنشاء ملف PDF: برنامج Chrome أو Edge غير موجود على الخادم.', 'The PDF could not be made: Chrome or Edge is not installed on the server.')
        : report_pdf_fail(500, $result['error'], 'تعذر إنشاء ملف PDF. حاول مرة أخرى.', 'The PDF could not be made. Please try again.');
}
$name = $doc['file'] . '-' . (new DateTimeImmutable('now', new DateTimeZone('Asia/Bahrain')))->format('Y-m-d') . '.pdf';
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $name . '"');
header('Content-Length: ' . strlen($result['pdf']));
header('Cache-Control: no-store');
echo $result['pdf'];
