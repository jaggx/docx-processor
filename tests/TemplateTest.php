<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Exception\CannotSaveDocument;
use Jaggx\DocxProcessor\Exception\DocxProcessorException;
use Jaggx\DocxProcessor\Exception\InvalidTemplate;
use Jaggx\DocxProcessor\Template;

it('saves an opened template unchanged', function (string $name): void {
    $output = temporaryDirectory() . '/out.docx';

    Template::open(fixture($name))->saveAs($output);

    expect(file_get_contents($output))->toBe(file_get_contents(fixture($name)));
})->with(['minimal.docx', 'sections.docx', 'word-markup.docx']);

it('can be saved more than once', function (): void {
    $directory = temporaryDirectory();

    Template::open(fixture('minimal.docx'))
        ->saveAs($directory . '/one.docx')
        ->saveAs($directory . '/two.docx');

    expect($directory . '/one.docx')->toBeFile()
        ->and($directory . '/two.docx')->toBeFile();
});

it('replaces an existing output file and leaves no temporary files', function (): void {
    $directory = temporaryDirectory();
    file_put_contents($directory . '/out.docx', 'old');

    Template::open(fixture('minimal.docx'))->saveAs($directory . '/out.docx');

    expect(file_get_contents($directory . '/out.docx'))->toBe(file_get_contents(fixture('minimal.docx')))
        ->and(scandir($directory))->toBe(['.', '..', 'out.docx']);
});

it('rejects a missing template', function (): void {
    Template::open(__DIR__ . '/Fixtures/missing.docx');
})->throws(InvalidTemplate::class);

it('rejects a file that is not a zip', function (): void {
    Template::open(__FILE__);
})->throws(InvalidTemplate::class);

it('rejects a zip that is not a docx', function (): void {
    $path = temporaryDirectory() . '/other.zip';
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE);
    $zip->addFromString('hello.txt', 'hello');
    $zip->close();

    Template::open($path);
})->throws(InvalidTemplate::class);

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

it('rejects a broken document part', function (string $xml): void {
    Template::open(docxWithParts(['word/document.xml' => $xml]));
})->with([
    'empty' => '',
    'malformed' => '<w:document',
    'not a document' => '<other/>',
    'DOCTYPE' => '<!DOCTYPE w:document><w:document '
        . 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body/></w:document>',
    'Strict' => '<w:document xmlns:w="http://purl.oclc.org/ooxml/wordprocessingml/main"><w:body/></w:document>',
])->throws(InvalidTemplate::class);

it('rejects broken content types', function (): void {
    $types = readPart(fixture('minimal.docx'), '[Content_Types].xml');

    Template::open(docxWithParts(['[Content_Types].xml' => str_replace('</Types>', '', $types)]));
})->throws(InvalidTemplate::class);

it('rejects a broken header', function (): void {
    $types = str_replace(
        '</Types>',
        '<Override PartName="/word/header1.xml" ContentType="application/vnd.openxmlformats-officedocument'
            . '.wordprocessingml.header+xml"/></Types>',
        readPart(fixture('minimal.docx'), '[Content_Types].xml'),
    );

    Template::open(docxWithParts(['[Content_Types].xml' => $types, 'word/header1.xml' => '<w:hdr']));
})->throws(InvalidTemplate::class);

it('reports an output that cannot be written', function (): void {
    Template::open(fixture('minimal.docx'))->saveAs(temporaryDirectory() . '/missing/out.docx');
})->throws(CannotSaveDocument::class);

it('cleans up when the output cannot be put in place', function (): void {
    $directory = temporaryDirectory();
    mkdir($directory . '/taken');

    try {
        expect(fn () => Template::open(fixture('minimal.docx'))->saveAs($directory . '/taken'))
            ->toThrow(DocxProcessorException::class)
            ->and(scandir($directory))->toBe(['.', '..', 'taken']);
    } finally {
        rmdir($directory . '/taken');
    }
});
