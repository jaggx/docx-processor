<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Content\Image;
use Jaggx\DocxProcessor\Format\Length;

it('puts a photo upright', function (
    int $orientation,
    string $transform,
    array $expected,
    bool $isLittleEndian = false,
): void {
    $xml = imageBody(Image::fromString(jpeg(96, 48, $orientation, $isLittleEndian), width: Length::inches(1)));

    expect($xml)->toContain("<a:xfrm$transform>")
        ->and(imageSizes($xml))->toBe([$expected]);
})->with([
    [1, '', [1440, 720]],
    [2, ' flipH="1"', [1440, 720]],
    [3, ' rot="10800000"', [1440, 720]],
    [4, ' rot="10800000" flipH="1"', [1440, 720]],
    // The size is that before the rotation.
    [5, ' rot="16200000" flipH="1"', [2880, 1440]],
    [6, ' rot="5400000"', [2880, 1440]],
    [7, ' rot="5400000" flipH="1"', [2880, 1440]],
    [8, ' rot="16200000"', [2880, 1440]],
    [9, '', [1440, 720]],
    'little endian' => [6, ' rot="5400000"', [2880, 1440], true],
]);

it('puts a real photo upright', function (): void {
    $photo = Image::fromFile(fixture('exif-orientation-examples/Landscape_6.jpg'), width: Length::inches(3));
    $xml = imageBody($photo);

    expect($xml)->toContain('<a:xfrm rot="5400000">')
        ->and(imageSizes($xml))->toBe([[2880, 4320]]);
});
