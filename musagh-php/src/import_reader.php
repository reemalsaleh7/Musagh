<?php
/*
 * Reads item rows from an uploaded CSV or Excel (.xlsx) file (FR09).
 *
 * The first row holds the column names. English names (as in the template) or the Arabic
 * names below are accepted. Every value is returned as text; inventory.php checks it.
 *
 * An .xlsx file is a ZIP archive of XML files: the first worksheet and the shared text list are read
 * with PHP's built-in ZipArchive and SimpleXML. No external library is needed.
 */

require_once __DIR__ . '/inventory.php';

const MAX_IMPORT_FILE_BYTES = 2 * 1024 * 1024;        // 2 MB
const MAX_XLSX_UNCOMPRESSED_BYTES = 20 * 1024 * 1024; // Protects against "zip bombs"

/** Column names accepted in the first row -> our field names. */
const IMPORT_COLUMN_NAMES = [
    'type' => 'type', 'item_type' => 'type', 'item type' => 'type', 'النوع' => 'type', 'نوع القطعة' => 'type',
    'karat' => 'karat', 'العيار' => 'karat',
    'weight_g' => 'weight_g', 'weight' => 'weight_g', 'الوزن' => 'weight_g', 'الوزن (غ)' => 'weight_g',
    'cost_bhd' => 'cost_bhd', 'cost' => 'cost_bhd', 'التكلفة' => 'cost_bhd', 'التكلفة (د.ب)' => 'cost_bhd',
    'purchase_cost' => 'cost_bhd', 'purchase cost' => 'cost_bhd', 'purchase cost per item (bhd)' => 'cost_bhd',
    'تكلفة الشراء' => 'cost_bhd', 'تكلفة شراء القطعة' => 'cost_bhd', 'تكلفة شراء القطعة (د.ب)' => 'cost_bhd',
    'description_ar' => 'description_ar', 'الوصف (عربي)' => 'description_ar', 'الوصف' => 'description_ar',
    'description_en' => 'description_en', 'الوصف (en)' => 'description_en',
    'supplier' => 'supplier', 'المورد' => 'supplier',
    'making_basis' => 'making_basis', 'طريقة المصنعية' => 'making_basis',
    'making_value' => 'making_value', 'قيمة المصنعية' => 'making_value',
    'fees_bhd' => 'fees_bhd', 'fees' => 'fees_bhd', 'الرسوم' => 'fees_bhd', 'الرسوم (د.ب)' => 'fees_bhd',
];

/**
 * Reads the uploaded file. Returns ['rows' => [[field => text], ...]] or ['error' => code].
 */
function read_import_file(string $path, string $original_name): array
{
    if (filesize($path) > MAX_IMPORT_FILE_BYTES) {
        return ['error' => 'FILE_TOO_LARGE'];
    }
    $extension = strtolower(pathinfo($original_name, PATHINFO_EXTENSION));
    if ($extension === 'csv') {
        $table = read_csv_table($path);
    } elseif ($extension === 'xlsx') {
        $table = read_xlsx_table($path);
    } else {
        return ['error' => 'FILE_TYPE'];
    }
    if ($table === null) {
        return ['error' => 'FILE_UNREADABLE'];
    }
    return table_to_item_rows($table);
}

/** Turns the table (first row = column names) into item rows keyed by our field names. */
function table_to_item_rows(array $table): array
{
    if (count($table) < 2) {
        return ['error' => 'FILE_EMPTY'];
    }
    $columns = [];
    foreach (array_shift($table) as $index => $name) {
        $field = find_import_column((string) $name);
        if ($field !== null) {
            if (in_array($field, $columns, true)) {
                return ['error' => 'FILE_COLUMNS'];
            }
            $columns[$index] = $field;
        }
    }
    if (!in_array('weight_g', $columns, true)) {
        return ['error' => 'FILE_COLUMNS'];
    }

    $rows = [];
    foreach ($table as $cells) {
        $row = array_fill_keys(ITEM_ROW_FIELDS, '');
        $has_value = false;
        foreach ($columns as $index => $field) {
            $value = trim((string) ($cells[$index] ?? ''));
            $row[$field] = $value;
            $has_value = $has_value || $value !== '';
        }
        if ($has_value) {
            $rows[] = $row;   // Completely empty lines are skipped
        }
    }
    if ($rows === []) {
        return ['error' => 'FILE_EMPTY'];
    }
    if (count($rows) > MAX_ITEMS_PER_BATCH) {
        return ['error' => 'TOO_MANY_ROWS'];
    }
    return ['rows' => $rows];
}

/**
 * Finds our field name for a column title such as "Type", " type ", "\"type\"", "Item Type" or "النوع".
 * Hidden characters that Excel sometimes adds (the UTF-8 "BOM" mark, zero-width spaces) are removed.
 */
function find_import_column(string $title): ?string
{
    $title = preg_replace('/[\x{FEFF}\x{200B}-\x{200F}]/u', '', $title);
    $title = mb_strtolower(trim($title, " \t\n\r\0\x0B\"'"));
    $title = preg_replace('/\s+/u', ' ', $title);
    return IMPORT_COLUMN_NAMES[$title] ?? IMPORT_COLUMN_NAMES[str_replace(' ', '_', $title)] ?? null;
}

/* ---------- CSV ---------- */

function read_csv_table(string $path): ?array
{
    $content = file_get_contents($path);
    if ($content === false || !mb_check_encoding($content, 'UTF-8')) {
        return null;   // Save the file as "CSV UTF-8" so Arabic text is kept
    }
    // Excel's "CSV UTF-8" starts the file with an invisible BOM mark. It must be removed BEFORE reading:
    // otherwise a quoted first title ("type") is read as a different name and the whole Type column is lost.
    $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
    $first_line = strtok($content, "\n");
    $delimiter = substr_count((string) $first_line, ';') > substr_count((string) $first_line, ',') ? ';' : ',';

    $handle = fopen('php://memory', 'r+');
    fwrite($handle, $content);
    rewind($handle);
    $table = [];
    while (($cells = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
        $table[] = $cells;
    }
    fclose($handle);
    return $table;
}

/* ---------- Excel (.xlsx) ---------- */

function read_xlsx_table(string $path): ?array
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::RDONLY) !== true) {
        return null;
    }
    try {
        if (!xlsx_size_is_safe($zip)) {
            return null;
        }
        $sheet_path = find_first_sheet_path($zip);
        $sheet_xml = $sheet_path === null ? false : $zip->getFromName($sheet_path);
        if ($sheet_xml === false) {
            return null;
        }
        $shared_texts = read_shared_texts($zip);
        return read_sheet_cells($sheet_xml, $shared_texts);
    } finally {
        $zip->close();
    }
}

function xlsx_size_is_safe(ZipArchive $zip): bool
{
    $total = 0;
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $total += $zip->statIndex($index)['size'];
    }
    return $total <= MAX_XLSX_UNCOMPRESSED_BYTES;
}

function load_xml(string $xml): ?SimpleXMLElement
{
    // LIBXML_NONET: never load anything from the network while reading the file
    $element = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    return $element === false ? null : $element;
}

/** The workbook lists its sheets; the first one's file is found through the relationships file. */
function find_first_sheet_path(ZipArchive $zip): ?string
{
    $workbook = load_xml((string) $zip->getFromName('xl/workbook.xml'));
    $relations = load_xml((string) $zip->getFromName('xl/_rels/workbook.xml.rels'));
    if ($workbook === null || $relations === null || !isset($workbook->sheets->sheet[0])) {
        return null;
    }
    $relation_id = (string) $workbook->sheets->sheet[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
    foreach ($relations->Relationship as $relation) {
        if ((string) $relation['Id'] === $relation_id) {
            $target = ltrim((string) $relation['Target'], '/');
            return str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
        }
    }
    return null;
}

/** Excel stores repeated text once in sharedStrings.xml; cells point to it by number. */
function read_shared_texts(ZipArchive $zip): array
{
    $xml = $zip->getFromName('xl/sharedStrings.xml');
    $root = $xml === false ? null : load_xml($xml);
    if ($root === null) {
        return [];
    }
    $texts = [];
    foreach ($root->si as $item) {
        $text = (string) $item->t;
        foreach ($item->r as $run) {   // Text with mixed formatting is split into "runs"
            $text .= (string) $run->t;
        }
        $texts[] = $text;
    }
    return $texts;
}

function read_sheet_cells(string $sheet_xml, array $shared_texts): ?array
{
    $sheet = load_xml($sheet_xml);
    if ($sheet === null) {
        return null;
    }
    $table = [];
    foreach ($sheet->sheetData->row as $row) {
        $cells = [];
        foreach ($row->c as $cell) {
            $column = column_letters_to_index(preg_replace('/\d+/', '', (string) $cell['r']));
            $type = (string) $cell['t'];
            if ($type === 's') {
                $value = $shared_texts[(int) $cell->v] ?? '';
            } elseif ($type === 'inlineStr') {
                $value = (string) $cell->is->t;
            } else {
                $value = clean_excel_number((string) $cell->v);
            }
            $cells[$column] = $value;
        }
        $table[] = $cells;
    }
    return $table;
}

/** "A" -> 0, "B" -> 1, "AA" -> 26 */
function column_letters_to_index(string $letters): int
{
    $index = 0;
    foreach (str_split(strtoupper($letters)) as $letter) {
        $index = $index * 26 + (ord($letter) - 64);
    }
    return $index - 1;
}

/**
 * Excel saves 5.25 as "5.2500000000000009" (binary floating point). Such tiny noise is removed,
 * but a real fourth decimal (5.2505) is kept so the checker reports it instead of silently rounding.
 */
function clean_excel_number(string $text): string
{
    if (!is_numeric($text)) {
        return $text;
    }
    $rounded = round((float) $text, 3);
    if (abs($rounded - (float) $text) < 1e-9) {
        return rtrim(rtrim(number_format($rounded, 3, '.', ''), '0'), '.');
    }
    return $text;
}
