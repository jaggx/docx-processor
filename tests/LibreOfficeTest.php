<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Content\Cell;
use Jaggx\DocxProcessor\Content\Image;
use Jaggx\DocxProcessor\Content\RichText;
use Jaggx\DocxProcessor\Content\Table;
use Jaggx\DocxProcessor\Format\Align;
use Jaggx\DocxProcessor\Format\Length;
use Jaggx\DocxProcessor\Template;
use PHPUnit\Framework\Assert;

beforeEach(function (): void {
    exec('command -v soffice', $output, $exitCode);

    if ($exitCode !== 0 && getenv('CI') === false) {
        Assert::markTestSkipped('LibreOffice is not installed.');
    }
});

it('shows text in the body, headers, footers and cells', function (): void {
    $output = fill(
        fixture('text.docx'),
        ['customer' => "Ada & <Co>\n2\t3", 'header-text' => 'Top', 'in_cell' => 'Boxed'],
    );
    $document = openInLibreOffice($output);

    expect(textOf($document, '//office:text/text:p')[0])->toBe('Dear Ada & <Co>|2→3,')
        ->and(textOf($document, '//table:table-cell/text:p'))->toBe(['Cell', 'Boxed'])
        ->and(textOf($document, '//style:header/text:p'))->toBe(['Header Top'])
        ->and(textOf($document, '//style:footer/text:p'))->toBe(['Footer Ada & <Co>|2→3']);
});

it('shows the formatting and breaks of rich text', function (): void {
    $template = docxWithBody(paragraph('${a}'));
    $value = RichText::create()
        ->add('1', bold: true)
        ->add('2', color: 'FF0000', size: 20)
        ->addPageBreak()
        ->add('3')
        ->addParagraphBreak()
        ->add('4');
    $document = openInLibreOffice(fill($template, ['a' => $value]));

    expect(textOf($document, '//office:text/text:p'))->toBe(['12', '3', '4'])
        ->and(styleOf($document, '//text:span[. = "1"]', 'fo:font-weight'))->toBe('bold')
        ->and(styleOf($document, '//text:span[. = "2"]', 'fo:color'))->toBe('#ff0000')
        ->and(styleOf($document, '//text:span[. = "2"]', 'fo:font-size'))->toBe('20pt')
        ->and(styleOf($document, '//text:p[. = "3"]', 'fo:break-before'))->toBe('page');
});

it('shows links', function (): void {
    $template = docxWithBody(paragraph('See ${a}.'));
    $value = RichText::create()->addLink('our site', 'https://example.com/a b');
    $document = openInLibreOffice(fill($template, ['a' => $value]));

    expect(textOf($document, '//text:a'))->toBe(['our site'])
        ->and(textOf($document, '//text:a/@*[local-name() = "href"]'))->toBe(['https://example.com/a%20b']);
});

it('shows images in their size and upright', function (): void {
    $template = docxWithBody(paragraph('${a}') . paragraph('${b}'));
    $photo = Image::fromFile(fixture('exif-orientation-examples/Landscape_6.jpg'), width: Length::cm(3));
    $images = ['a' => Image::fromBytes(png(), width: Length::cm(4)), 'b' => $photo];
    $document = openInLibreOffice(save(Template::open($template)->setMultipleImages($images), $template));
    $sides = static fn (string $side): array => array_map(
        centimetres(...),
        textOf($document, "//drawing:frame/@svg:$side"),
    );

    // The size is that before the rotation.
    expect($sides('width'))->toBe([4.0, 2.0])
        ->and($sides('height'))->toBe([2.0, 3.0])
        ->and($document->evaluate('string((//drawing:frame)[2]/@drawing:transform)'))->toContain('rotate');
});

it('numbers lists next to those of the template', function (): void {
    $template = fixture('lists-and-tables.docx');
    $document = Template::open($template)
        ->insertNumberedList('alone', ['A', '${nested}'])
        ->insertBulletList('inline', ['C'])
        ->insertNumberedList('nested', ['D', 'E']);

    expect(array_slice(linesInLibreOffice(save($document, $template)), 0, 12))->toBe([
        '1. A', '1. D', '2. E', 'Items:', '• C', 'as agreed.',
        'Existing bullets:', '• One', '• Two', 'Existing numbers:', '1. First', '2. Second',
    ]);
});

it('shows the layout of tables', function (): void {
    $template = docxWithBody(paragraph('${a}'));
    $table = Table::create(columnWidths: [3, 1], width: Length::cm(8))
        ->addRow(['1', Cell::create('2', align: Align::Right, background: 'EEEEEE')], header: true)
        ->addRow([Cell::create('3', columnSpan: 2)])
        ->addRow([Cell::create('4', rowSpan: 2), '5'])
        ->addRow(['6']);
    $document = openInLibreOffice(save(Template::open($template)->insertTable('a', $table), $template));
    $width = static fn (string $column): float
        => centimetres(styleOf($document, "//table:table-column[$column]", 'style:column-width'));

    expect(textOf($document, '//table:table-cell'))->toHaveCount(6)
        ->and(textOf($document, '//table:table-header-rows//text:p'))->toBe(['1', '2'])
        ->and(textOf($document, '//table:table-cell[@table:number-columns-spanned = 2]/text:p'))->toBe(['3'])
        ->and(textOf($document, '//table:table-cell[@table:number-rows-spanned = 2]/text:p'))->toBe(['4'])
        ->and([$width('1'), $width('2')])->toBe([6.0, 2.0])
        ->and(styleOf($document, '//table:table-cell[text:p = "2"]', 'fo:background-color'))->toBe('#eeeeee')
        // The value depends on the version of LibreOffice.
        ->and(styleOf($document, '//text:p[. = "2"]', 'fo:text-align'))->toBeIn(['end', 'right']);
});

it('shows every clone of a block with its images and lists', function (): void {
    $template = docxWithBody(
        paragraph('${b}') . paragraph('${name}') . paragraph('${logo}') . paragraph('${list}') . paragraph('${/b}'),
    );
    $document = Template::open($template)
        ->setImage('logo', Image::fromBytes(png()))
        ->cloneBlock('b', 2, indexed: true)
        ->setMultipleText(['name#1' => 'A', 'name#2' => 'B'])
        ->insertNumberedList('list#1', ['C', 'D'])
        ->insertNumberedList('list#2', ['E']);
    $output = save($document, $template);

    expect(array_values(array_filter(linesInLibreOffice($output))))->toBe(['A', '1. C', '2. D', 'B', '1. E'])
        ->and(textOf(openInLibreOffice($output), '//drawing:frame//office:binary-data'))->toHaveCount(2);
});

it('shows the content of text boxes', function (string $fixture): void {
    $document = Template::open(fixture($fixture))
        ->cloneBlock('item', 2, indexed: true)
        ->setMultipleText(['customer' => 'Ada', 'name#1' => 'Coffee', 'name#2' => 'Tea'])
        ->setImage('logo', Image::fromBytes(png()))
        ->insertBulletList('notes', ['Fragile', 'Keep dry'])
        ->insertTable('table', [['1', '2']]);
    $result = openInLibreOffice(save($document, fixture($fixture)));
    $text = implode("\n", textOf($result, '//office:text//text:p[not(.//text:p)]'));

    expect($text)->toContain('Ada', "Fragile\nKeep dry", "1\n2", "Coffee\nTea")
        ->and($text)->not->toContain('${')
        ->and(textOf($result, '//drawing:frame//office:binary-data'))->toHaveCount(1);
})->with(['text-boxes.docx', 'word-text-boxes.docx']);

it('notices a document that LibreOffice cannot open', function (): void {
    $path = docxWithParts(['word/document.xml' => '<w:document']);

    expect(static fn () => openInLibreOffice($path))->toThrow(RuntimeException::class, 'LibreOffice cannot convert');
});
