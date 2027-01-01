<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Content\NumberedList;
use Jaggx\DocxProcessor\Exception\InvalidTemplate;
use Jaggx\DocxProcessor\Template;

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

it('replaces a numbering part that is registered but missing', function (): void {
    $template = docxWithContentType('/word/Numbering.xml', 'numbering', [
        'word/_rels/document.xml.rels' => numberingRelationship('Numbering.xml'),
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
        'word/_rels/document.xml.rels' => numberingRelationship('numbering.xml'),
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
    Template::open(docxWithParts(['word/numbering.xml' => '<broken'], 'lists-and-tables.docx'));
})->throws(InvalidTemplate::class);

it('can save and continue', function (): void {
    $template = docxWithBody(paragraph('${a}') . paragraph('${b}'));
    $document = Template::open($template)->insertBulletList('a', ['1']);
    save($document, $template);
    $output = save($document->insertNumberedList('b', ['2']), $template);

    expect(listFormats($output)[0])->toBe(['1' => 'bullet', '2' => 'decimal']);
});
