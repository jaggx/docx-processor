<?php

declare(strict_types=1);

use Dom\Element;
use Jaggx\DocxProcessor\Internal\Document\WordXml;
use Jaggx\DocxProcessor\Template;

it('inserts children in the order of the schema', function (string $parent, array $definitions): void {
    /** @var list<string> $definitions */
    $names = schemaChildren($definitions);
    $xml = WordXml::fromString(documentXml(''));
    $element = $xml->createElement($parent);

    foreach (array_reverse($names) as $name) {
        $xml->insertInOrder($element, $xml->createElement($name));
    }

    $inserted = array_map(static fn (Element $child): string => $child->localName, $xml->elements('*', $element));

    expect($names)->not->toBe([])->and($inserted)->toBe($names);
})->with([
    'paragraph properties' => ['pPr', ['CT_PPrBase', 'CT_PPr']],
    'run properties' => ['rPr', ['EG_RPrBase', 'EG_RPrContent']],
    'numbering' => ['numbering', ['CT_Numbering']],
]);

it('refuses to insert a child whose place is not known', function (string $parent, string $child): void {
    $xml = WordXml::fromString(documentXml(''));

    expect(static fn () => $xml->insertInOrder($xml->createElement($parent), $xml->createElement($child)))
        ->toThrow(LogicException::class);
})->with([
    'child' => ['pPr', 'numbPr'],
    'parent' => ['tblPr', 'jc'],
]);

it('works when a paragraph uses another prefix than the document', function (string $prefix, string $name): void {
    $word = WordXml::WORD_NAMESPACE;
    $tag = $prefix === '' ? '' : $prefix . ':';
    $body = "<{$tag}p xmlns$name=\"$word\"><{$tag}r><{$tag}t>\${a}</{$tag}t></{$tag}r></{$tag}p>" . paragraph('y');
    $template = docxWithBody($body);
    $document = Template::open($template)->insertBulletList('a', ['${b}'])->insertTable('b', [['1']]);
    $xml = WordXml::fromString(readPart(save($document, $template)));

    expect($xml->elements('//w:tbl/w:tr/w:tc/w:p/w:r/w:t[. = "1"]'))->toHaveCount(1);
})->with([
    'other prefix' => ['x', ':x'],
    'no prefix' => ['', ''],
]);
