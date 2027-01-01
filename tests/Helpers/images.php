<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Content\Image;

function png(int $width = 96, int $height = 48): string
{
    $chunk = static fn (string $type, string $data): string
        => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));

    return "\x89PNG\r\n\x1A\n" . $chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 0, 0, 0, 0))
        . $chunk('IDAT', (string) gzcompress(str_repeat("\0" . str_repeat("\x80", $width), $height)))
        . $chunk('IEND', '');
}

/**
 * Creates the segments of a JPEG image that say its size and orientation, without image data.
 */
function jpeg(int $width, int $height, int $orientation, bool $isLittleEndian = false): string
{
    [$short, $long] = $isLittleEndian ? ['v', 'V'] : ['n', 'N'];
    $tiff = ($isLittleEndian ? 'II' : 'MM') . pack($short . $long, 42, 8) . pack($short, 2)
        . pack("$short$short$long$short$short", 0x0100, 3, 1, 9, 0)
        . pack("$short$short$long$short$short", 0x0112, 3, 1, $orientation, 0) . pack($long, 0);
    $segment = static fn (string $marker, string $data): string
        => "\xFF" . $marker . pack('n', strlen($data) + 2) . $data;

    return "\xFF\xD8" . $segment("\xE0", "JFIF\0\1\1\0\0\1\0\1\0\0") . $segment("\xE1", "Exif\0\0" . $tiff)
        . $segment("\xC0", pack('Cnn', 8, $height, $width) . "\1\1\x11\0") . "\xFF\xD9";
}

/**
 * @return list<array{int, int}> the width and height of each image in the XML, in twips
 */
function imageSizes(string $xml): array
{
    preg_match_all('~<wp:extent cx="(\d+)" cy="(\d+)"/>~', $xml, $matches, PREG_SET_ORDER);

    return array_map(
        static fn (array $match): array => [intdiv((int) $match[1], 635), intdiv((int) $match[2], 635)],
        $matches,
    );
}

/**
 * @return list<array{int, int}> the size of the image in each text box, in twips
 */
function sizesInTextBoxes(string $body, int $width = 2000, int $height = 1000): array
{
    $xml = imageBody(Image::fromString(png($width, $height)), $body);

    return array_merge(...array_map(imageSizes(...), contents($xml, 'txbxContent')));
}

/**
 * @return list<string> the names of the images in the document
 */
function mediaFiles(string $path): array
{
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::RDONLY);
    $names = [];

    for ($index = 0; $index < $zip->numFiles; $index++) {
        $names[] = (string) $zip->getNameIndex($index);
    }

    $zip->close();

    return array_values(array_filter($names, static fn (string $name): bool => str_contains($name, 'media/')));
}
