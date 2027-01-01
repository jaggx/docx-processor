<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Exception\InvalidTemplate;
use Jaggx\DocxProcessor\Template;

it('accepts a main document part with another name', function (): void {
    $path = temporaryDirectory() . '/renamed.docx';
    copy(fixture('minimal.docx'), $path);
    $zip = new ZipArchive();
    $zip->open($path);
    $zip->renameName('word/document.xml', 'word/document2.xml');

    foreach (['[Content_Types].xml', '_rels/.rels'] as $part) {
        $zip->addFromString($part, str_replace('document.xml', 'document2.xml', (string) $zip->getFromName($part)));
    }

    $zip->close();

    expect(Template::open($path))->toBeInstanceOf(Template::class);
});

it('rejects broken content types', function (): void {
    $types = readPart(fixture('minimal.docx'), '[Content_Types].xml');

    Template::open(docxWithParts(['[Content_Types].xml' => str_replace('</Types>', '', $types)]));
})->throws(InvalidTemplate::class);

it('finds the numbering part through its relationship', function (string $target, string $part): void {
    $template = docxWithParts([
        'word/_rels/document.xml.rels' => numberingRelationship($target),
        $part => '<w:numbering xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:abstractNum w:abstractNumId="7"><w:lvl w:ilvl="0"><w:numFmt w:val="decimal"/></w:lvl></w:abstractNum>'
            . '<w:num w:numId="4"><w:abstractNumId w:val="7"/></w:num><w:numIdMacAtCleanup w:val="1"/></w:numbering>',
    ]);
    $output = save(Template::open($template)->insertBulletList('text', ['1']), $template);

    expect(listFormats($output, $part)[0])->toBe(['4' => 'decimal', '5' => 'bullet']);
})->with([
    'relative' => ['lists/n.xml', 'word/lists/n.xml'],
    'parent folder' => ['../n.xml', 'n.xml'],
    'absolute' => ['/custom/n.xml', 'custom/n.xml'],
    'other case' => ['Lists/N.xml', 'word/lists/n.xml'],
    'encoded space' => ['my%20lists.xml', 'word/my lists.xml'],
    'encoded name in the zip' => ['my%20lists.xml', 'word/my%20lists.xml'],
]);

it('finds a main part that is only declared by its extension', function (): void {
    $types = '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/vnd.openxmlformats-officedocument'
        . '.wordprocessingml.document.main+xml"/></Types>';

    expect(readPart(fill(docxWithParts(['[Content_Types].xml' => $types]), ['text' => 'X'])))->toContain('Only X,');
});
