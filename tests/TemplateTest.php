<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Content\Image;
use Jaggx\DocxProcessor\Exception\CannotSaveDocument;
use Jaggx\DocxProcessor\Exception\DocxProcessorException;
use Jaggx\DocxProcessor\Exception\InvalidTemplate;
use Jaggx\DocxProcessor\Template;

it('saves an opened template unchanged', function (string $name): void {
    $output = temporaryDirectory() . '/out.docx';

    Template::open(fixture($name))->saveAs($output);

    expect(file_get_contents($output))->toBe(file_get_contents(fixture($name)));
})->with(['minimal.docx', 'sections.docx', 'word-markup.docx']);

it('replaces an existing output file and leaves no temporary files', function (): void {
    $directory = temporaryDirectory();
    file_put_contents($directory . '/out.docx', 'old');

    Template::open(fixture('minimal.docx'))->saveAs($directory . '/out.docx');

    expect(file_get_contents($directory . '/out.docx'))->toBe(file_get_contents(fixture('minimal.docx')))
        ->and(scandir($directory))->toBe(['.', '..', 'out.docx']);
});

it('rejects a missing template', function (): void {
    Template::open(__DIR__ . '/Fixtures/missing.docx');
})->throws(InvalidTemplate::class, 'missing.docx" does not exist');

it('rejects a file that is not a zip', function (): void {
    Template::open(__FILE__);
})->throws(InvalidTemplate::class, 'The template "' . __FILE__ . '" is not a .docx file.');

it('rejects a zip that is not a docx', function (): void {
    $path = temporaryDirectory() . '/other.zip';
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE);
    $zip->addFromString('hello.txt', 'hello');
    $zip->close();

    Template::open($path);
})->throws(InvalidTemplate::class);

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

it('rejects a broken styles part', function (): void {
    Template::open(docxWithStyles('<broken>'));
})->throws(InvalidTemplate::class);

it('rejects a broken header', function (): void {
    Template::open(docxWithHeader('<w:hdr'));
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

it('can be edited further after saving', function (): void {
    $directory = temporaryDirectory();
    $template = docxWithBody('<w:p><w:r><w:t>${a} ${b}</w:t></w:r></w:p>');

    Template::open($template)
        ->setText('a', 'A')
        ->saveAs($directory . '/one.docx')
        ->setText('b', 'B')
        ->saveAs($directory . '/two.docx');

    expectValidChanges($template, $directory . '/one.docx');
    expectValidChanges($template, $directory . '/two.docx');
    expect(readPart($directory . '/one.docx'))->toContain('A ${b}')
        ->and(readPart($directory . '/two.docx'))->toContain('A B')
        ->and(scandir($directory))->toBe(['.', '..', 'one.docx', 'two.docx']);
});

it('does not need the template after opening it', function (Closure $change): void {
    $relationships = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>';
    $template = docxWithParts(['word/_rels/header1.xml.rels' => $relationships], 'text.docx');
    $edit = static fn (Template $document): Template => $document->setImage('header-text', Image::fromBytes(png()));
    $expected = $edit(Template::open($template))->toBytes();
    $document = $edit(Template::open($template));
    $change($template);

    foreach (['word/document.xml', 'word/header1.xml', 'word/styles.xml', '[Content_Types].xml'] as $part) {
        expect(readPart(asFile($document->toBytes()), $part))->toBe(readPart(asFile($expected), $part));
    }
})->with([
    'deleted' => [static fn (string $template): bool => unlink($template)],
    'replaced' => [static fn (string $template): bool => copy(fixture('minimal.docx'), $template)],
]);

it('can save over the template more than once', function (): void {
    $template = docxWithBody(paragraph('${a}') . paragraph('${image}') . paragraph('${/a}') . paragraph('${b}'));

    Template::open($template)
        ->setImage('image', Image::fromBytes(png()))
        ->saveAs($template)
        ->removeBlock('a')
        ->setText('b', 'B')
        ->saveAs($template);

    expect(readPart($template))->toContain('B')
        ->and(mediaFiles($template))->toBe([]);
});

it('leaves the template and the other parts as they were', function (): void {
    $before = file_get_contents(fixture('text.docx'));

    $output = fill(fixture('text.docx'), ['total' => '5']);

    expect(file_get_contents(fixture('text.docx')))->toBe($before)
        ->and(readPart($output, 'word/styles.xml'))->toBe(readPart(fixture('text.docx'), 'word/styles.xml'))
        ->and(readPart($output, 'word/header1.xml'))->toBe(readPart(fixture('text.docx'), 'word/header1.xml'));
});

it('lists each placeholder and block once, in the order of the document', function (): void {
    $document = Template::open(docxWithBody(
        paragraph('${b} and ${a}') . paragraph('${outer}') . paragraph('${inner}') . paragraph('${c}')
        . paragraph('${/inner}') . paragraph('${/outer}') . paragraph('${a}')
        . paragraph('${inner}') . paragraph('${/inner}'),
    ));

    expect($document->placeholders())->toBe(['b', 'a', 'c'])
        ->and($document->blocks())->toBe(['outer', 'inner']);
});

it('tells placeholders and markers apart', function (string $body, array $placeholders, array $blocks): void {
    $document = Template::open(docxWithBody($body));

    expect($document->placeholders())->toBe($placeholders)->and($document->blocks())->toBe($blocks);
})->with([
    'no names' => [paragraph('Text'), [], []],
    'unclosed' => [paragraph('${a}') . paragraph('In'), ['a'], []],
    'unopened' => [paragraph('In') . paragraph('${/a}'), [], []],
    'wrong order' => [paragraph('${/a}') . paragraph('${a}'), ['a'], []],
    'same name for both' => [paragraph('${a}') . paragraph('Is ${a}') . paragraph('${/a}'), ['a'], ['a']],
    'digits' => [paragraph('${1}') . paragraph('${2}') . paragraph('${/2}'), ['1'], ['2']],
    'invalid name' => [paragraph('${a b}'), [], []],
    'page breaks' => [
        '<w:p><w:r><w:t>${a}</w:t><w:br w:type="page"/><w:t>${b}</w:t></w:r></w:p>' . paragraph('${/a}'),
        ['b'],
        ['a'],
    ],
]);

it('lists the names in headers, footers, cells and split runs', function (): void {
    expect(Template::open(fixture('text.docx'))->placeholders())->toContain('customer', 'header-text', 'in_cell')
        ->and(Template::open(fixture('word-split-runs.docx'))->blocks())->toBe(['block']);
});

it('lists what is in the document after an edit', function (): void {
    $document = Template::open(docxWithBody(
        paragraph('${a}') . paragraph('${b}') . paragraph('${c}') . paragraph('${/b}') . paragraph('${/a}'),
    ))->cloneBlock('a', 2, indexed: true);

    expect($document->blocks())->toBe(['b#1', 'b#2'])
        ->and($document->placeholders())->toBe(['c#1', 'c#2'])
        ->and($document->setText('c#1', '${new}')->placeholders())->toBe(['new', 'c#2']);
});

it('does not change the document', function (): void {
    $document = Template::open(fixture('blocks.docx'));
    $document->placeholders();
    $document->blocks();
    $output = save($document, fixture('blocks.docx'));

    expect(file_get_contents($output))->toBe(file_get_contents(fixture('blocks.docx')));
});
