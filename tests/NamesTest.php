<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Template;

it('lists each placeholder and block once, in the order of the document', function (): void {
    $document = Template::open(docxWithBody(
        paragraph('${b} and ${a}') . paragraph('${outer}') . paragraph('${inner}') . paragraph('${c}')
        . paragraph('${/inner}') . paragraph('${/outer}') . paragraph('${a}')
        . paragraph('${inner}') . paragraph('${/inner}'),
    ));

    expect($document->placeholders())->toBe(['b', 'a', 'c'])
        ->and($document->blocks())->toBe(['outer', 'inner']);
});

it('tells placeholders and markers apart', function (string $body, array $placeholders, array $blocks): void {
    $document = Template::open(docxWithBody($body));

    expect($document->placeholders())->toBe($placeholders)->and($document->blocks())->toBe($blocks);
})->with([
    'no names' => [paragraph('Text'), [], []],
    'unclosed' => [paragraph('${a}') . paragraph('In'), ['a'], []],
    'unopened' => [paragraph('In') . paragraph('${/a}'), [], []],
    'wrong order' => [paragraph('${/a}') . paragraph('${a}'), ['a'], []],
    'same name for both' => [paragraph('${a}') . paragraph('Is ${a}') . paragraph('${/a}'), ['a'], ['a']],
    'digits' => [paragraph('${1}') . paragraph('${2}') . paragraph('${/2}'), ['1'], ['2']],
    'invalid name' => [paragraph('${a b}'), [], []],
    'page breaks' => [
        '<w:p><w:r><w:t>${a}</w:t><w:br w:type="page"/><w:t>${b}</w:t></w:r></w:p>' . paragraph('${/a}'),
        ['b'],
        ['a'],
    ],
]);

it('lists the names in headers, footers, cells and split runs', function (): void {
    expect(Template::open(fixture('text.docx'))->placeholders())->toContain('customer', 'header-text', 'in_cell')
        ->and(Template::open(fixture('word-split-runs.docx'))->blocks())->toBe(['block']);
});

it('lists what is in the document after an edit', function (): void {
    $document = Template::open(docxWithBody(
        paragraph('${a}') . paragraph('${b}') . paragraph('${c}') . paragraph('${/b}') . paragraph('${/a}'),
    ))->cloneBlock('a', 2, indexed: true);

    expect($document->blocks())->toBe(['b#1', 'b#2'])
        ->and($document->placeholders())->toBe(['c#1', 'c#2'])
        ->and($document->setText('c#1', '${new}')->placeholders())->toBe(['new', 'c#2']);
});

it('does not change the document', function (): void {
    $document = Template::open(fixture('blocks.docx'));
    $document->placeholders();
    $document->blocks();
    $output = save($document, fixture('blocks.docx'));

    expect(file_get_contents($output))->toBe(file_get_contents(fixture('blocks.docx')));
});
