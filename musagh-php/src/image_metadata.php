<?php
/*
 * Removes hidden information (metadata) from an item photo before it is shown OUTSIDE the shop's own
 * screens (the customer display). Phone photos can carry the GPS location, the date, the phone model or
 * editing software in EXIF / XMP / text blocks. Only the picture itself is kept.
 *
 * The server has no image library (GD), so the file is not re-drawn: the metadata blocks are cut out of
 * the file. Anything we cannot read safely returns null, and the display then shows an icon instead.
 */

/** The photo without metadata, or null when the file is not a well-formed JPEG / PNG / WebP. */
function remove_image_metadata(string $bytes, string $type): ?string
{
    return match ($type) {
        'image/jpeg' => remove_jpeg_metadata($bytes),
        'image/png'  => remove_png_metadata($bytes),
        'image/webp' => remove_webp_metadata($bytes),
        default      => null,
    };
}

/**
 * JPEG: a list of blocks ("segments"). Kept: the picture data, JFIF (APP0), the colour profile (APP2 ICC)
 * and Adobe colour info (APP14). Removed: EXIF / XMP (APP1), other APPn blocks and comments.
 * The photo's rotation is the only EXIF value kept (in a new, minimal EXIF block), so phone photos
 * are not shown sideways.
 */
function remove_jpeg_metadata(string $bytes): ?string
{
    if (substr($bytes, 0, 2) !== "\xFF\xD8") {
        return null;
    }
    $orientation = 1;
    $kept = '';
    $position = 2;
    $length = strlen($bytes);
    while ($position + 4 <= $length) {
        if ($bytes[$position] !== "\xFF") {
            return null;
        }
        $marker = ord($bytes[$position + 1]);
        if ($marker === 0xFF) {            // Padding byte before a marker
            $position++;
            continue;
        }
        if ($marker === 0xDA) {            // Start of the picture data: everything after it is the image
            return "\xFF\xD8" . jpeg_orientation_block($orientation) . $kept . substr($bytes, $position);
        }
        $size = unpack('n', substr($bytes, $position + 2, 2))[1];
        if ($size < 2 || $position + 2 + $size > $length) {
            return null;
        }
        $segment = substr($bytes, $position, 2 + $size);
        $data = substr($segment, 4);
        if ($marker === 0xE1 && str_starts_with($data, "Exif\0\0")) {
            $orientation = read_exif_orientation(substr($data, 6));
        }
        $keep = $marker < 0xE0                             // Picture tables (quantization, Huffman, frame…)
            || $marker === 0xE0                            // JFIF
            || ($marker === 0xE2 && str_starts_with($data, "ICC_PROFILE\0"))
            || $marker === 0xEE;                           // Adobe (colour transform)
        if ($keep) {
            $kept .= $segment;
        }
        $position += 2 + $size;
    }
    return null;   // No picture data found
}

/** The EXIF "Orientation" value (1-8) from a TIFF block; 1 (normal) when missing or unreadable. */
function read_exif_orientation(string $tiff): int
{
    $big_endian = str_starts_with($tiff, 'MM');
    if (!$big_endian && !str_starts_with($tiff, 'II')) {
        return 1;
    }
    $short = fn (int $at) => strlen($tiff) >= $at + 2 ? unpack($big_endian ? 'n' : 'v', substr($tiff, $at, 2))[1] : 0;
    $long = fn (int $at) => strlen($tiff) >= $at + 4 ? unpack($big_endian ? 'N' : 'V', substr($tiff, $at, 4))[1] : 0;
    $directory = $long(4);
    $count = $short($directory);
    for ($i = 0; $i < $count && $i < 200; $i++) {
        $entry = $directory + 2 + $i * 12;
        if ($short($entry) === 0x0112) {
            $value = $short($entry + 8);
            return $value >= 1 && $value <= 8 ? $value : 1;
        }
    }
    return 1;
}

/** A minimal EXIF block that holds ONLY the orientation ('' when the photo is upright). */
function jpeg_orientation_block(int $orientation): string
{
    if ($orientation === 1) {
        return '';
    }
    $tiff = "MM\x00\x2A\x00\x00\x00\x08"          // Big-endian TIFF header, first directory at byte 8
        . "\x00\x01"                                // One entry
        . "\x01\x12\x00\x03\x00\x00\x00\x01" . pack('n', $orientation) . "\x00\x00"   // Orientation, SHORT, 1 value
        . "\x00\x00\x00\x00";                       // No next directory
    $data = "Exif\0\0" . $tiff;
    return "\xFF\xE1" . pack('n', strlen($data) + 2) . $data;
}

/**
 * PNG: a list of chunks. Kept: the chunks needed to draw the picture and its colours.
 * Removed: text (tEXt, zTXt, iTXt), EXIF (eXIf), the time (tIME) and any other extra chunk.
 */
function remove_png_metadata(string $bytes): ?string
{
    $signature = "\x89PNG\r\n\x1A\n";
    if (!str_starts_with($bytes, $signature)) {
        return null;
    }
    $allowed = ['IHDR', 'PLTE', 'IDAT', 'IEND', 'tRNS', 'gAMA', 'cHRM', 'sRGB', 'iCCP', 'sBIT', 'pHYs',
                'acTL', 'fcTL', 'fdAT'];   // The last three: animated PNG frames
    $result = $signature;
    $position = 8;
    $length = strlen($bytes);
    while ($position + 12 <= $length) {
        $size = unpack('N', substr($bytes, $position, 4))[1];
        $name = substr($bytes, $position + 4, 4);
        if ($position + 12 + $size > $length) {
            return null;
        }
        if (in_array($name, $allowed, true)) {
            $result .= substr($bytes, $position, 12 + $size);
        }
        $position += 12 + $size;
        if ($name === 'IEND') {
            return $result;
        }
    }
    return null;   // No end chunk: not a complete PNG
}

/** WebP: a RIFF file of chunks. Removes the EXIF and XMP chunks and clears their flags in the VP8X header. */
function remove_webp_metadata(string $bytes): ?string
{
    if (substr($bytes, 0, 4) !== 'RIFF' || substr($bytes, 8, 4) !== 'WEBP') {
        return null;
    }
    $body = 'WEBP';
    $position = 12;
    $length = strlen($bytes);
    while ($position + 8 <= $length) {
        $name = substr($bytes, $position, 4);
        $size = unpack('V', substr($bytes, $position + 4, 4))[1];
        $padded = $size + ($size % 2);   // Chunks are padded to an even size
        if ($position + 8 + $size > $length) {
            return null;
        }
        $chunk = substr($bytes, $position, 8 + $padded);
        if ($name === 'VP8X' && $size >= 1) {
            $chunk[8] = chr(ord($chunk[8]) & ~0x0C);   // Clear the "has EXIF" (0x08) and "has XMP" (0x04) flags
        }
        if ($name !== 'EXIF' && $name !== 'XMP ') {
            $body .= $chunk;
        }
        $position += 8 + $padded;
    }
    return 'RIFF' . pack('V', strlen($body)) . $body;
}
