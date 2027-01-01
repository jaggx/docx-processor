<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Content\Image;
use Jaggx\DocxProcessor\Format\Length;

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
