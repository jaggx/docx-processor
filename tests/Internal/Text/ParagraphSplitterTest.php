<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Content\RichText;
use Jaggx\DocxProcessor\Template;

it('splits the paragraph around the list', function (): void {
    $body = '<w:p><w:pPr><w:pStyle w:val="S"/><w:jc w:val="both"/></w:pPr>'
        . '<w:r><w:t>Items: ${a} as agreed.</w:t></w:r></w:p>';
    $text = '<w:p><w:pPr><w:pStyle w:val="S"/><w:jc w:val="both"/></w:pPr><w:r><w:t xml:space="preserve">';
    $item = '<w:p><w:pPr><w:pStyle w:val="S"/>' . BULLETS . '<w:jc w:val="both"/></w:pPr>'
        . '<w:r><w:t xml:space="preserve">';
    $end = '</w:t></w:r></w:p>';

    expect(editBody($body, bullets()))
        ->toBe($text . 'Items:' . $end . $item . '1' . $end . $item . '2' . $end . $text . 'as agreed.' . $end);
});

it('leaves no paragraph for a side without content', function (string $text, string $expected): void {
    expect(outline(paragraph($text), bullets()))->toBe($expected);
})->with([
    'alone' => ['${a}', "[1] 1\n[1] 2\n"],
    'spaces' => ['  ${a} ', "[1] 1\n[1] 2\n"],
    'text before' => ['x ${a}', "x\n[1] 1\n[1] 2\n"],
    'text after' => ['${a} x', "[1] 1\n[1] 2\nx\n"],
    'line breaks' => ['x</w:t><w:br/><w:t>${a} </w:t><w:br/><w:t> y', "x\n[1] 1\n[1] 2\ny\n"],
    'two line breaks' => ['x</w:t><w:br/><w:br/><w:t>${a}', "x|\n[1] 1\n[1] 2\n"],
    'twice' => ['${a} ${a}', "[1] 1\n[1] 2\n[1] 1\n[1] 2\n"],
    'twice with text' => ['x ${a} and ${a} y', "x\n[1] 1\n[1] 2\nand\n[1] 1\n[1] 2\ny\n"],
    'across runs' => ['x $</w:t></w:r><w:r><w:t>{a</w:t></w:r><w:r><w:t>} y', "x\n[1] 1\n[1] 2\ny\n"],
]);

it('keeps page breaks and other content next to the placeholder', function (): void {
    $body = '<w:p><w:r><w:t>x</w:t><w:tab/><w:t>${a}</w:t><w:br w:type="page"/><w:t>y</w:t></w:r></w:p>';

    expect(editBody($body, bullets(['1'])))
        ->toContain('<w:t>x</w:t><w:tab/></w:r></w:p>', '<w:p><w:r><w:br w:type="page"/><w:t>y</w:t></w:r></w:p>');
});

it('leaves the text of a text box next to the placeholder alone', function (): void {
    $box = '<w:pict><v:shape xmlns:v="urn:schemas-microsoft-com:vml"><v:textbox><w:txbxContent>'
        . paragraph('box ') . '</w:txbxContent></v:textbox></v:shape></w:pict>';
    $xml = editBody('<w:p><w:r>' . $box . '<w:t>${a}</w:t></w:r></w:p>', bullets(['1']));

    expect($xml)->toContain($box);
});

it('leaves tracked deletions next to the placeholder alone', function (): void {
    $moved = '<w:moveFrom w:id="1" w:author="A"><w:r><w:t>old </w:t></w:r></w:moveFrom>';
    $body = '<w:p><w:r><w:t>x </w:t></w:r>' . $moved . '<w:r><w:t>${a}</w:t></w:r></w:p>';

    expect(editBody($body, bullets(['1'])))
        ->toStartWith('<w:p><w:r><w:t xml:space="preserve">x</w:t></w:r>' . $moved . '</w:p>');
});

it('keeps a page break before a list and a section break after it', function (
    string $text,
    string $expected,
): void {
    $body = '<w:p><w:pPr><w:pStyle w:val="S"/><w:pageBreakBefore/><w:sectPr/></w:pPr><w:r><w:t>' . $text
        . '</w:t></w:r></w:p>' . paragraph('end');
    $xml = editBody($body, bullets());
    $xml = str_replace(['<w:pageBreakBefore/>', '<w:sectPr/>'], ['(page)', '(section)'], $xml);

    expect(strip_tags(str_replace('</w:p>', "\n", $xml)))->toBe($expected);
})->with([
    'list only' => ['${a}', "(page)1\n(section)2\nend\n"],
    'text around' => ['x${a}y', "(page)x\n1\n2\n(section)y\nend\n"],
]);

it('splits links and content controls around the placeholder', function (): void {
    $run = '<w:r><w:t>x ${a} y</w:t></w:r>';
    $body = '<w:p><w:hyperlink w:anchor="t">' . $run . '</w:hyperlink></w:p>'
        . '<w:p><w:sdt><w:sdtPr><w:alias w:val="N"/><w:id w:val="5"/></w:sdtPr><w:sdtContent>' . $run
        . '</w:sdtContent></w:sdt></w:p>';
    $xml = editBody($body, bullets(['1']));
    $text = static fn (string $text): string => '<w:r><w:t xml:space="preserve">' . $text . '</w:t></w:r>';
    $item = '<w:p><w:pPr>' . BULLETS . '</w:pPr>' . $text('1') . '</w:p>';

    expect($xml)->toBe(
        '<w:p><w:hyperlink w:anchor="t">' . $text('x') . '</w:hyperlink></w:p>' . $item
        . '<w:p><w:hyperlink w:anchor="t">' . $text('y') . '</w:hyperlink></w:p>'
        . '<w:p><w:sdt><w:sdtPr><w:alias w:val="N"/><w:id w:val="5"/></w:sdtPr><w:sdtContent>' . $text('x')
        . '</w:sdtContent></w:sdt></w:p>' . $item
        . '<w:p><w:sdt><w:sdtPr><w:alias w:val="N"/></w:sdtPr><w:sdtContent>' . $text('y')
        . '</w:sdtContent></w:sdt></w:p>'
    );
});

it('removes a link that held nothing but the placeholder', function (): void {
    $body = '<w:p><w:hyperlink w:anchor="t"><w:r><w:t>${a}</w:t></w:r></w:hyperlink><w:r><w:t>x</w:t></w:r></w:p>';

    expect(editBody($body, bullets()))->not->toContain('hyperlink')
        ->and(outline($body, bullets()))->toBe("[1] 1\n[1] 2\nx\n");
});

it('keeps bookmarks and comments around the placeholder whole', function (): void {
    $body = '<w:p><w:bookmarkStart w:id="1" w:name="n"/><w:commentRangeStart w:id="2"/><w:r><w:t>${a}</w:t></w:r>'
        . '<w:commentRangeEnd w:id="2"/><w:r><w:commentReference w:id="2"/></w:r><w:bookmarkEnd w:id="1"/></w:p>';
    $item = '<w:p><w:pPr>' . BULLETS . '</w:pPr>';

    expect(editBody($body, bullets()))->toBe(
        $item . '<w:bookmarkStart w:id="1" w:name="n"/><w:commentRangeStart w:id="2"/>'
        . '<w:r><w:t xml:space="preserve">1</w:t></w:r></w:p>'
        . $item . '<w:r><w:t xml:space="preserve">2</w:t></w:r><w:commentRangeEnd w:id="2"/>'
        . '<w:r><w:commentReference w:id="2"/></w:r><w:bookmarkEnd w:id="1"/></w:p>'
    );
});

it('starts a new paragraph with the same formatting', function (): void {
    $properties = '<w:pPr><w:pStyle w:val="S"/>' . BULLETS . '<w:jc w:val="both"/></w:pPr>';
    $body = '<w:p>' . $properties . '<w:r><w:rPr><w:i/></w:rPr><w:t>Dear ${a}, bye</w:t></w:r></w:p>';
    $run = static fn (string $text): string
        => '<w:r><w:rPr><w:i/></w:rPr><w:t xml:space="preserve">' . $text . '</w:t></w:r>';

    expect(fillBody($body, RichText::create()->add('A')->addParagraphBreak()->add('B')))->toBe(
        '<w:p>' . $properties . $run('Dear ') . $run('A') . '</w:p>'
        . '<w:p>' . $properties . $run('B') . $run(', bye') . '</w:p>'
    );
});

it('keeps empty paragraphs and spaces around paragraph breaks', function (string $text, string $expected): void {
    $value = RichText::create()->addParagraphBreak()->add('X')->addParagraphBreak()->addParagraphBreak();

    expect(outline(paragraph($text), static fn (Template $document): Template => $document->setText('a', $value)))
        ->toBe($expected);
})->with([
    'alone' => ['${a}', "\nX\n\n\n"],
    'with text' => ['x ${a} y', "x \nX\n\n y\n"],
    'twice' => ['${a}-${a}', "\nX\n\n-\nX\n\n\n"],
    'across runs' => ['x$</w:t></w:r><w:r><w:t>{a</w:t></w:r><w:r><w:t>}y', "x\nX\n\ny\n"],
]);

it('fills other placeholders in a paragraph that it splits', function (): void {
    $body = paragraph('${b} ${a} ${b}');
    $value = RichText::create()->add('1')->addParagraphBreak()->add('2');
    $edit = static fn (Template $document): Template => $document->setMultipleText(['a' => $value, 'b' => 'X']);

    expect(outline($body, $edit))->toBe("X 1\n2 X\n");
});

it('keeps a page break on the first paragraph and a section break on the last', function (): void {
    $body = '<w:p><w:pPr><w:pageBreakBefore/><w:jc w:val="both"/><w:sectPr/></w:pPr>'
        . '<w:r><w:t>${a}</w:t></w:r></w:p>';
    $value = RichText::create()->add('X', color: 'FF0000')->addParagraphBreak()->add('X', color: 'FF0000');

    expect(fillBody($body, $value))->toBe(
        '<w:p><w:pPr><w:pageBreakBefore/><w:jc w:val="both"/></w:pPr>' . RED_RUN . '</w:p>'
        . '<w:p><w:pPr><w:jc w:val="both"/><w:sectPr/></w:pPr>' . RED_RUN . '</w:p>'
    );
});

it('splits a link at a paragraph break', function (): void {
    $body = '<w:p><w:hyperlink w:anchor="b"><w:r><w:t>x${a}y</w:t></w:r></w:hyperlink></w:p>';
    $link = static fn (string $text): string => '<w:p><w:hyperlink w:anchor="b"><w:r><w:t xml:space="preserve">'
        . $text . '</w:t></w:r></w:hyperlink></w:p>';

    expect(fillBody($body, RichText::create()->addParagraphBreak()))->toBe($link('x') . $link('y'));
});

it('splits the paragraph and keeps an empty one only where Word needs it', function (
    string $body,
    string $expected,
): void {
    expect(tableOutline(insertTable([['1', '2']], $body)))->toBe($expected);
})->with([
    'alone' => [paragraph('${a}'), "1|2\n\n"],
    'text around' => [paragraph('x ${a} y'), "x\n1|2\ny\n"],
    'paragraphs around' => [paragraph('x') . paragraph('${a}') . paragraph('y'), "x\n1|2\ny\n"],
    'twice' => [paragraph('${a} ${a}') . paragraph('y'), "1|2\n\n1|2\ny\n"],
    'twice in two paragraphs' => [paragraph('${a}') . paragraph('${a}') . paragraph('y'), "1|2\n\n1|2\ny\n"],
    'after a table' => [TABLE . paragraph('${a}') . paragraph('y'), "\n\n1|2\ny\n"],
    'before a table' => [paragraph('${a}') . TABLE . paragraph('y'), "1|2\n\n\ny\n"],
    'in a cell' => [str_replace('<w:p/>', paragraph('${a}'), TABLE) . paragraph('y'), "1|2\n\ny\n"],
]);

it('keeps page breaks, section breaks and bookmarks', function (): void {
    $body = '<w:p><w:pPr><w:pageBreakBefore/><w:sectPr/></w:pPr><w:bookmarkStart w:id="1" w:name="n"/>'
        . '<w:r><w:t>${a}</w:t></w:r><w:bookmarkEnd w:id="1"/></w:p>' . paragraph('y');
    $xml = insertTable([['1', '2']], $body);

    expect($xml)->toContain('<w:p><w:pPr><w:pageBreakBefore/></w:pPr><w:bookmarkStart w:id="1" w:name="n"/><w:r>')
        ->toContain('</w:tbl><w:p><w:pPr><w:sectPr/></w:pPr><w:bookmarkEnd w:id="1"/></w:p>');
});

it('moves the end of a bookmark to the last cell', function (): void {
    $body = '<w:p><w:bookmarkStart w:id="1" w:name="n"/><w:r><w:t>${a}</w:t></w:r><w:bookmarkEnd w:id="1"/></w:p>'
        . paragraph('y');

    expect(insertTable([['1', '2']], $body))->toContain('2</w:t></w:r><w:bookmarkEnd w:id="1"/></w:p></w:tc>');
});

it('does not number the empty paragraph after a table', function (): void {
    $body = '<w:p><w:pPr>' . BULLETS . '</w:pPr><w:r><w:t>${a}</w:t></w:r></w:p>';

    expect(insertTable([['1']], $body))->not->toContain('numPr');
});
