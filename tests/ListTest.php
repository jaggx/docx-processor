<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\BulletList;
use Jaggx\DocxProcessor\Exception\InvalidTemplate;
use Jaggx\DocxProcessor\NumberedList;
use Jaggx\DocxProcessor\RichText;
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

it('gives the items and their bullets the formatting of the placeholder', function (): void {
    $body = '<w:p><w:pPr><w:rPr><w:i/></w:rPr></w:pPr><w:r><w:rPr><w:color w:val="C00000"/><w:sz w:val="30"/>'
        . '<w:rPrChange w:id="1" w:author="A"><w:rPr/></w:rPrChange></w:rPr><w:t>${a}</w:t></w:r></w:p>';
    $format = '<w:rPr><w:color w:val="C00000"/><w:sz w:val="30"/></w:rPr>';

    expect(editBody($body, bullets(['1'])))
        ->toStartWith('<w:p><w:pPr>' . BULLETS . $format . '</w:pPr><w:r>');
});

it('accepts rich text, line breaks, tabs, markup and empty items', function (): void {
    $list = BulletList::create()
        ->addItem(RichText::create()->add('X', color: 'FF0000')->add('<b>'))
        ->addItem("1\n2\t3")
        ->addItem('');
    $item = '<w:p><w:pPr>' . BULLETS . '</w:pPr>';

    expect(editBody(paragraph('${a}'), static fn (Template $document) => $document->insertList('a', $list)))->toBe(
        $item . RED_RUN . '<w:r><w:t xml:space="preserve">&lt;b&gt;</w:t></w:r></w:p>'
        . $item . '<w:r><w:t xml:space="preserve">1</w:t><w:br/><w:t xml:space="preserve">2</w:t><w:tab/>'
        . '<w:t xml:space="preserve">3</w:t></w:r></w:p>'
        . $item . '</w:p>'
    );
});

it('replaces the bullet and indent of the paragraph', function (): void {
    $body = '<w:p><w:pPr><w:widowControl/><w:numPr><w:ilvl w:val="2"/><w:numId w:val="9"/></w:numPr>'
        . '<w:spacing w:after="0"/><w:ind w:left="99"/></w:pPr><w:r><w:t>${a}</w:t></w:r></w:p>';

    expect(editBody($body, bullets(['1'])))
        ->toStartWith('<w:p><w:pPr><w:widowControl/>' . BULLETS . '<w:spacing w:after="0"/></w:pPr>');
});

it('keeps a page break on the first paragraph and a section break on the last', function (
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

it('restarts every numbered list and shares one bullet list', function (): void {
    $template = docxWithBody(paragraph('${n}') . paragraph('${n}') . paragraph('${b}') . paragraph('${b}'));
    $document = Template::open($template)
        ->insertList('n', NumberedList::create()->addItem('1'))
        ->insertBulletList('b', ['2'])
        ->insertNumberedList('unknown', ['3']);
    $output = save($document, $template);
    [$formats, $xml] = listFormats($output);
    preg_match_all('~<w:numId w:val="(\d+)"/>~', readPart($output), $used);

    expect($formats)->toBe(['1' => 'decimal', '2' => 'decimal', '3' => 'bullet'])
        ->and($used[1])->toBe(['1', '2', '3', '3'])
        ->and(substr_count($xml, '<w:startOverride w:val="1"/>'))->toBe(2);
});

it('adds a numbering part to a template without one', function (string $fixture, string $name): void {
    $document = Template::open(fixture($fixture))->insertBulletList($name, ['1']);
    $output = save($document, fixture($fixture));
    $relationships = readPart($output, 'word/_rels/document.xml.rels');
    preg_match_all('~ Id="(\w+)"~', $relationships, $ids);

    expect(listFormats($output)[0])->toBe(['1' => 'bullet'])
        ->and(readPart($output, '[Content_Types].xml'))->toContain(
            '<Override PartName="/word/numbering.xml" ContentType="application/vnd.openxmlformats-officedocument'
            . '.wordprocessingml.numbering+xml"/>',
        )
        ->and($relationships)->toContain('relationships/numbering" Target="numbering.xml"/>')
        ->and($ids[1])->toBe(array_unique($ids[1]));
})->with([
    'without relationships' => ['minimal.docx', 'text'],
    'with relationships' => ['text.docx', 'customer'],
]);

it('adds to the numbering part of the template', function (): void {
    $template = fixture('lists-and-tables.docx');
    $document = Template::open($template)->insertBulletList('inline', ['1'])->insertNumberedList('cell_list', ['2']);
    $output = save($document, $template);
    [$before] = listFormats($template);
    [$after] = listFormats($output);

    expect(array_slice($after, 0, count($before), true))->toBe($before)
        ->and(array_slice(array_values($after), count($before)))->toBe(['bullet', 'decimal'])
        ->and(readPart($output, '[Content_Types].xml'))->toBe(readPart($template, '[Content_Types].xml'));
});

it('finds the numbering part through its relationship', function (string $target, string $part): void {
    $relationship = '<Relationship Id="rId1" Target="' . $target . '" '
        . 'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/numbering"/>';
    $template = docxWithParts([
        'word/_rels/document.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/'
            . 'relationships">' . $relationship . '</Relationships>',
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

it('replaces a numbering part that is registered but missing', function (): void {
    $types = str_replace(
        '</Types>',
        '<Override PartName="/word/Numbering.xml" ContentType="application/vnd.openxmlformats-officedocument'
            . '.wordprocessingml.numbering+xml"/></Types>',
        readPart(fixture('minimal.docx'), '[Content_Types].xml'),
    );
    $template = docxWithParts([
        '[Content_Types].xml' => $types,
        'word/_rels/document.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/'
            . 'relationships"><Relationship Id="rId1" Target="Numbering.xml" '
            . 'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/numbering"/></Relationships>',
    ]);

    $unchanged = save(Template::open($template), $template);
    expect(file_get_contents($unchanged))->toBe(file_get_contents($template));

    $output = save(Template::open($template)->insertBulletList('text', ['1']), $template);

    expect(listFormats($output)[0])->toBe(['1' => 'bullet'])
        ->and(substr_count(readPart($output, 'word/_rels/document.xml.rels'), 'relationships/numbering"'))->toBe(1)
        ->and(substr_count(strtolower(readPart($output, '[Content_Types].xml')), '"/word/numbering.xml"'))->toBe(1);
});

it('numbers new lists after the highest id in the template', function (): void {
    $list = '<w:num w:numId="%d"><w:abstractNumId w:val="0"/></w:num>';
    $template = docxWithParts([
        'word/_rels/document.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/'
            . 'relationships"><Relationship Id="rId1" Target="numbering.xml" '
            . 'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/numbering"/></Relationships>',
        'word/numbering.xml' => '<w:numbering xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:abstractNum w:abstractNumId="0"><w:lvl w:ilvl="0"><w:numFmt w:val="decimal"/></w:lvl></w:abstractNum>'
            . sprintf($list, 9) . sprintf($list, 4) . '<w:numIdMacAtCleanup w:val="1"/></w:numbering>',
    ]);
    $document = Template::open($template)
        ->insertNumberedList('text', ['${b}', '${c}'])
        ->insertBulletList('b', ['1'])
        ->insertNumberedList('c', ['2']);

    expect(array_keys(listFormats(save($document, $template))[0]))->toBe([9, 4, 10, 11, 12]);
});

it('rejects a broken numbering part', function (): void {
    $template = fixture('lists-and-tables.docx');
    $path = temporaryDirectory() . '/broken.docx';
    copy($template, $path);
    $zip = new ZipArchive();
    $zip->open($path);
    $zip->addFromString('word/numbering.xml', '<broken');
    $zip->close();

    Template::open($path);
})->throws(InvalidTemplate::class);

it('inserts in headers, footers and cells', function (): void {
    $document = Template::open(fixture('text.docx'))
        ->insertBulletList('header-text', ['1', '2'])
        ->insertNumberedList('in_cell', ['3', '4']);
    $output = save($document, fixture('text.docx'));

    expect(readPart($output, 'word/header1.xml'))->toContain('<w:numId w:val="1"/>')
        ->and(readPart($output))->toContain('<w:numId w:val="2"/>');
});

it('treats an empty list as empty text', function (): void {
    expect(editBody(paragraph('x${a}'), bullets([])))->toBe(fillBody(paragraph('x${a}'), ''));
});

it('changes nothing for unknown names and opening markers', function (): void {
    $body = paragraph('${a}') . paragraph('${b}') . paragraph('${/a}');

    expect(outline($body, bullets()))->toBe("\${a}\n\${b}\n\${/a}\n");

    $output = save(Template::open(fixture('text.docx'))->insertBulletList('no', ['1']), fixture('text.docx'));
    expect(file_get_contents($output))->toBe(file_get_contents(fixture('text.docx')));
});

it('does not fill names inside the items, but later calls do', function (): void {
    $edit = static fn (Template $document): Template => $document
        ->insertBulletList('a', ['${a}', '${b}'])
        ->setText('b', 'B');

    expect(outline(paragraph('${a}'), $edit))->toBe("[1] \${a}\n[1] B\n");
});

it('can save and continue', function (): void {
    $template = docxWithBody(paragraph('${a}') . paragraph('${b}'));
    $document = Template::open($template)->insertBulletList('a', ['1']);
    save($document, $template);
    $output = save($document->insertNumberedList('b', ['2']), $template);

    expect(listFormats($output)[0])->toBe(['1' => 'bullet', '2' => 'decimal']);
});
