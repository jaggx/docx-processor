<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Exception\DocxProcessorException;
use Jaggx\DocxProcessor\Template;

it('keeps the content and deletes the markers', function (): void {
    $text = editBlocks(static fn (Template $document) => $document->keepBlock('discount'));

    expect($text)->toContain("Between\nYou get 10% off this order.\n\${with_table}\n");
});

it('removes the markers and the content', function (Closure $edit): void {
    expect(editBlocks($edit))->toContain("Between\n\${with_table}\n");
})->with([
    'removeBlock' => [static fn (Template $document) => $document->removeBlock('discount')],
    'no clones' => [static fn (Template $document) => $document->cloneBlock('discount', 0)],
]);

it('clones the content', function (): void {
    $clone = "Name: \${name}\n\${phone}\nPhone: \${number}\n\${/phone}\n";

    expect(editBlocks(static fn (Template $document) => $document->cloneBlock('person', 2)))
        ->toContain("Before\n" . $clone . $clone . "Between\n");
});

it('indexes the names in the clones, also of nested blocks', function (): void {
    $text = editBlocks(static fn (Template $document) => $document
        ->cloneBlock('person', 2, indexed: true)
        ->cloneBlock('phone#1', 2, indexed: true)
        ->removeBlock('phone#2')
        ->setText('name#1', 'Ada')
        ->setText('number#1#2', '555'));

    expect($text)->toContain("Before\nName: Ada\nPhone: \${number#1#1}\nPhone: 555\nName: \${name#2}\nBetween\n");
});

it('finds markers and indexes names that are split across runs', function (): void {
    $text = editBlocks(
        static fn (Template $document) => $document->cloneBlock('block', 2, indexed: true),
        'word-split-runs.docx',
    );

    expect($text)->toContain("Inside \${name#1}\nInside \${name#2}\n")->not()->toContain('block');
});

it('works in headers', function (): void {
    $header = '<w:hdr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
        . paragraph('${a}') . paragraph('In') . paragraph('${/a}') . '</w:hdr>';
    $path = docxWithHeader($header);
    $output = save(Template::open($path)->removeBlock('a'), $path);

    expect(readPart($output, 'word/header1.xml'))->toContain('<w:p/></w:hdr>');
});

it('applies to every block with the name', function (): void {
    $block = paragraph('${a}') . paragraph('In') . paragraph('${/a}');

    expect(editBody($block . paragraph('Mid') . $block, static fn (Template $document) => $document->keepBlock('a')))
        ->toBe(paragraph('In') . paragraph('Mid') . paragraph('In'));
});

it('leaves anything that is not a complete block alone', function (string $body): void {
    expect(editBody($body, static fn (Template $document) => $document->cloneBlock('a', 3)->removeBlock('a')))
        ->toBe($body);
})->with([
    'unknown' => paragraph('${b}') . paragraph('${/b}'),
    'invalid name' => paragraph('${a b}') . paragraph('${/a b}'),
    'unclosed' => paragraph('${a}') . paragraph('In'),
    'unopened' => paragraph('In') . paragraph('${/a}'),
    'wrong order' => paragraph('${/a}') . paragraph('${a}'),
    'inline' => paragraph('Inline ${a}phrase${/a}.'),
    'marker with other text' => paragraph('${a} x') . paragraph('${/a}'),
    'marker with a break' => '<w:p><w:r><w:br/><w:t>${a}</w:t></w:r></w:p>' . paragraph('${/a}'),
    'line break' => '<w:p><w:r><w:t>${a}</w:t><w:br/><w:t>${/a}</w:t></w:r></w:p>',
    'marker with other text and a break' => '<w:p><w:r><w:t>${a} x</w:t><w:br w:type="page"/></w:r></w:p>'
        . paragraph('${/a}'),
    'different containers' => paragraph('${a}')
        . str_replace('<w:p/>', paragraph('${/a}'), TABLE) . paragraph('End'),
]);

it('accepts markers that share their paragraph with a page or column break', function (
    string $body,
    string $kept,
    string $removed,
    string $cloned,
): void {
    $body = paragraph('Before') . $body . paragraph('After');
    $edit = static fn (int $count): string => str_replace(
        [paragraph('Before'), paragraph('After')],
        '',
        editBody($body, static fn (Template $document) => $document->cloneBlock('a', $count)),
    );

    expect([$edit(1), $edit(0), $edit(2)])->toBe([$kept, $removed, $cloned]);
})->with(function (): array {
    $break = '<w:r><w:br w:type="page"/></w:r>';
    $column = '<w:r><w:br w:type="column"/></w:r>';
    $open = '<w:r><w:t>${a}</w:t></w:r>';
    $close = '<w:r><w:t>${/a}</w:t></w:r>';
    $text = '<w:r><w:t>Text</w:t></w:r>';
    $in = paragraph('In');
    $own = "<w:p>$break</w:p>";

    return [
        'one paragraph' => ["<w:p>$open$break$close</w:p>", $own, '', $own . $own],
        'one run' => [
            '<w:p><w:r><w:t>${a}</w:t><w:br w:type="page"/><w:t>${/a}</w:t></w:r></w:p>', $own, '', $own . $own,
        ],
        'column break' => [
            "<w:p>$open$column$close</w:p>", "<w:p>$column</w:p>", '', "<w:p>$column</w:p><w:p>$column</w:p>",
        ],
        'after the opening marker' => [
            "<w:p>$open$break</w:p>" . $in . paragraph('${/a}'), $own . $in, '', $own . $in . $own . $in,
        ],
        'before the closing marker' => [
            paragraph('${a}') . $in . "<w:p>$break$close</w:p>", $in . $own, '', $in . $own . $in . $own,
        ],
        'outside the block' => [
            "<w:p>$break$open</w:p>" . $in . "<w:p>$close$break</w:p>",
            $own . $in . $own,
            $own . $own,
            $own . $in . $in . $own,
        ],
        'text past the break' => [
            "<w:p>$open$break$text$break$close</w:p>",
            "<w:p>$break$text$break</w:p>",
            '',
            "<w:p>$break$text$break</w:p><w:p>$break$text$break</w:p>",
        ],
    ];
});

it('handles nested blocks that share a paragraph with breaks', function (): void {
    $break = '<w:br w:type="page"/>';
    $body = '<w:p><w:r><w:t>${a}</w:t>' . $break . '<w:t>${b}</w:t>' . $break . '<w:t>${/b}</w:t>' . $break
        . '<w:t>${/a}</w:t></w:r></w:p>';
    $own = "<w:p><w:r>$break</w:r></w:p>";

    expect(editBody($body, static fn (Template $document) => $document
        ->cloneBlock('a', 2, indexed: true)
        ->keepBlock('b#1')
        ->removeBlock('b#2')))->toBe(str_repeat($own, 5));
});

it('does not fill an opening marker next to a break', function (): void {
    $body = '<w:p><w:r><w:t>${a}</w:t><w:br w:type="page"/><w:t>${b} ${a}</w:t></w:r></w:p>' . paragraph('${/a}');
    $xml = editBody($body, static fn (Template $document) => $document->setMultipleText(['a' => 'X', 'b' => 'Y']));

    expect(strip_tags($xml))->toBe('${a}Y X${/a}');
});

it('ignores what cannot be a name', function (string $name): void {
    $body = paragraph('${a}') . paragraph('In') . paragraph('${/a}');

    expect(editBody($body, static fn (Template $document) => $document->removeBlock($name)))->toBe($body);
})->with(['', '/a', '${a}', 'a ']);

it('rejects a negative count', function (): void {
    expect(static fn () => Template::open(fixture('blocks.docx'))->cloneBlock('person', -1))
        ->toThrow(DocxProcessorException::class);
});

it('does not fill the opening marker of a block', function (): void {
    $block = paragraph('${a}') . paragraph('In') . paragraph('${/a}');

    expect(fillBody($block . paragraph('${a}'), 'X'))
        ->toBe($block . '<w:p><w:r><w:t xml:space="preserve">X</w:t></w:r></w:p>');
});

it('keeps a paragraph between tables that would touch', function (): void {
    $body = TABLE . paragraph('${a}') . TABLE . paragraph('${/a}') . TABLE . '<w:p/>';

    expect(editBody($body, static fn (Template $document) => $document->cloneBlock('a', 2)))
        ->toBe(str_repeat(TABLE . '<w:p/>', 4))
        ->and(editBody($body, static fn (Template $document) => $document->removeBlock('a')))
        ->toBe(TABLE . '<w:p/>' . TABLE . '<w:p/>');
});

it('keeps a paragraph at the end of a cell', function (string $content, string $expected): void {
    $cell = static fn (string $inside): string => str_replace('<w:p/>', $inside, TABLE) . '<w:p/>';
    $body = $cell(paragraph('${a}') . $content . paragraph('${/a}'));

    expect(editBody($body, static fn (Template $document) => $document->keepBlock('a')))->toBe($cell($expected));
})->with([
    'empty' => ['', '<w:p/>'],
    'table' => [TABLE, TABLE . '<w:p/>'],
    'paragraph' => [paragraph('In'), paragraph('In')],
]);

it('keeps the section break of a marker', function (): void {
    $break = '<w:pPr><w:sectPr><w:type w:val="nextPage"/></w:sectPr></w:pPr>';
    $body = paragraph('${a}') . paragraph('In')
        . str_replace('<w:p>', '<w:p>' . $break, paragraph('${/a}')) . paragraph('End');

    expect(editBody($body, static fn (Template $document) => $document->removeBlock('a')))
        ->toBe('<w:p>' . $break . '</w:p>' . paragraph('End'));
});

it('keeps bookmarks and comments in the first clone only', function (): void {
    $marked = '<w:p><w:bookmarkStart w:id="1" w:name="B"/><w:commentRangeStart w:id="2"/><w:r><w:t>In</w:t></w:r>'
        . '<w:bookmarkEnd w:id="1"/><w:commentRangeEnd w:id="2"/><w:r><w:commentReference w:id="2"/></w:r></w:p>';

    $body = editBody(
        paragraph('${a}') . $marked . paragraph('${/a}'),
        static fn (Template $document) => $document->cloneBlock('a', 2),
    );

    expect($body)->toBe($marked . '<w:p><w:r><w:t>In</w:t></w:r><w:r/></w:p>');
});

it('removes a bookmark that loses one of its halves', function (): void {
    $body = '<w:p><w:bookmarkStart w:id="1" w:name="B"/><w:bookmarkStart w:id="2" w:name="C"/></w:p>'
        . paragraph('${a}') . '<w:p><w:bookmarkEnd w:id="1"/></w:p>' . paragraph('${/a}')
        . '<w:p><w:bookmarkEnd w:id="2"/></w:p>';

    expect(editBody($body, static fn (Template $document) => $document->removeBlock('a')))
        ->toBe('<w:p><w:bookmarkStart w:id="2" w:name="C"/></w:p><w:p><w:bookmarkEnd w:id="2"/></w:p>');
});

it('gives the clones their own ids', function (): void {
    $drawing = '<w:sdt><w:sdtPr><w:id w:val="7"/></w:sdtPr><w:sdtContent>'
        . '<w:p xmlns:w14="http://schemas.microsoft.com/office/word/2010/wordml" w14:paraId="0A" w14:textId="0B">'
        . '<w:r><w:drawing>'
        . '<wp:inline xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing">'
        . '<wp:extent cx="1" cy="1"/><wp:docPr id="5" name="Picture"/>'
        . '<a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><a:graphicData uri="urn:test"/>'
        . '</a:graphic></wp:inline></w:drawing></w:r></w:p></w:sdtContent></w:sdt>';

    $body = editBody(
        paragraph('${a}') . $drawing . paragraph('${/a}'),
        static fn (Template $document) => $document->cloneBlock('a', 3),
    );

    preg_match_all('/docPr id="(\d+)"/', $body, $ids);

    expect($ids[1])->toBe(['5', '6', '7'])
        ->and(substr_count($body, '<w:id '))->toBe(1)
        ->and(substr_count($body, 'w14:paraId='))->toBe(1)
        ->and(substr_count($body, 'w14:textId='))->toBe(1);
});
