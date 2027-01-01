<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Content\Image;
use Jaggx\DocxProcessor\Content\RichText;
use Jaggx\DocxProcessor\Template;

it('fills both copies of a text box and the paragraph around it', function (): void {
    $body = static fn (string $text): string => '<w:p>' . textBox("<w:p><w:r>$text</w:r></w:p>")
        . "<w:r>$text</w:r></w:p>";

    expect(fillBody($body('<w:t>${a}</w:t>'), 'X'))->toBe($body('<w:t xml:space="preserve">X</w:t>'));
});

it('fills text boxes in a header, in a cell and in a text box', function (string $content): void {
    $header = '<w:hdr xmlns:w="' . WORD . '" xmlns:mc="' . COMPATIBILITY . '">' . $content . '</w:hdr>';
    $xml = readPart(fill(docxWithHeader($header), ['a' => 'X']), 'word/header1.xml');

    expect($xml)->toContain('X</w:t>')->and($xml)->not->toContain('${a}');
})->with([
    'old' => '<w:p><w:r>' . oldTextBox(paragraph('${a}')) . '</w:r></w:p>',
    'in a cell' => str_replace('<w:p/>', '<w:p>' . textBox(paragraph('${a}')) . '</w:p>', TABLE) . '<w:p/>',
    'in a text box' => '<w:p>' . textBox('<w:p>' . textBox(paragraph('${a}')) . '</w:p>') . '</w:p>',
]);

it('does not find a name across the edge of a text box', function (): void {
    $body = '<w:p><w:r><w:t>${</w:t></w:r><w:r>' . oldTextBox(paragraph('a}')) . '</w:r></w:p>';

    expect(fillBody($body, 'X'))->toBe($body);
});

it('leaves a text box in a tracked deletion alone', function (): void {
    $body = '<w:p><w:del w:id="1" w:author="A"><w:r>' . oldTextBox(paragraph('${a}')) . '</w:r></w:del></w:p>';

    expect(fillBody($body, 'X'))->toBe($body);
});

it('splits the paragraph in the text box, not the one around it', function (Closure $edit, string $expected): void {
    $xml = editBody('<w:p>' . textBox(paragraph('x ${a} y')) . '<w:r><w:t>z</w:t></w:r></w:p>', $edit);
    $boxes = contents($xml, 'txbxContent');

    expect(array_map(tableOutline(...), $boxes))->toBe([$expected, $expected])
        ->and($xml)->toEndWith('</w:r><w:r><w:t>z</w:t></w:r></w:p>');
})->with([
    'paragraph break' => [
        static fn (Template $document) => $document->setText('a', RichText::create()->add('1')->addParagraphBreak()),
        "x 1\n y\n",
    ],
    'list' => [bullets(), "x\n1\n2\ny\n"],
    'table' => [static fn (Template $document) => $document->insertTable('a', [['1', '2']]), "x\n1|2\ny\n"],
]);

it('keeps a paragraph after a table that ends a text box', function (): void {
    $xml = editBody(
        '<w:p>' . textBox(paragraph('${a}')) . '</w:p>',
        static fn (Template $document) => $document->insertTable('a', [['1']]),
    );

    expect(substr_count($xml, '</w:tbl><w:p/></w:txbxContent>'))->toBe(2);
});

it('lists the names in a text box once', function (): void {
    $content = paragraph('${a}') . paragraph('${b}') . paragraph('${c}') . paragraph('${/b}');
    $document = Template::open(docxWithBody('<w:p>' . textBox($content) . '</w:p>'));

    expect($document->placeholders())->toBe(['a', 'c'])->and($document->blocks())->toBe(['b']);
});

it('clones and removes a block in a text box', function (int $count, string $expected): void {
    $xml = editBody(
        '<w:p>' . textBox(paragraph('${b}') . paragraph('${a}') . paragraph('${/b}')) . '</w:p>',
        static fn (Template $document) => $document->cloneBlock('b', $count, indexed: true),
    );

    expect(array_map(tableOutline(...), contents($xml, 'txbxContent')))->toBe([$expected, $expected]);
})->with([[2, "\${a#1}\n\${a#2}\n"], [0, "\n"]]);

it('leaves a block alone that has only one marker in the text box', function (): void {
    $body = paragraph('${b}') . '<w:p>' . textBox(paragraph('${/b}')) . '</w:p>';

    expect(editBody($body, static fn (Template $document) => $document->removeBlock('b')))->toBe($body);
});

it('indexes the names of text boxes in a clone', function (): void {
    $xml = editBody(
        paragraph('${b}') . '<w:p>' . textBox(paragraph('${a}')) . '</w:p>' . paragraph('${/b}'),
        static fn (Template $document) => $document->cloneBlock('b', 2, indexed: true),
    );

    expect(array_map(strip_tags(...), contents($xml, 'txbxContent')))
        ->toBe(['${a#1}', '${a#1}', '${a#2}', '${a#2}']);
});

it('removes a bookmark that loses one of its halves in both copies of a text box', function (): void {
    $content = paragraph('${b}') . '<w:p><w:bookmarkStart w:id="1" w:name="B"/></w:p>' . paragraph('${/b}')
        . '<w:p><w:bookmarkEnd w:id="1"/></w:p>';
    $xml = editBody(
        '<w:p>' . textBox($content) . '</w:p>',
        static fn (Template $document) => $document->removeBlock('b'),
    );

    expect($xml)->not->toContain('bookmark');
});

it('fills the text boxes of a real document', function (string $fixture): void {
    $document = Template::open(fixture($fixture))
        ->cloneBlock('item', 2, indexed: true)
        ->setMultipleText(['customer' => 'Ada', 'name#1' => 'Coffee', 'name#2' => 'Tea'])
        ->setImage('logo', Image::fromString(png(400, 100)))
        ->insertBulletList('notes', ['Fragile', 'Keep dry'])
        ->insertTable('table', [['1', '2']]);
    $xml = readPart(save($document, fixture($fixture)));

    expect($document->placeholders())->toBe([])
        ->and($document->blocks())->toBe([])
        ->and(substr_count($xml, 'Coffee'))->toBe(2)
        ->and(substr_count($xml, 'Fragile'))->toBe(2);
})->with(['text-boxes.docx', 'word-text-boxes.docx']);
