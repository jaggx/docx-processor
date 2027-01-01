<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Content\Cell;
use Jaggx\DocxProcessor\Content\RichText;
use Jaggx\DocxProcessor\Exception\InvalidArgument;
use Jaggx\DocxProcessor\Template;

it('gives each piece its own run in the formatting of the placeholder', function (): void {
    $value = RichText::create()->add('Pay within ')->add('14 days', bold: true, color: 'C00000', size: 10.5)->add('.');
    $body = '<w:p><w:r><w:rPr><w:i/></w:rPr><w:t>Note: ${a} Thanks</w:t></w:r></w:p>';

    expect(fillBody($body, $value))->toBe(
        '<w:p><w:r><w:rPr><w:i/></w:rPr><w:t xml:space="preserve">Note: </w:t></w:r>'
        . '<w:r><w:rPr><w:i/></w:rPr><w:t xml:space="preserve">Pay within </w:t></w:r>'
        . '<w:r><w:rPr><w:b/><w:bCs/><w:i/><w:color w:val="C00000"/><w:sz w:val="21"/><w:szCs w:val="21"/></w:rPr>'
        . '<w:t xml:space="preserve">14 days</w:t></w:r>'
        . '<w:r><w:rPr><w:i/></w:rPr><w:t xml:space="preserve">.</w:t></w:r>'
        . '<w:r><w:rPr><w:i/></w:rPr><w:t xml:space="preserve"> Thanks</w:t></w:r></w:p>'
    );
});

it('turns formatting on', function (RichText $value, string $expected): void {
    expect(formatRun('', $value))->toBe($expected);
})->with([
    'bold' => [RichText::create()->add('X', bold: true), '<w:b/><w:bCs/>'],
    'italic' => [RichText::create()->add('X', italic: true), '<w:i/><w:iCs/>'],
    'underline' => [RichText::create()->add('X', underline: true), '<w:u w:val="single"/>'],
    'colour with #' => [RichText::create()->add('X', color: '#c00000'), '<w:color w:val="C00000"/>'],
    'size' => [RichText::create()->add('X', size: 12), '<w:sz w:val="24"/><w:szCs w:val="24"/>'],
]);

it('replaces the formatting of the placeholder and keeps the rest in order', function (): void {
    $properties = '<w:rStyle w:val="S"/><w:b/><w:bCs/><w:i/><w:iCs/><w:strike/>'
        . '<w:color w:val="4472C4" w:themeColor="accent1"/><w:kern w:val="2"/><w:sz w:val="40"/><w:szCs w:val="40"/>'
        . '<w:highlight w:val="yellow"/><w:u w:val="double"/><w:lang w:val="en-GB"/>';
    $value = RichText::create()
        ->add('X', bold: false, italic: false, underline: false, color: '00FF00', size: 8);

    expect(formatRun($properties, $value))->toBe(
        '<w:rStyle w:val="S"/><w:b w:val="0"/><w:bCs w:val="0"/><w:i w:val="0"/><w:iCs w:val="0"/><w:strike/>'
        . '<w:color w:val="00FF00"/><w:kern w:val="2"/><w:sz w:val="16"/><w:szCs w:val="16"/>'
        . '<w:highlight w:val="yellow"/><w:u w:val="none"/><w:lang w:val="en-GB"/>'
    );
});

it('leaves tracked formatting changes alone', function (): void {
    $change = '<w:rPrChange w:id="1" w:author="A"><w:rPr><w:b/></w:rPr></w:rPrChange>';
    $body = '<w:p><w:r><w:rPr>' . $change . '</w:rPr><w:t>${a}</w:t></w:r></w:p>';

    expect(fillBody($body, RichText::create()->add('X', underline: true)))
        ->toContain('<w:rPr><w:u w:val="single"/>' . $change . '</w:rPr>');
});

it('formats a run without properties', function (): void {
    expect(fillBody(paragraph('${a}'), RichText::create()->add('X', color: 'FF0000')))
        ->toBe('<w:p>' . RED_RUN . '</w:p>');
});

it('fills every occurrence, also when they share runs', function (): void {
    $body = '<w:p><w:r><w:t>${a</w:t></w:r><w:r><w:t>}-${</w:t></w:r><w:r><w:t>a}${a}</w:t></w:r></w:p>';

    expect(fillBody($body, RichText::create()->add('X', color: 'FF0000')))->toBe(
        '<w:p>' . RED_RUN . '<w:r><w:t xml:space="preserve">-</w:t></w:r>' . RED_RUN . RED_RUN . '</w:p>'
    );
});

it('keeps the content around the placeholder in its run in place', function (): void {
    $body = '<w:p><w:r><w:t>1</w:t><w:tab/><w:t>2${a}3</w:t><w:br/><w:t>4</w:t></w:r></w:p>';

    expect(fillBody($body, RichText::create()->add('X', color: 'FF0000')))->toBe(
        '<w:p><w:r><w:t>1</w:t><w:tab/><w:t xml:space="preserve">2</w:t></w:r>' . RED_RUN
        . '<w:r><w:t xml:space="preserve">3</w:t><w:br/><w:t>4</w:t></w:r></w:p>'
    );
});

it('writes line breaks and tabs, and cleans the text', function (): void {
    expect(fillBody(paragraph('${a}'), RichText::create()->add("\r\n<1>\t\u{0}2", italic: true)))->toBe(
        '<w:p><w:r><w:rPr><w:i/><w:iCs/></w:rPr><w:br/><w:t xml:space="preserve">&lt;1&gt;</w:t><w:tab/>'
        . '<w:t xml:space="preserve">2</w:t></w:r></w:p>'
    );
});

it('acts like an empty string when it has no text', function (RichText $value): void {
    $body = '<w:p><w:r><w:t>[${a}]</w:t></w:r></w:p>';

    expect(fillBody($body, $value))->toBe(fillBody($body, ''))
        ->and(fillBody(paragraph('${a}'), $value))->toBe(fillBody(paragraph('${a}'), ''));
})->with([
    'no pieces' => [RichText::create()],
    'empty piece' => [RichText::create()->add('', bold: true)],
]);

it('does not scan its own output, but later calls can fill it', function (): void {
    $xml = editBody(paragraph('${a}'), static fn (Template $document): Template => $document
        ->setText('a', RichText::create()->add('${a} ')->add('${b}', color: 'FF0000'))
        ->setText('b', 'X'));

    expect($xml)->toBe('<w:p><w:r><w:t xml:space="preserve">${a} </w:t></w:r>' . RED_RUN . '</w:p>');
});

it('fills headers, links, content controls and tracked insertions', function (string $fixture, string $name): void {
    $output = fill(fixture($fixture), [$name => RichText::create()->add('Fil', bold: true)->add('led')]);
    $xml = readPart($output, $name === 'header-text' ? 'word/header1.xml' : 'word/document.xml');

    expect(strip_tags($xml))->toContain('Filled')
        ->and($xml)->not()->toContain('${' . $name . '}');
})->with([
    ['text.docx', 'header-text'],
    ['word-markup.docx', 'link'],
    ['word-markup.docx', 'in_control'],
    ['word-markup.docx', 'inserted'],
]);

it('works when the document uses another prefix or none', function (string $prefix, string $declaration): void {
    $tag = $prefix === '' ? '' : $prefix . ':';
    $xml = "<{$tag}document {$declaration}><{$tag}body><{$tag}p><{$tag}r><{$tag}t>\${a}</{$tag}t></{$tag}r></{$tag}p>"
        . "</{$tag}body></{$tag}document>";
    $output = fill(docxWithParts(['word/document.xml' => $xml]), ['a' => RichText::create()->add('X', size: 12)]);
    $size = new Dom\XPath(Dom\XMLDocument::createFromString(readPart($output)));
    $size->registerNamespace('q', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

    expect($size->evaluate('string(//q:sz/@q:val)'))->toBe('24');
})->with([
    'other prefix' => ['x', 'xmlns:x="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'],
    'no prefix' => ['', 'xmlns="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'],
]);

it('rejects a colour that is not six hex digits', function (string $color): void {
    RichText::create()->add('X', color: $color);
})->with(['red', '#FFF', '', '##C00000', "C00000\n", 'GGGGGG'])->throws(InvalidArgument::class);

it('rejects a size that Word does not have', function (int|float $size): void {
    RichText::create()->add('X', size: $size);
})->with([0, -1, 0.5, 10.25, 1638.5, NAN, INF])->throws(InvalidArgument::class);

it('accepts the smallest and largest size', function (int $size): void {
    expect(formatRun('', RichText::create()->add('X', size: $size)))->toContain('<w:sz w:val="' . $size * 2 . '"/>');
})->with([1, 1638]);

it('adds line and page breaks in the paragraph', function (): void {
    $value = RichText::create()->add('1')->addLineBreak()->add('2')->addPageBreak()->add('3');
    $text = static fn (string $text): string => '<w:r><w:t xml:space="preserve">' . $text . '</w:t></w:r>';

    expect(fillBody(paragraph('x ${a} y'), $value))->toBe(
        '<w:p>' . $text('x ') . $text('1') . '<w:r><w:br/></w:r>' . $text('2')
        . '<w:r><w:br w:type="page"/></w:r>' . $text('3') . $text(' y') . '</w:p>'
    );
});

it('fills a placeholder with only a page break', function (): void {
    expect(fillBody(paragraph('${a}'), RichText::create()->addPageBreak()))
        ->toBe('<w:p><w:r><w:br w:type="page"/></w:r></w:p>');
});

it('does not read a form feed in the text as a page break', function (): void {
    expect(fillBody(paragraph('${a}'), "1\f2"))->toBe(fillBody(paragraph('${a}'), '12'));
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

it('starts a new list item or cell paragraph at a paragraph break', function (): void {
    $value = RichText::create()->add('1')->addParagraphBreak()->add('2')->addLineBreak()->add('3');

    expect(outline(paragraph('${a}'), bullets([$value, '4'])))->toBe("[1] 1\n[1] 2|3\n[1] 4\n")
        ->and(insertTable([[$value]]))->toBe(insertTable([[Cell::create([
            '1',
            RichText::create()->add('2')->addLineBreak()->add('3'),
        ])]]));
});
