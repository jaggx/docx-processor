<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Image;

/**
 * Reads how a camera was held from the Exif data of a JPEG image, without the exif extension.
 *
 * @internal
 */
final class JpegOrientation
{
    private const int APP1 = 0xE1;

    private const int START_OF_SCAN = 0xDA;

    private const int ORIENTATION_TAG = 0x0112;

    /**
     * @return int from 1 to 8, as in Exif; 1 if it is upright or not known
     */
    public static function read(string $jpeg): int
    {
        // Every segment before the image data has a marker of two bytes and a length that includes itself.
        for ($offset = 2; ($jpeg[$offset] ?? '') === "\xFF"; $offset += 2 + $length) {
            $marker = self::number($jpeg, $offset + 1, 1);
            $length = self::number($jpeg, $offset + 2, 2);

            if ($marker === self::START_OF_SCAN || $length < 2) {
                break;
            }

            if ($marker === self::APP1 && substr($jpeg, $offset + 4, 6) === "Exif\0\0") {
                return self::fromTiff(substr($jpeg, $offset + 10, $length - 8));
            }
        }

        return 1;
    }

    private static function fromTiff(string $tiff): int
    {
        $isLittleEndian = str_starts_with($tiff, 'II');
        $directory = self::number($tiff, 4, 4, $isLittleEndian);
        $count = self::number($tiff, $directory, 2, $isLittleEndian);

        for ($entry = $directory + 2; $count > 0 && $entry < strlen($tiff); $entry += 12, $count--) {
            if (self::number($tiff, $entry, 2, $isLittleEndian) === self::ORIENTATION_TAG) {
                $orientation = self::number($tiff, $entry + 8, 2, $isLittleEndian);

                return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
            }
        }

        return 1;
    }

    /**
     * @return int the number in these bytes, in which bytes past the end are left out
     */
    private static function number(string $bytes, int $offset, int $length, bool $isLittleEndian = false): int
    {
        $number = substr($bytes, $offset, $length);

        return (int) hexdec(bin2hex($isLittleEndian ? strrev($number) : $number));
    }
}
