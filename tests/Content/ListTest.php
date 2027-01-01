<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Content\BulletList;
use Jaggx\DocxProcessor\Content\NumberedList;
use Jaggx\DocxProcessor\Content\RichText;
use Jaggx\DocxProcessor\Template;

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

it('inserts several lists at once', function (): void {
    $lists = [
        'c' => NumberedList::create()->addItem('3'),
        'b' => BulletList::create()->addItem('${a}'),
        'a' => NumberedList::create()->addItem('1')->addItem('2'),
        'empty' => BulletList::create(),
        'unknown' => BulletList::create()->addItem('4'),
    ];
    $body = paragraph('x ${a} y ${b}') . paragraph('${empty}') . paragraph('${c}') . paragraph('${d}');
    $edit = static fn (Template $document): Template => $document->insertMultipleLists($lists);

    expect(outline($body, $edit))->toBe("x\n[1] 1\n[1] 2\ny\n[2] \${a}\n\n[3] 3\n\${d}\n");
});
