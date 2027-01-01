<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Lists;

use Closure;
use Dom\Element;
use Jaggx\DocxProcessor\Content\BulletList;
use Jaggx\DocxProcessor\Content\NumberedList;
use Jaggx\DocxProcessor\Internal\Document\InsertedContent;
use Jaggx\DocxProcessor\Internal\Document\WordXml;
use Jaggx\DocxProcessor\Internal\Text\Runs;
use Jaggx\DocxProcessor\Internal\Text\TextPiece;

/**
 * @internal
 */
final class ListContent implements InsertedContent
{
    private readonly Runs $runs;

    /**
     * @param non-empty-list<list<TextPiece>> $items
     * @param Closure(): int $numId gives the numId for each list
     */
    private function __construct(
        private readonly WordXml $xml,
        private readonly array $items,
        private readonly Closure $numId,
    ) {
        $this->runs = new Runs($xml);
    }

    /**
     * @return (Closure(WordXml): self)|null null for an empty list
     */
    public static function factory(BulletList|NumberedList $list, Numbering $numbering): ?Closure
    {
        $items = $list->items;

        if ($items === []) {
            return null;
        }

        $numId = $list instanceof BulletList ? $numbering->bulletList(...) : $numbering->numberedList(...);

        return static fn (WordXml $xml): self => new self($xml, $items, $numId);
    }

    public function create(Element $paragraph, Element $place): array
    {
        $id = ($this->numId)();

        return array_map(
            fn (array $pieces): Element => $this->createItem($paragraph, $place, $pieces, $id),
            $this->items,
        );
    }

    /**
     * @param list<TextPiece> $pieces
     */
    private function createItem(Element $paragraph, Element $place, array $pieces, int $numId): Element
    {
        $item = $this->xml->createElement('p');

        foreach ($this->xml->elements('w:pPr', $paragraph) as $properties) {
            $item->append($properties->cloneNode(true));
        }

        $this->xml->remove('w:pPr/*[self::w:numPr or self::w:ind or self::w:rPr]', $item);

        $numbering = $this->xml->createElement(
            'numPr',
            [],
            $this->xml->createElement('ilvl', ['val' => '0']),
            $this->xml->createElement('numId', ['val' => (string) $numId]),
        );
        $this->xml->insertInOrder($this->xml->properties($item, 'pPr'), $numbering);
        $this->runs->fill($item, $place, $pieces);

        return $item;
    }
}
