<?php
/*
 * Unit tests (no server needed) for money, pricing, gold rate conversion, item checks,
 * the CSV / Excel reader and the barcode encoder.
 *
 * Run:  C:\xampp\php\php.exe musagh-php/tests/pricing_test.php
 *
 * Expected values are worked out by hand in the comments.
 */

require_once __DIR__ . '/test_helpers.php';
require_once __DIR__ . '/../src/money.php';
require_once __DIR__ . '/../src/pricing.php';
require_once __DIR__ . '/../src/gold_rates.php';
require_once __DIR__ . '/../src/inventory.php';
require_once __DIR__ . '/../src/import_reader.php';
require_once __DIR__ . '/../src/barcode.php';

echo "\nMoney\n";
check('round_div rounds half up: 5/2 = 3', round_div(5, 2) === 3);
check('round_div exact: 4/2 = 2', round_div(4, 2) === 2);
check('round_div away from zero: -5/2 = -3', round_div(-5, 2) === -3);
check('round_div 7/3 = 2 (2.33) and 8/3 = 3 (2.67)', round_div(7, 3) === 2 && round_div(8, 3) === 3);
check('"12.5" BHD = 12500 fils', parse_bhd_to_fils('12.5') === 12500);
check('"0.075" BHD = 75 fils', parse_bhd_to_fils('0.075') === 75);
check('4 decimals, negatives and text are rejected', parse_bhd_to_fils('12.3456') === null && parse_bhd_to_fils('-1') === null && parse_bhd_to_fils('abc') === null);
check('"5.25" g = 5250 mg', parse_grams_to_mg('5.25') === 5250);
check('12345 fils shows as 12.345 and 5 fils as 0.005', format_fils_as_bhd(12345) === '12.345' && format_fils_as_bhd(5) === '0.005');
check('750 bp shows as 7.5 and 1000 bp as 10', format_bp_as_percent(750) === '7.5' && format_bp_as_percent(1000) === '10');

echo "\nPricing (same rules as the original app)\n";
// 21K from 24K 46.938 BHD/g: 46938 x 21 / 24 = 41070.75 -> 41071
check('21K rate from 24K: 46938 x 21/24 = 41071 fils', karat_rate_from_24k(46938, 21) === 41071);
check('24K rate is used as it is', karat_rate_from_24k(46938, 24) === 46938);

$per_gram = price_item_line(['weight_mg' => 10000, 'making_basis' => 'per_gram', 'making_value' => 2500, 'fees_fils' => 1000], 41071);
// gold 10 g x 41.071 = 410.710; making 10 g x 2.500 = 25.000; + fees 1.000 = 436.710
check('per-gram line: gold 410710, making 25000, subtotal 436710', $per_gram['gold_fils'] === 410710 && $per_gram['making_fils'] === 25000 && $per_gram['subtotal_fils'] === 436710);

$percent = price_item_line(['weight_mg' => 10000, 'making_basis' => 'percent_gold', 'making_value' => 1200, 'fees_fils' => 0], 41071);
// 12% of 410710 = 49285.2 -> 49285
check('percent-of-gold making: 12% of 410710 = 49285', $percent['making_fils'] === 49285);

$per_item = price_item_line(['weight_mg' => 10000, 'making_basis' => 'per_item', 'making_value' => 15000, 'fees_fils' => 0], 41071);
check('per-item making is the fixed amount', $per_item['making_fils'] === 15000);

$value_add = price_quote([$per_gram], 0, ['enabled' => true, 'rate_bp' => 1000, 'base' => 'value_add']);
// VAT 10% on making + fees = 26000 x 10% = 2600; total 436710 + 2600 = 439310
check('VAT on making + fees: 2600, total 439310', $value_add['totals']['vat_fils'] === 2600 && $value_add['totals']['total_fils'] === 439310);

$full = price_quote([$per_gram], 0, ['enabled' => true, 'rate_bp' => 1000, 'base' => 'full']);
// VAT 10% on 436710 = 43671; total 480381
check('VAT on the full price: 43671, total 480381', $full['totals']['vat_fils'] === 43671 && $full['totals']['total_fils'] === 480381);

$no_tax = price_quote([$per_gram], 0, ['enabled' => false, 'rate_bp' => 1000, 'base' => 'full']);
check('VAT switched off adds nothing', $no_tax['totals']['vat_fils'] === 0 && $no_tax['totals']['total_fils'] === 436710);

// 61 split over 100 / 200 / 300: 10.17 -> 10, 20.33 -> 20, last line takes 61 - 30 = 31
check('discount split by subtotal, last line takes the rest', allocate_discount([100, 200, 300], 61) === [10, 20, 31]);

$threw = false;
try { price_quote([$per_gram], 436711, ['enabled' => false, 'rate_bp' => 0, 'base' => 'full']); } catch (InvalidArgumentException $error) { $threw = true; }
check('a discount larger than the subtotal is refused', $threw);

check('discount limit uses exact comparison (5% of 100.000 = 5.000 allowed, 5.001 not)',
    is_within_discount_limit(5000, 100000, 500) && !is_within_discount_limit(5001, 100000, 500));

echo "\nGold rate conversion and checks\n";
// 3882.800049 USD/oz x 0.376 / 31.1034768 g = 46.93793 BHD/g -> 46938 fils
check('USD 3882.80/oz = 46.938 BHD/g at the 0.376 peg', convert_usd_per_ounce_to_fils_per_gram(3882.800049, '0.376') === 46938);
$good = '{"currency":"USD","price":3883.9,"symbol":"XAU","updatedAt":"2026-11-12T23:55:41Z"}';
check('a valid provider answer is accepted', read_provider_response($good)['usd_per_ounce'] === 3883.9);
check('another currency is rejected', isset(read_provider_response(str_replace('USD', 'EUR', $good))['error']));
check('a missing price is rejected', isset(read_provider_response('{"currency":"USD","symbol":"XAU","updatedAt":"2026-11-12T00:00:00Z"}')['error']));
check('an implausible price (12 USD) is rejected', isset(read_provider_response(str_replace('3883.9', '12', $good))['error']));
check('a broken answer is rejected', isset(read_provider_response('<html>error</html>')['error']));
check('no rate at all is "unavailable"', get_gold_rate_status(null, 24) === 'unavailable');
check('a rate updated now is "fresh"', get_gold_rate_status(['provider_updated_at' => date('c'), 'fetched_at' => date('c')], 24) === 'fresh');
check('a rate 25 hours old is "stale" with a 24-hour limit',
    get_gold_rate_status(['provider_updated_at' => date('c', time() - 25 * 3600), 'fetched_at' => date('c')], 24) === 'stale');

echo "\nItem row checks (FR11)\n";
// The checking context: shop settings, the item types (built-in only here), and no gold rate (no cost warning)
$built_in_types = array_map(fn ($key) => ['key' => $key, 'name_ar' => BUILT_IN_ITEM_TYPES[$key][0], 'name_en' => BUILT_IN_ITEM_TYPES[$key][1]], array_keys(BUILT_IN_ITEM_TYPES));
$settings = [
    'settings'      => ['making_basis' => 'per_gram', 'making_value' => 2000, 'fees_default_fils' => 500],
    'type_lookup'   => build_item_type_lookup($built_in_types),
    'rate_24k_fils' => null,
];
$valid = check_item_row(['type' => 'ring', 'karat' => '21', 'weight_g' => '4.25', 'cost_bhd' => '150'], $settings);
check('a valid row takes the shop defaults for making and fees', ($valid['item']['making_value'] ?? 0) === 2000 && $valid['item']['fees_fils'] === 500 && $valid['item']['weight_mg'] === 4250);
$arabic = check_item_row(['type' => 'خاتم', 'karat' => '21K', 'weight_g' => '1', 'cost_bhd' => '1'], $settings);
check('Arabic type names and "21K" are understood', ($arabic['item']['item_type'] ?? '') === 'ring' && $arabic['item']['karat'] === 21);
$bad = check_item_row(['type' => 'watch', 'karat' => '23', 'weight_g' => '0', 'cost_bhd' => ''], $settings)['errors'] ?? [];
check('wrong type, karat 23, zero weight and missing cost are all reported',
    ($bad['type'] ?? '') === 'invalid_choice' && ($bad['karat'] ?? '') === 'invalid_choice' && ($bad['weight_g'] ?? '') === 'invalid_weight' && ($bad['cost_bhd'] ?? '') === 'required');
check('a weight with 4 decimals is rejected (no silent rounding)', isset(check_item_row(['type' => 'ring', 'karat' => '21', 'weight_g' => '5.2505', 'cost_bhd' => '1'], $settings)['errors']['weight_g']));
check('a making percentage above 100 is rejected',
    (check_item_row(['type' => 'ring', 'karat' => '21', 'weight_g' => '1', 'cost_bhd' => '1', 'making_basis' => 'percent_gold', 'making_value' => '150'], $settings)['errors']['making_value'] ?? '') === 'invalid_percent');
check('changing the making basis requires a value for it',
    (check_item_row(['type' => 'ring', 'karat' => '21', 'weight_g' => '1', 'cost_bhd' => '1', 'making_basis' => 'per_item'], $settings)['errors']['making_value'] ?? '') === 'required');

echo "\nCSV and Excel reader (FR09)\n";
$csv_path = tempnam(sys_get_temp_dir(), 'musagh-csv-');
file_put_contents($csv_path, "\xEF\xBB\xBFالنوع;العيار;الوزن;التكلفة\nخاتم;21;4.250;150\n;;;\nعقد;18;8.1;260\n");
$csv = read_import_file($csv_path, 'items.csv');
check('CSV with Arabic headers, BOM and ";" is read (empty line skipped)', count($csv['rows'] ?? []) === 2 && $csv['rows'][1]['weight_g'] === '8.1');
unlink($csv_path);

$xlsx_path = sys_get_temp_dir() . '/musagh-test-' . bin2hex(random_bytes(4)) . '.xlsx';
$zip = new ZipArchive();
$zip->open($xlsx_path, ZipArchive::CREATE);
$zip->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Items" sheetId="1" r:id="rId1"/></sheets></workbook>');
$zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="worksheets/sheet1.xml"/></Relationships>');
$zip->addFromString('xl/sharedStrings.xml', '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>type</t></si><si><t>karat</t></si><si><t>weight_g</t></si><si><t>cost_bhd</t></si><si><t>bracelet</t></si></sst>');
$zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
    . '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c><c r="C1" t="s"><v>2</v></c><c r="D1" t="s"><v>3</v></c></row>'
    . '<row r="2"><c r="A2" t="s"><v>4</v></c><c r="B2"><v>22</v></c><c r="C2"><v>5.2500000000000009</v></c><c r="D2"><v>520.5</v></c></row>'
    . '</sheetData></worksheet>');
$zip->close();
$xlsx = read_import_file($xlsx_path, 'items.xlsx');
check('Excel file is read with shared texts and numbers', ($xlsx['rows'][0]['type'] ?? '') === 'bracelet' && $xlsx['rows'][0]['karat'] === '22');
check('Excel floating-point noise 5.2500000000000009 becomes 5.25', ($xlsx['rows'][0]['weight_g'] ?? '') === '5.25');
unlink($xlsx_path);

$fake_path = tempnam(sys_get_temp_dir(), 'musagh-fake-');
file_put_contents($fake_path, 'not a zip');
check('a broken .xlsx is reported as unreadable', (read_import_file($fake_path, 'items.xlsx')['error'] ?? '') === 'FILE_UNREADABLE');
check('other file types are refused', (read_import_file($fake_path, 'items.pdf')['error'] ?? '') === 'FILE_TYPE');
unlink($fake_path);

echo "\nBarcode (FR12)\n";
// Same bars as JsBarcode (the library the original app used) produces for "MS-10001"
$expected = '110100100001011101100011011101000100110111001001110011010011101100100111011001001110110010011100110110010000101100011101011';
check('Code 128-B bars for MS-10001 match JsBarcode', encode_code128b('MS-10001') === $expected);
$threw = false;
try { encode_code128b('ذهب'); } catch (InvalidArgumentException $error) { $threw = true; }
check('non-ASCII text is refused instead of producing a wrong barcode', $threw);

print_summary_and_exit();
