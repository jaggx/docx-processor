<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Content\Image;
use Jaggx\DocxProcessor\Content\RichText;
use Jaggx\DocxProcessor\Format\Length;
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

it('fits an image in both copies of a text box', function (
    string $box,
    array $size,
    int $width = 2000,
    int $height = 1000,
): void {
    expect(sizesInTextBoxes("<w:p>$box</w:p>", $width, $height))->toBe([$size, $size]);
})->with(function (): array {
    $image = paragraph('${a}');
    $cell = '<w:tbl><w:tblPr/><w:tblGrid/><w:tr><w:tc><w:tcPr><w:tcW w:w="50%" w:type="pct"/></w:tcPr>' . $image
        . '</w:tc></w:tr></w:tbl><w:p/>';

    return [
        'width' => [textBox($image), [3712, 928], 2000, 500],
        'height' => [textBox($image), [928, 1856], 500, 1000],
        'own padding' => [
            textBox($image, '<wps:bodyPr lIns="0" tIns="0" rIns="635000" bIns="0"/>', ' inset="0,0,50pt,0"'),
            [3000, 1500],
        ],
        'partly own padding' => [
            textBox($image, '<wps:bodyPr lIns="0"/>', ' inset="0"'),
            [3856, 964],
            2000,
            500,
        ],
        'height that follows the text' => [
            textBox(
                $image,
                '<wps:bodyPr><a:spAutoFit/></wps:bodyPr>',
                ' style="mso-fit-shape-to-text:t"',
            ),
            [3712, 7424],
            500,
            1000,
        ],
        'width that follows the text' => [
            textBox(
                $image,
                '<wps:bodyPr wrap="none"><a:spAutoFit/></wps:bodyPr>',
                ' style="mso-fit-shape-to-text:t"',
                'width:200pt;height:100pt;mso-wrap-style:none',
            ),
            [9638, 4819],
        ],
        'cell' => [textBox($cell), [1640, 820]],
    ];
});

it('uses the size of a text box in any unit', function (string $style, array $size): void {
    $box = oldTextBox(paragraph('${a}'), $style, ' inset="0,0,0,0"');

    expect(sizesInTextBoxes("<w:p><w:r>$box</w:r></w:p>"))->toBe([$size]);
})->with([
    'points' => ['position:absolute; width: 100pt;height:300pt', [2000, 1000]],
    'inches' => ['width:2in;height:300pt', [2880, 1440]],
    'centimetres' => ['width:2.54cm;height:300pt', [1440, 720]],
    'millimetres' => ['width:25.4mm;height:300pt', [1440, 720]],
    'pixels' => ['width:96px;height:300pt', [1440, 720]],
    'no unit' => ['width:96;height:300pt', [1440, 720]],
    'no size' => ['mso-width-percent:400', [9638, 4819]],
]);

it('fits an image in the text box and not in the cell around it', function (): void {
    $table = '<w:tbl><w:tblPr/><w:tblGrid/><w:tr><w:tc><w:tcPr><w:tcW w:w="1000" w:type="dxa"/></w:tcPr>'
        . '<w:p>' . textBox(paragraph('${a}')) . '</w:p></w:tc></w:tr></w:tbl><w:p/>';

    expect(sizesInTextBoxes($table, 2000, 500))->toBe([[3712, 928], [3712, 928]]);
});

it('scales a text box with the group that it is in', function (): void {
    $wpg = 'xmlns:wpg="http://schemas.microsoft.com/office/word/2010/wordprocessingGroup"';
    $group = "<wpg:wgp $wpg><wpg:cNvGrpSpPr/><wpg:grpSpPr><a:xfrm><a:off x=\"0\" y=\"0\"/>"
        . '<a:ext cx="1270000" cy="1270000"/><a:chOff x="0" y="0"/><a:chExt cx="2540000" cy="2540000"/></a:xfrm>'
        . '</wpg:grpSpPr>';
    $box = textBox(
        paragraph('${a}'),
        '<wps:bodyPr lIns="0" tIns="0" rIns="0" bIns="0"/>',
        ' inset="0,0,0,0"',
        'width:4000;height:2000',
    );
    $box = str_replace(
        ['<wps:wsp>', '</wps:wsp>', '<v:shape ', '</v:shape>'],
        [
            $group . '<wps:wsp>',
            '</wps:wsp></wpg:wgp>',
            '<v:group xmlns:v="urn:schemas-microsoft-com:vml" style="width:100pt;height:100pt" coordsize="4000,4000">'
                . '<v:shape ',
            '</v:shape></v:group>',
        ],
        $box,
    );

    expect(sizesInTextBoxes("<w:p>$box</w:p>"))->toBe([[2000, 1000], [2000, 1000]]);
});

it('uses the given size of an image in a text box', function (): void {
    $xml = imageBody(
        Image::fromString(png(), width: Length::inches(4)),
        '<w:p>' . textBox(paragraph('${a}')) . '</w:p>',
    );

    expect(imageSizes(contents($xml, 'txbxContent')[0] ?? ''))->toBe([[5760, 2880]]);
});

it('uses the section of the paragraph that a text box is anchored to', function (): void {
    $body = '<w:p><w:pPr>' . SECTION . '</w:sectPr></w:pPr><w:r>' . oldTextBox(paragraph('${a}')) . '</w:r></w:p>';

    expect(sizesInTextBoxes($body))->toBe([[5000, 2500]]);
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
