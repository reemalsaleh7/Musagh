<?php
/*
 * Builds the import test files in this folder (no database is touched):
 *   items-10-valid.xlsx / items-10-valid.csv   10 correct items (Arabic and English descriptions, all 4 types, karats 24/22/21/18)
 *   items-errors.xlsx   / items-errors.csv     one row per error case (see README.md for the expected result of each row)
 * Column names are those of public/assets/templates/items-template.csv (src/import_reader.php IMPORT_COLUMN_NAMES).
 * CSV: UTF-8 with a byte order mark (Excel opens Arabic correctly), CRLF lines. XLSX: a standard workbook (shared strings,
 * numbers stored as numbers, like a file saved by Excel).
 *
 *   C:\xampp\php\php.exe musagh-php\tests\fixtures\import\make_import_files.php
 */

const COLUMNS = ['type', 'karat', 'weight_g', 'cost_bhd', 'description_ar', 'description_en', 'supplier', 'making_basis', 'making_value', 'fees_bhd'];
const NUMERIC = ['karat', 'weight_g', 'cost_bhd', 'making_value', 'fees_bhd'];

// Purchase cost: about 15 % above the raw gold value at 24K = 44.124 BHD/g (inside the 70 % - 300 % range: no warning)
function cost(float $grams, int $karat): string
{
    return number_format($grams * 44.124 * $karat / 24 * 1.15, 3, '.', '');
}

$valid = [
    ['ring', 21, '4.250', cost(4.25, 21), 'خاتم ذهب بفص زركون', 'Gold ring with a zircon stone', 'مجوهرات النور', '', '', ''],
    ['ring', 18, '3.100', cost(3.10, 18), 'خاتم ناعم للخطوبة', 'Slim engagement band', 'Al Noor Gold', '', '', ''],
    ['bracelet', 22, '15.600', cost(15.6, 22), 'إسوارة مشغولة يدويًا', 'Hand-engraved bangle', 'Al Noor Gold', 'per_gram', '2.500', '1.000'],
    ['bracelet', 21, '9.800', cost(9.8, 21), 'سوار سلسلة كارتير', 'Cartier link bracelet', 'Gulf Supplies', '', '', ''],
    ['necklace', 21, '12.400', cost(12.4, 21), 'عقد بقلادة هلال', 'Crescent pendant necklace', 'Gulf Supplies', 'percent_gold', '10', ''],
    ['necklace', 18, '6.750', cost(6.75, 18), 'سلسلة رفيعة', 'Fine chain necklace', 'مجوهرات النور', '', '', ''],
    ['earrings', 22, '5.300', cost(5.3, 22), 'حلق دائري', 'Hoop earrings', 'Al Noor Gold', '', '', ''],
    ['earrings', 18, '2.450', cost(2.45, 18), 'حلق بحجر لؤلؤ', 'Pearl drop earrings', 'Gulf Supplies', 'per_item', '15.000', ''],
    ['خاتم', 24, '7.000', cost(7.0, 24), 'خاتم سبيكة ذهب', 'Gold bar ring', 'مجوهرات النور', '', '', ''],          // type written in Arabic
    ['عقد', 22, '18.900', cost(18.9, 22), 'عقد مرصع تقليدي', 'Traditional studded necklace', 'Gulf Supplies', '', '', '2.000'],
];

$errors = [
    ['ساعة', 21, '5.000', cost(5.0, 21), 'ساعة يد ذهبية', 'Gold wrist watch', 'Al Noor Gold', '', '', ''],      // type not accepted
    ['ring', 14, '3.000', '120.000', 'خاتم عيار 14', '14K ring', 'Al Noor Gold', '', '', ''],                      // karat not valid
    ['bracelet', 21, '-2.500', '150.000', 'إسوارة بوزن سالب', 'Bracelet with a negative weight', 'Al Noor Gold', '', '', ''],   // negative weight
    ['necklace', 22, '8.000', '', 'عقد بدون تكلفة', 'Necklace without a cost', 'Gulf Supplies', '', '', ''],      // required field empty (cost)
];

function write_csv(string $path, array $rows): void
{
    $lines = [implode(',', COLUMNS)];
    foreach ($rows as $row) {
        $lines[] = implode(',', array_map(function ($value) {
            $text = (string) $value;
            return preg_match('/[",\r\n]/', $text) ? '"' . str_replace('"', '""', $text) . '"' : $text;
        }, $row));
    }
    file_put_contents($path, "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n");
}

function column_letter(int $index): string
{
    return chr(ord('A') + $index);
}

function write_xlsx(string $path, array $rows, string $sheet_name): void
{
    $strings = [];
    $index = function (string $text) use (&$strings): int {
        if (!array_key_exists($text, $strings)) {
            $strings[$text] = count($strings);
        }
        return $strings[$text];
    };
    $esc = fn (string $t) => htmlspecialchars($t, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $sheet_rows = [];
    foreach (array_merge([COLUMNS], $rows) as $r => $row) {
        $cells = [];
        foreach ($row as $c => $value) {
            $ref = column_letter($c) . ($r + 1);
            $text = (string) $value;
            if ($text === '') {
                continue;   // an empty cell is simply absent, as in Excel
            }
            if ($r > 0 && in_array(COLUMNS[$c], NUMERIC, true) && is_numeric($text)) {
                $cells[] = '<c r="' . $ref . '"><v>' . $text . '</v></c>';
            } else {
                $cells[] = '<c r="' . $ref . '" t="s"><v>' . $index($text) . '</v></c>';
            }
        }
        $sheet_rows[] = '<row r="' . ($r + 1) . '">' . implode('', $cells) . '</row>';
    }
    $shared = '';
    foreach (array_keys($strings) as $text) {
        $shared .= '<si><t xml:space="preserve">' . $esc((string) $text) . '</t></si>';
    }
    $zip = new ZipArchive();
    if (is_file($path)) {
        unlink($path);
    }
    $zip->open($path, ZipArchive::CREATE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="' . $esc($sheet_name) . '" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/></Relationships>');
    $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' . implode('', $sheet_rows) . '</sheetData></worksheet>');
    $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="' . count($strings) . '" uniqueCount="' . count($strings) . '">' . $shared . '</sst>');
    $zip->close();
}

$dir = __DIR__;
write_csv($dir . '/items-10-valid.csv', $valid);
write_xlsx($dir . '/items-10-valid.xlsx', $valid, 'Items');
write_csv($dir . '/items-errors.csv', $errors);
write_xlsx($dir . '/items-errors.xlsx', $errors, 'Errors');
echo "Written to {$dir}: items-10-valid.xlsx, items-10-valid.csv, items-errors.xlsx, items-errors.csv\n";
