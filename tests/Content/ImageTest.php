<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Content\Image;
use Jaggx\DocxProcessor\Exception\InvalidArgument;
use Jaggx\DocxProcessor\Format\Length;
use Jaggx\DocxProcessor\Template;

it('puts the image in the line, in every occurrence', function (): void {
    $xml = imageBody(
        Image::fromString(png(), description: 'A "logo" <1>'),
        '<w:p><w:r><w:rPr><w:b/></w:rPr><w:t>x ${a} y ${a}</w:t></w:r></w:p>',
    );
    $outline = strip_tags((string) preg_replace('~<w:drawing>.*?</w:drawing>~s', '[image]', $xml));

    expect($outline)->toBe('x [image] y [image]')
        ->and(contents($xml, 'p'))->toHaveCount(1)
        ->and($xml)->toContain('<w:r><w:rPr><w:b/></w:rPr><w:drawing>')
        ->toContain('<wp:docPr id="1" name="Picture 1" descr="A &quot;logo&quot; &lt;1&gt;"/>')
        ->toContain('<wp:docPr id="2" name="Picture 2"');
});

it('sets several images at once', function (): void {
    $images = [
        'b' => Image::fromString(png(), description: 'B'),
        'a' => Image::fromString(png(), description: 'A'),
        'unknown' => Image::fromString(png()),
    ];
    $xml = editBody(
        paragraph('${a} x ${b} ${a}') . paragraph('${b} ${c}'),
        static fn (Template $document): Template => $document->setMultipleImages($images),
    );
    $outline = preg_replace('~<w:drawing>.*?descr="(\w)".*?</w:drawing>~s', '[$1]', $xml);

    expect(strip_tags(str_replace('</w:p>', "\n", (string) $outline)))->toBe("[A] x [B] [A]\n[B] \${c}\n");
});

it('leaves out an empty description', function (): void {
    expect(imageBody(Image::fromString(png())))->not->toContain('descr');
});

it('ignores a name that is not in the document or marks a block', function (): void {
    $template = docxWithBody(paragraph('${a}') . paragraph('x') . paragraph('${/a}'));
    $image = Image::fromString(png());
    $output = save(Template::open($template)->setImage('a', $image)->setImage('b', $image), $template);

    expect(file_get_contents($output))->toBe(file_get_contents($template));
});

it('sizes the image', function (?Length $width, ?Length $height, array $expected): void {
    expect(imageSizes(imageBody(Image::fromString(png(96, 48), $width, $height))))->toBe([$expected]);
})->with([
    'no size' => [null, null, [1440, 720]],
    'width' => [Length::inches(2), null, [2880, 1440]],
    'height' => [null, Length::inches(2), [5760, 2880]],
    'both' => [Length::inches(1), Length::inches(3), [1440, 4320]],
    'wider than the text' => [Length::inches(20), null, [28800, 14400]],
]);

it('reads files, strings, base64 and data URIs', function (): void {
    $path = temporaryDirectory() . '/image.txt';
    file_put_contents($path, png());
    $image = Image::fromString(png());

    expect(Image::fromFile($path))->toEqual($image)
        ->and(Image::fromBase64(chunk_split(base64_encode(png()))))->toEqual($image)
        ->and(Image::fromBase64('data:image/jpeg;base64,' . base64_encode(png())))->toEqual($image);
});

it('accepts a GIF', function (): void {
    $gif = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    expect(imageSizes(imageBody(Image::fromBase64($gif))))->toBe([[15, 15]]);
});

it('rejects what is not an image', function (Closure $create): void {
    expect($create)->toThrow(InvalidArgument::class);
})->with([
    'missing file' => [static fn (): Image => Image::fromFile(__DIR__ . '/missing.png')],
    'directory' => [static fn (): Image => Image::fromFile(__DIR__)],
    'URL' => [static fn (): Image => Image::fromFile('https://example.com/image.png')],
    'other file' => [static fn (): Image => Image::fromFile(__FILE__)],
    'empty' => [static fn (): Image => Image::fromString('')],
    'cut off' => [static fn (): Image => Image::fromString(substr(png(), 0, 12))],
    'other format' => [static fn (): Image => Image::fromString('BM' . pack('VvvVVVVvv', 58, 0, 0, 54, 40, 1, 1, 1, 24)
        . str_repeat("\0", 28))],
    'invalid base64' => [static fn (): Image => Image::fromBase64('?')],
    'data URI without base64' => [static fn (): Image => Image::fromBase64('data:image/png,abc')],
]);

it('rejects a size that is not possible', function (?Length $width, ?Length $height): void {
    Image::fromString(png(), $width, $height);
})->with([
    'no width' => [Length::cm(0), null],
    'no height' => [Length::cm(1), Length::cm(0)],
    'other side too long' => [null, Length::inches(20)],
])->throws(InvalidArgument::class);
