<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Content\Table;
use Jaggx\DocxProcessor\Format\Length;
use Jaggx\DocxProcessor\Format\Padding;
use Jaggx\DocxProcessor\Template;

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
