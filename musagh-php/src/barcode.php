<?php
/*
 * Code 128 barcodes (FR12) drawn as SVG, so labels print sharply on any printer.
 *
 * Item codes such as "MS-10001" only use printable ASCII, so Code Set B is enough:
 *   start B (104), each character's value (ASCII code - 32), checksum, stop.
 *   checksum = (104 + sum of value x position) mod 103
 *
 * The bar patterns below are the standard Code 128 table (1 = black module, 0 = white),
 * taken from JsBarcode (MIT License, https://github.com/lindell/JsBarcode), which the original app used.
 */

const CODE128_PATTERNS = [
       '11011001100', '11001101100', '11001100110', '10010011000', '10010001100', '10001001100',
    '10011001000', '10011000100', '10001100100', '11001001000', '11001000100', '11000100100',
    '10110011100', '10011011100', '10011001110', '10111001100', '10011101100', '10011100110',
    '11001110010', '11001011100', '11001001110', '11011100100', '11001110100', '11101101110',
    '11101001100', '11100101100', '11100100110', '11101100100', '11100110100', '11100110010',
    '11011011000', '11011000110', '11000110110', '10100011000', '10001011000', '10001000110',
    '10110001000', '10001101000', '10001100010', '11010001000', '11000101000', '11000100010',
    '10110111000', '10110001110', '10001101110', '10111011000', '10111000110', '10001110110',
    '11101110110', '11010001110', '11000101110', '11011101000', '11011100010', '11011101110',
    '11101011000', '11101000110', '11100010110', '11101101000', '11101100010', '11100011010',
    '11101111010', '11001000010', '11110001010', '10100110000', '10100001100', '10010110000',
    '10010000110', '10000101100', '10000100110', '10110010000', '10110000100', '10011010000',
    '10011000010', '10000110100', '10000110010', '11000010010', '11001010000', '11110111010',
    '11000010100', '10001111010', '10100111100', '10010111100', '10010011110', '10111100100',
    '10011110100', '10011110010', '11110100100', '11110010100', '11110010010', '11011011110',
    '11011110110', '11110110110', '10101111000', '10100011110', '10001011110', '10111101000',
    '10111100010', '11110101000', '11110100010', '10111011110', '10111101110', '11101011110',
    '11110101110', '11010000100', '11010010000', '11010011100', '1100011101011',
];
const CODE128_START_B = 104;
const CODE128_STOP = 106;

/** Returns the bars of a Code 128-B barcode as a text of 1s and 0s. */
function encode_code128b(string $text): string
{
    if ($text === '' || preg_match('/[^\x20-\x7E]/', $text)) {
        throw new InvalidArgumentException('Code 128-B only encodes printable ASCII characters');
    }
    $bits = CODE128_PATTERNS[CODE128_START_B];
    $checksum = CODE128_START_B;
    foreach (str_split($text) as $position => $character) {
        $value = ord($character) - 32;
        $bits .= CODE128_PATTERNS[$value];
        $checksum += $value * ($position + 1);
    }
    $bits .= CODE128_PATTERNS[$checksum % 103];
    $bits .= CODE128_PATTERNS[CODE128_STOP];
    return $bits;
}

/** An SVG barcode. Each module is 1 unit wide; the SVG scales to the label width. */
function render_code128_svg(string $text, int $height = 40): string
{
    $bits = encode_code128b($text);
    $quiet_zone = 10;   // Required white space on both sides so scanners find the start
    $width = strlen($bits) + 2 * $quiet_zone;

    $bars = '';
    $x = 0;
    foreach (str_split($bits) as $bit) {
        if ($bit === '1') {
            $bars .= '<rect x="' . ($x + $quiet_zone) . '" y="0" width="1" height="' . $height . '"/>';
        }
        $x++;
    }
    return '<svg class="barcode" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $width . ' ' . $height
        . '" preserveAspectRatio="none" role="img" aria-label="' . htmlspecialchars($text, ENT_QUOTES) . '">'
        . '<rect width="100%" height="100%" fill="#fff"/><g fill="#000">' . $bars . '</g></svg>';
}
