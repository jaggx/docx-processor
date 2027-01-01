<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Content\Cell;
use Jaggx\DocxProcessor\Content\RichText;
use Jaggx\DocxProcessor\Content\Table;
use Jaggx\DocxProcessor\Exception\InvalidArgument;
use Jaggx\DocxProcessor\Format\Align;
use Jaggx\DocxProcessor\Format\Border;
use Jaggx\DocxProcessor\Format\Borders;
use Jaggx\DocxProcessor\Format\BorderStyle;
use Jaggx\DocxProcessor\Format\Length;
use Jaggx\DocxProcessor\Format\Padding;
use Jaggx\DocxProcessor\Format\Percentage;
use Jaggx\DocxProcessor\Format\VerticalAlign;
use Jaggx\DocxProcessor\Template;

const DEFAULT_BORDER = 'w:val="single" w:sz="4" w:space="0" w:color="auto"/>';

it('inserts a table that fills the width with equal columns', function (): void {
    $cell = static fn (string $text): string => '<w:tc><w:tcPr><w:tcW w:w="2500" w:type="pct"/></w:tcPr>'
        . '<w:p><w:r><w:t xml:space="preserve">' . $text . '</w:t></w:r></w:p></w:tc>';

    expect(insertTable([['1', '2'], ['3', '4']]))->toBe(
        '<w:tbl><w:tblPr><w:tblW w:w="5000" w:type="pct"/><w:tblBorders>'
        . '<w:top ' . DEFAULT_BORDER . '<w:left ' . DEFAULT_BORDER . '<w:bottom ' . DEFAULT_BORDER
        . '<w:right ' . DEFAULT_BORDER . '<w:insideH ' . DEFAULT_BORDER . '<w:insideV ' . DEFAULT_BORDER
        . '</w:tblBorders><w:tblLayout w:type="fixed"/><w:tblCellMar><w:left w:w="108" w:type="dxa"/>'
        . '<w:right w:w="108" w:type="dxa"/></w:tblCellMar><w:tblLook w:val="0400" w:firstRow="0" w:lastRow="0"'
        . ' w:firstColumn="0" w:lastColumn="0" w:noHBand="0" w:noVBand="1"/></w:tblPr>'
        . '<w:tblGrid><w:gridCol w:w="4500"/><w:gridCol w:w="4500"/></w:tblGrid>'
        . '<w:tr>' . $cell('1') . $cell('2') . '</w:tr><w:tr>' . $cell('3') . $cell('4') . '</w:tr></w:tbl><w:p/>'
    );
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

it('inherits the paragraph style and text formatting of the placeholder and nothing else', function (): void {
    $body = '<w:p><w:pPr><w:pStyle w:val="S"/><w:spacing w:after="0"/><w:ind w:left="99"/><w:jc w:val="center"/>'
        . '</w:pPr><w:r><w:rPr><w:sz w:val="30"/></w:rPr><w:t>${a}</w:t></w:r></w:p>';
    $table = [['1', RichText::create()->add('2', size: 9), Cell::create('3', align: Align::Right)]];
    $paragraph = static fn (string $align, string $size, string $text): string => '<w:p><w:pPr><w:pStyle w:val="S"/>'
        . $align . '<w:rPr><w:sz w:val="30"/></w:rPr></w:pPr><w:r><w:rPr>' . $size . '</w:rPr>'
        . '<w:t xml:space="preserve">' . $text . '</w:t></w:r></w:p>';

    expect(insertTable($table, $body))
        ->toContain($paragraph('', '<w:sz w:val="30"/>', '1'))
        ->toContain($paragraph('', '<w:sz w:val="18"/><w:szCs w:val="18"/>', '2'))
        ->toContain($paragraph('<w:jc w:val="right"/>', '<w:sz w:val="30"/>', '3'));
});

it('accepts several paragraphs, line breaks and markup in a cell', function (): void {
    $cell = Cell::create(["1\n2", RichText::create()->add('X', color: 'FF0000'), '<b>', '']);
    $text = '<w:t xml:space="preserve">';

    expect(insertTable([[$cell]]))->toContain(
        '<w:p><w:r>' . $text . '1</w:t><w:br/>' . $text . '2</w:t></w:r></w:p><w:p>' . RED_RUN . '</w:p>'
        . '<w:p><w:r>' . $text . '&lt;b&gt;</w:t></w:r></w:p><w:p/></w:tc>',
    )->and(insertTable([[Cell::create([])]]))->toContain('</w:tcPr><w:p/></w:tc>');
});

it('divides the width by the proportions of the columns', function (): void {
    $table = Table::create(columnWidths: [3, 1], width: Length::cm(10))
        ->addRow(['1', '2'])
        ->addRow([Cell::create('3', columnSpan: 2)]);
    $xml = insertTable($table);

    expect($xml)->toContain('<w:tblW w:w="5669" w:type="dxa"/>')
        ->toContain('<w:gridCol w:w="4252"/><w:gridCol w:w="1417"/>')
        ->and(contents($xml, 'tcPr'))->toBe([
            '<w:tcW w:w="4252" w:type="dxa"/>',
            '<w:tcW w:w="1417" w:type="dxa"/>',
            '<w:tcW w:w="5669" w:type="dxa"/><w:gridSpan w:val="2"/>',
        ]);
});

it('accepts a width in percent', function (): void {
    $xml = insertTable(Table::create(width: Percentage::create(50))->addRow(['1', '2', '3']));

    expect($xml)->toContain('<w:tblW w:w="2500" w:type="pct"/>', '<w:tcW w:w="1667" w:type="pct"/>');
});

it('converts lengths', function (Length $length, int $twips): void {
    expect(insertTable(Table::create(width: $length)->addRow(['1'])))->toContain("<w:tblW w:w=\"$twips\" ");
})->with([
    'cm' => [fn () => Length::cm(2.54), 1440],
    'mm' => [fn () => Length::mm(25.4), 1440],
    'inches' => [fn () => Length::inches(1), 1440],
    'points' => [fn () => Length::points(72), 1440],
]);

it('lays out spans', function (array $rows, string $expected): void {
    /** @var array<array<string|Cell>> $rows */
    expect(tableOutline(insertTable($rows, paragraph('${a}') . paragraph('y'))))->toBe($expected . "\ny\n");
})->with([
    'short rows' => [[['1'], ['2', '3', '4'], []], "1||\n2|3|4\n||"],
    'short row after a column span' => [
        fn () => [[Cell::create('1', columnSpan: 2)], ['2', '3', '4']],
        "(2)1|\n2|3|4",
    ],
    'row span at the start' => [
        fn () => [[Cell::create('1', rowSpan: 2), '2'], ['3'], ['4', '5']],
        "(restart)1|2\n(continue)|3\n4|5",
    ],
    'row span in the middle' => [
        fn () => [['1', Cell::create('2', rowSpan: 3), '3'], ['4', '5'], ['6']],
        "1|(restart)2|3\n4|(continue)|5\n6|(continue)|",
    ],
    'both spans' => [
        fn () => [[Cell::create('1', columnSpan: 2, rowSpan: 2), '2'], ['3']],
        "(2)(restart)1|2\n(2)(continue)|3",
    ],
    'neighbouring row spans' => [
        fn () => [[Cell::create('1', rowSpan: 2), Cell::create('2', rowSpan: 2)], [], ['3', '4']],
        "(restart)1|(restart)2\n(continue)|(continue)\n3|4",
    ],
    'span past the last row' => [
        fn () => [['1', '2'], [Cell::create('3', rowSpan: 9), '4']],
        "1|2\n3|4",
    ],
    'row span next to a wider row' => [
        fn () => [[Cell::create('1', rowSpan: 2)], ['2', '3']],
        "(restart)1||\n(continue)|2|3",
    ],
]);

it('sets the options of a cell on every cell it covers', function (): void {
    $cell = Cell::create(
        '1',
        rowSpan: 2,
        verticalAlign: VerticalAlign::Center,
        background: '#eeeeee',
        borders: Borders::all(Border::create(BorderStyle::Double, 1.5, 'ff0000')),
        padding: Padding::create(top: Length::points(1), left: Length::points(2)),
    );
    $border = ' w:val="double" w:sz="12" w:space="0" w:color="FF0000"/>';
    $format = static fn (string $merge): string => '<w:tcW w:w="5000" w:type="pct"/><w:vMerge w:val="' . $merge . '"/>'
        . '<w:tcBorders><w:top' . $border . '<w:left' . $border . '<w:bottom' . $border . '<w:right' . $border
        . '</w:tcBorders><w:shd w:val="clear" w:color="auto" w:fill="EEEEEE"/><w:tcMar><w:top w:w="20" w:type="dxa"/>'
        . '<w:left w:w="40" w:type="dxa"/></w:tcMar><w:vAlign w:val="center"/>';

    expect(contents(insertTable([[$cell], []]), 'tcPr'))->toBe([$format('restart'), $format('continue')]);
});

it('changes only the default borders and padding that are set', function (): void {
    $table = Table::create(
        align: Align::Center,
        borders: Borders::create(top: Border::create(BorderStyle::None), insideVertical: Border::create(width: 1)),
        padding: Padding::create(top: Length::points(1), left: Length::points(0)),
    )->addRow(['1']);
    $xml = insertTable($table);

    expect($xml)->toContain('</w:tblBorders><w:tblLayout w:type="fixed"/><w:tblCellMar><w:top w:w="20" w:type="dxa"/>'
        . '<w:left w:w="0" w:type="dxa"/><w:right w:w="108" w:type="dxa"/></w:tblCellMar>')
        ->toContain('<w:tblW w:w="5000" w:type="pct"/><w:jc w:val="center"/><w:tblBorders>')
        ->and(contents($xml, 'tblBorders'))->toBe([
            '<w:top w:val="nil"/><w:left ' . DEFAULT_BORDER . '<w:bottom ' . DEFAULT_BORDER . '<w:right '
            . DEFAULT_BORDER . '<w:insideH ' . DEFAULT_BORDER
            . '<w:insideV w:val="single" w:sz="8" w:space="0" w:color="auto"/>',
        ]);
});

it('can remove all borders', function (): void {
    $xml = insertTable(Table::create(borders: Borders::none())->addRow(['1']));

    expect(substr_count($xml, 'w:val="nil"'))->toBe(6);
});

it('repeats header rows at the top and keeps rows whole', function (): void {
    $table = Table::create()
        ->addRow(['1'], header: true)
        ->addRow(['2'], header: true, splittable: false)
        ->addRow(['3'], splittable: false)
        ->addRow(['4'], header: true);
    $xml = insertTable($table);

    expect(contents($xml, 'trPr'))->toBe(['<w:tblHeader/>', '<w:cantSplit/><w:tblHeader/>', '<w:cantSplit/>'])
        ->and($xml)->toContain('<w:tblLook w:val="0420" w:firstRow="1"');
});

it('sets the height of a row', function (): void {
    $table = Table::create()
        ->addRow(['1'], header: true, splittable: false, height: Length::points(20))
        ->addRow(['2'], height: Length::points(30), exactHeight: true)
        ->addRow(['3']);

    expect(contents(insertTable($table), 'trPr'))->toBe([
        '<w:cantSplit/><w:trHeight w:val="400" w:hRule="atLeast"/><w:tblHeader/>',
        '<w:trHeight w:val="600" w:hRule="exact"/>',
    ]);
});

it('rejects a row height that is not possible', function (?Length $height, bool $exactHeight): void {
    expect(static fn () => Table::create()->addRow(['1'], height: $height, exactHeight: $exactHeight))
        ->toThrow(InvalidArgument::class);
})->with([
    'zero' => [Length::cm(0), false],
    'exact without a height' => [null, true],
]);

it('finds a style by its name or ID', function (string $style, ?string $id): void {
    $template = docxWithStyles(
        '<w:style w:type="paragraph" w:styleId="P"><w:name w:val="Text"/></w:style>'
        . '<w:style w:type="table" w:styleId="T1"><w:name w:val="T2"/></w:style>'
        . '<w:style w:type="table" w:styleId="T2"><w:name w:val="Invoice Table"/></w:style>',
    );
    $table = Table::create(style: $style, padding: Padding::create(top: Length::points(1)))->addRow(['1']);
    $xml = readPart(save(Template::open($template)->insertTable('text', $table), $template));

    if ($id === null) {
        expect($xml)->toContain('<w:tblBorders>')->and($xml)->not->toContain('tblStyle');
    } else {
        expect($xml)->toContain('<w:tblPr><w:tblStyle w:val="' . $id . '"/><w:tblW ')
            ->toContain('<w:tblCellMar><w:top w:w="20" w:type="dxa"/></w:tblCellMar>')
            ->and($xml)->not->toContain('tblBorders');
    }
})->with([
    'name' => ['Invoice Table', 'T2'],
    'ID' => ['T1', 'T1'],
    'name before ID' => ['T2', 'T1'],
    'style of another type' => ['Text', null],
    'unknown' => ['No', null],
]);

it('uses the default look for a style in a template without styles', function (): void {
    expect(insertTable(Table::create(style: 'No')->addRow(['1'])))->toContain('<w:tblBorders>');
});

it('inserts tables in headers and cells', function (): void {
    $document = Template::open(fixture('text.docx'))
        ->insertTable('header-text', [['1']])
        ->insertTable('in_cell', [['2']]);
    $output = save($document, fixture('text.docx'));

    expect(readPart($output, 'word/header1.xml'))->toContain('<w:tbl>')
        ->and(readPart($output))->toMatch('~<w:tc>(?:(?!</w:tc>).)*<w:tbl>~s');
});

it('treats a table without cells as empty text', function (Table|array $table): void {
    /** @var Table|array<array<string>> $table */
    expect(insertTable($table, paragraph('x${a}')))->toBe(fillBody(paragraph('x${a}'), ''));
})->with([
    'no rows' => [[]],
    'empty row' => [[[]]],
    'column widths' => [fn () => Table::create(columnWidths: [1, 2])],
]);

it('changes nothing for unknown names and opening markers of a table', function (): void {
    $body = paragraph('${a}') . paragraph('${b}') . paragraph('${/a}');

    expect(insertTable([['1']], $body))->toBe($body);
});

it('fills names inside the cells with later calls only', function (): void {
    $xml = editBody(paragraph('${a}'), static fn (Template $document): Template => $document
        ->insertTable('a', [['${a}', '${b}']])
        ->setText('b', 'B'));

    expect(tableOutline($xml))->toBe("\${a}|B\n\n");
});

it('inserts several tables at once', function (): void {
    $body = paragraph('x ${a} y ${b} z ${a}') . paragraph('${1}') . paragraph('${empty}') . paragraph('${other}');
    $tables = [
        'b' => Table::create()->addRow(['${a}', '${empty}']),
        'a' => [['1', '2']],
        '1' => [['3', '4']],
        'empty' => [],
        'unknown' => [['5']],
    ];
    $xml = editBody($body, static fn (Template $document): Template => $document->insertMultipleTables($tables));

    expect(tableOutline($xml))
        ->toBe("x\n1|2\ny\n\${a}|\${empty}\nz\n1|2\n\n3|4\n\n\${other}\n");
});

it('leaves the opening markers of blocks alone when it inserts several tables', function (): void {
    $body = paragraph('${a}') . paragraph('${b}') . paragraph('${/a}');
    $tables = ['a' => [['1']], 'b' => [['2']]];
    $xml = editBody($body, static fn (Template $document): Template => $document->insertMultipleTables($tables));

    expect(tableOutline($xml))->toBe("\${a}\n2\n\${/a}\n");
});

it('inserts no table if one of them is not possible', function (): void {
    $document = Template::open(docxWithBody(paragraph('${empty} ${a} ${b}')));
    $tables = ['empty' => [], 'a' => [['1']], 'b' => Table::create(columnWidths: [1, 1])->addRow(['1'])
        ->addRow(['1', '2', '3'])];

    expect(static fn (): Template => $document->insertMultipleTables($tables))->toThrow(InvalidArgument::class)
        ->and($document->placeholders())->toBe(['empty', 'a', 'b']);
});

it('rejects what is not possible', function (Closure $create): void {
    expect($create)->toThrow(InvalidArgument::class);
})->with([
    'column span' => [fn () => Cell::create(columnSpan: 0)],
    'row span' => [fn () => Cell::create(rowSpan: -1)],
    'background' => [fn () => Cell::create(background: 'red')],
    'negative length' => [fn () => Length::cm(-1)],
    'length above the limit' => [fn () => Length::inches(22.1)],
    'length that is not a number' => [fn () => Length::cm(NAN)],
    'percentage above 100' => [fn () => Percentage::create(101)],
    'percentage that is not a number' => [fn () => Percentage::create(NAN)],
    'border width' => [fn () => Border::create(width: 13)],
    'border width in between' => [fn () => Border::create(width: 0.3)],
    'border colour' => [fn () => Border::create(color: 'red')],
    'justified table' => [fn () => Table::create(align: Align::Justify)],
    'table width' => [fn () => Table::create(width: Length::cm(0))],
    'proportion' => [fn () => Table::create(columnWidths: [1, 0])],
    'infinite proportion' => [fn () => Table::create(columnWidths: [1, INF])],
    'too few column widths' => [
        fn () => insertTable(Table::create(columnWidths: [1])->addRow(['1', '2'])),
    ],
    'too many column widths' => [
        fn () => insertTable(Table::create(columnWidths: [1, 1, 1])->addRow(['1', '2'])),
    ],
    'overlapping spans' => [
        fn () => insertTable([['1', Cell::create('2', rowSpan: 2)], [Cell::create('3', columnSpan: 2)]]),
    ],
    'too many columns' => [fn () => insertTable([array_fill(0, 64, '1')])],
]);
