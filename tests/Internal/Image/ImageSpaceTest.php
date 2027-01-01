<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Content\Image;
use Jaggx\DocxProcessor\Template;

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
