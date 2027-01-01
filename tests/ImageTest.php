<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Content\Image;
use Jaggx\DocxProcessor\Exception\InvalidArgument;
use Jaggx\DocxProcessor\Format\Length;
use Jaggx\DocxProcessor\Template;

const SECTION = '<w:sectPr><w:pgSz w:w="6000" w:h="5000"/>'
    . '<w:pgMar w:top="-500" w:right="400" w:bottom="500" w:left="500" w:header="0" w:footer="0" w:gutter="100"/>';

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

it('stores an image once for each part that has it', function (): void {
    $header = '<w:hdr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
        . paragraph('${a}') . '</w:hdr>';
    $body = readPart(docxWithBody(paragraph('${a} ${b}')));
    $template = docxWithContentType('/word/header1.xml', 'header', [
        'word/header1.xml' => $header,
        'word/document.xml' => $body,
    ]);
    $document = Template::open($template)
        ->setImage('a', Image::fromString(png()))
        ->setImage('b', Image::fromBase64(base64_encode(png())));
    $output = save($document, $template);
    $files = mediaFiles($output);
    $target = 'Target="' . substr($files[0] ?? '', strlen('word/')) . '"';

    expect($files)->toHaveCount(1)
        ->and(readPart($output, $files[0]))->toBe(png())
        ->and(substr_count(readPart($output, 'word/_rels/document.xml.rels'), $target))->toBe(1)
        ->and(substr_count(readPart($output, 'word/_rels/header1.xml.rels'), $target))->toBe(1)
        ->and(substr_count(readPart($output, '[Content_Types].xml'), 'ContentType="image/png"'))->toBe(1);
});

it('connects the image to its relationship', function (): void {
    $template = docxWithBody(paragraph('${a}'));
    $output = save(Template::open($template)->setImage('a', Image::fromString(png())), $template);
    preg_match('~r:embed="([^"]+)"~', readPart($output), $match);

    expect(readPart($output, 'word/_rels/document.xml.rels'))->toContain('Id="' . ($match[1] ?? '?') . '"');
});

it('keeps the image in the clones of a block', function (): void {
    $template = docxWithBody(paragraph('${b}') . paragraph('${a}') . paragraph('${/b}'));
    $document = Template::open($template)->setImage('a', Image::fromString(png()))->cloneBlock('b', 3);
    $output = save($document, $template);
    preg_match_all('~<wp:docPr id="(\d+)"~', readPart($output), $ids);

    expect($ids[1])->toBe(['1', '2', '3'])->and(mediaFiles($output))->toHaveCount(1);
});

it('leaves out images that were removed again, also in a later save', function (): void {
    $template = docxWithBody(paragraph('${b}') . paragraph('${a}') . paragraph('${/b}') . paragraph('x'));
    $document = Template::open($template)->setImage('a', Image::fromString(png()));

    expect(mediaFiles(save($document, $template)))->toHaveCount(1);

    $output = save($document->removeBlock('b'), $template);

    expect(mediaFiles($output))->toBe([])
        ->and(readPart($output, 'word/_rels/document.xml.rels'))->not->toContain('image')
        ->and(readPart($output, '[Content_Types].xml'))->not->toContain('image/png');
});

it('adds an image to an output that already has it', function (): void {
    $template = docxWithBody(paragraph('${a} ${b}'));
    $image = Image::fromString(png());
    $first = save(Template::open($template)->setImage('a', $image), $template);
    $second = save(Template::open($first)->setImage('b', $image), $first);

    expect(mediaFiles($second))->toHaveCount(1)
        ->and(substr_count(readPart($second, 'word/_rels/document.xml.rels'), 'Id="image-'))->toBe(1)
        ->and(readPart($second))->toContain('id="2"');
});

it('can be combined with a list that adds a part', function (): void {
    $template = docxWithBody(paragraph('${a}') . paragraph('${b}'));
    $document = Template::open($template)
        ->insertBulletList('b', ['1'])
        ->setImage('a', Image::fromString(png()));
    $output = save($document, $template);

    expect(readPart($output, 'word/_rels/document.xml.rels'))
        ->toContain('relationships/numbering', 'relationships/image')
        ->and(readPart($output, '[Content_Types].xml'))->toContain('numbering+xml', 'image/png');
});

it('overrides a content type that the template has for the extension', function (): void {
    $types = readPart(fixture('minimal.docx'), '[Content_Types].xml');
    $default = '<Default Extension="PNG" ContentType="image/x-other"/>';
    $template = docxWithParts([
        '[Content_Types].xml' => (string) preg_replace('~<Default~', $default . '<Default', $types, 1),
        'word/document.xml' => readPart(docxWithBody(paragraph('${a}'))),
    ]);
    $output = save(Template::open($template)->setImage('a', Image::fromString(png())), $template);

    expect(readPart($output, '[Content_Types].xml'))
        ->toContain($default, 'PartName="/' . (mediaFiles($output)[0] ?? '?') . '" ContentType="image/png"');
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

it('shrinks an image without a size to the space for text', function (string $body, array $expected): void {
    expect(imageSizes(imageBody(Image::fromString(png(2000, 1000)), $body)))->toBe([$expected]);
})->with(function (): array {
    $cell = static fn (string $properties, string $table = '', string $content = ''): string
        => '<w:tbl><w:tblPr>' . $table . '</w:tblPr><w:tblGrid/><w:tr><w:tc><w:tcPr>' . $properties . '</w:tcPr>'
            . ($content === '' ? paragraph('${a}') : $content) . '</w:tc></w:tr></w:tbl><w:p/>';
    $end = '<w:p><w:pPr>' . SECTION . '</w:sectPr></w:pPr></w:p>';
    $margins = '<w:tblCellMar><w:left w:w="0" w:type="dxa"/><w:right w:w="38" w:type="dxa"/></w:tblCellMar>';

    return [
        'last section' => [$end . paragraph('${a}'), [9638, 4819]],
        'earlier section' => [paragraph('${a}') . $end, [5000, 2500]],
        'end of a section' => [
            '<w:p><w:pPr>' . SECTION . '</w:sectPr></w:pPr><w:r><w:t>${a}</w:t></w:r></w:p>',
            [5000, 2500],
        ],
        'equal columns' => [
            paragraph('${a}') . str_replace('</w:sectPr>', '<w:cols w:num="2" w:space="200"/></w:sectPr>', $end),
            [2400, 1200],
        ],
        'different columns' => [
            paragraph('${a}') . str_replace(
                '</w:sectPr>',
                '<w:cols w:equalWidth="0"><w:col w:w="3000" w:space="0"/><w:col w:w="2000"/></w:cols></w:sectPr>',
                $end,
            ),
            [2000, 1000],
        ],
        'indent' => [
            '<w:p><w:pPr><w:ind w:left="600" w:right="38"/></w:pPr><w:r><w:t>${a}</w:t></w:r></w:p>',
            [9000, 4500],
        ],
        'cell' => [$cell('<w:tcW w:w="2216" w:type="dxa"/>'), [2000, 1000]],
        'cell with padding of the table' => [$cell('<w:tcW w:w="2038" w:type="dxa"/>', $margins), [2000, 1000]],
        'cell with its own padding' => [
            $cell(
                '<w:tcW w:w="2100" w:type="dxa"/><w:tcMar><w:left w:w="62" w:type="dxa"/></w:tcMar>',
                $margins,
            ),
            [2000, 1000],
        ],
        'cell without a width' => [$cell('<w:tcW w:w="0" w:type="auto"/>'), [9638, 4819]],
        'relative cell' => [
            $cell('<w:tcW w:w="2500" w:type="pct"/>', '<w:tblW w:w="2500" w:type="pct"/>' . $margins),
            [2371, 1185],
        ],
        'nested cell' => [
            $cell('<w:tcW w:w="4216" w:type="dxa"/>', '', $cell('<w:tcW w:w="50%" w:type="pct"/>', $margins)),
            [1962, 981],
        ],
    ];
});

it('shrinks a high image to the height of the page', function (): void {
    $body = paragraph('${a}') . '<w:p><w:pPr>' . SECTION . '</w:sectPr></w:pPr></w:p>';

    expect(imageSizes(imageBody(Image::fromString(png(500, 1000)), $body)))->toBe([[2000, 4000]]);
});

it('fits an image in a header to the narrowest section that has it', function (): void {
    $reference = static fn (string $id): string => '<w:headerReference w:type="default" r:id="' . $id . '"/>';
    $section = static fn (string $references, int $width): string => '<w:sectPr>' . $references
        . '<w:pgSz w:w="' . $width . '" w:h="20000"/><w:pgMar w:top="0" w:right="0" w:bottom="0" w:left="0" '
        . 'w:header="0" w:footer="0" w:gutter="0"/><w:cols w:num="2"/></w:sectPr>';
    $xml = str_replace(
        '<w:document ',
        '<w:document xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" ',
        documentXml(
            '<w:p><w:pPr>' . $section($reference('rId1'), 8000) . '</w:pPr></w:p>'
            . '<w:p><w:pPr>' . $section('', 7000) . '</w:pPr></w:p>'
            . $section($reference('rId2'), 3000),
        ),
    );
    $template = docxWithContentType('/word/header1.xml', 'header', [
        'word/document.xml' => $xml,
        'word/header1.xml' => '<w:hdr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . paragraph('${a}') . '</w:hdr>',
        'word/_rels/document.xml.rels' => str_replace(
            'relationships/numbering',
            'relationships/header',
            numberingRelationship('header1.xml'),
        ),
    ]);
    $output = save(Template::open($template)->setImage('a', Image::fromString(png(2000, 1000))), $template);

    expect(imageSizes(readPart($output, 'word/header1.xml')))->toBe([[7000, 3500]]);
});

it('uses the indents and padding of the styles', function (): void {
    $styles = '<w:docDefaults><w:pPrDefault><w:pPr><w:ind w:right="100"/></w:pPr></w:pPrDefault></w:docDefaults>'
        . '<w:style w:type="paragraph" w:styleId="Base"><w:basedOn w:val="S"/><w:pPr><w:ind w:left="300"/></w:pPr>'
        . '</w:style><w:style w:type="paragraph" w:styleId="S"><w:basedOn w:val="Base"/></w:style>'
        . '<w:style w:type="table" w:default="1" w:styleId="T"><w:tblPr><w:tblCellMar><w:left w:w="50"/>'
        . '<w:right w:w="50"/></w:tblCellMar></w:tblPr></w:style>';
    $body = '<w:tbl><w:tblPr/><w:tblGrid/><w:tr><w:tc><w:tcPr><w:tcW w:w="2500" w:type="dxa"/></w:tcPr>'
        . '<w:p><w:pPr><w:pStyle w:val="S"/></w:pPr><w:r><w:t>${a}</w:t></w:r></w:p></w:tc></w:tr></w:tbl><w:p/>';
    $template = docxWithStyles($styles, ['word/document.xml' => readPart(docxWithBody($body))]);
    $output = save(Template::open($template)->setImage('a', Image::fromString(png(2000, 1000))), $template);

    expect(imageSizes(readPart($output)))->toBe([[2000, 1000]]);
});

it('makes an exact line spacing a minimum', function (string $properties, string $expected): void {
    $styles = '<w:style w:type="paragraph" w:default="1" w:styleId="N"><w:pPr>'
        . '<w:spacing w:line="300" w:lineRule="exact"/></w:pPr></w:style>'
        . '<w:style w:type="paragraph" w:styleId="S"><w:pPr><w:spacing w:line="300" w:lineRule="auto"/></w:pPr>'
        . '</w:style>';
    $paragraph = '<w:p><w:pPr>' . $properties . '</w:pPr><w:r><w:t>${a}</w:t></w:r></w:p>';
    $template = docxWithStyles($styles, ['word/document.xml' => readPart(docxWithBody($paragraph))]);
    $output = save(Template::open($template)->setImage('a', Image::fromString(png())), $template);

    expect(contents(readPart($output), 'pPr'))->toBe([$expected]);
})->with([
    'own' => ['<w:spacing w:line="200" w:lineRule="exact"/>', '<w:spacing w:line="200" w:lineRule="atLeast"/>'],
    'default style' => ['<w:jc w:val="center"/>',
        '<w:spacing w:line="300" w:lineRule="atLeast"/><w:jc w:val="center"/>'],
    'partly own' => ['<w:spacing w:after="0"/>',
        '<w:spacing w:after="0" w:line="300" w:lineRule="atLeast"/>'],
    'not exact' => ['<w:spacing w:line="200"/>', '<w:spacing w:line="200"/>'],
    'style that is not exact' => ['<w:pStyle w:val="S"/>', '<w:pStyle w:val="S"/>'],
]);

it('puts a photo upright', function (int $orientation, string $transform, array $expected): void {
    foreach ([false, true] as $isLittleEndian) {
        $xml = imageBody(Image::fromString(jpeg(96, 48, $orientation, $isLittleEndian), width: Length::inches(1)));

        expect($xml)->toContain("<a:xfrm$transform>")
            ->and(imageSizes($xml))->toBe([$expected]);
    }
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
]);

it('puts a real photo upright', function (): void {
    $photo = Image::fromFile(fixture('exif-orientation-examples/Landscape_6.jpg'), width: Length::inches(3));
    $xml = imageBody($photo);

    expect($xml)->toContain('<a:xfrm rot="5400000">')
        ->and(imageSizes($xml))->toBe([[2880, 4320]]);
});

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
