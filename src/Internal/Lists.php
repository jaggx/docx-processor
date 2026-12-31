<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal;

use Closure;
use Dom\Element;

/**
 * Puts lists in the place of Placeholders.
 *
 * @internal
 */
final class Lists
{
    /** The paragraph properties that come before w:numPr. */
    private const array BEFORE_NUMBERING = [
        'pStyle', 'keepNext', 'keepLines', 'pageBreakBefore', 'framePr', 'widowControl',
    ];

    private readonly ParagraphSplitter $splitter;

    private readonly Runs $runs;

    public function __construct(private readonly WordXml $xml)
    {
        $this->splitter = new ParagraphSplitter($xml);
        $this->runs = new Runs($xml);
    }

    /**
     * Splits the paragraph at each of the runs and puts a list in the place of the run.
     *
     * @param list<Element> $places runs in the paragraph without content, in the order of the document
     * @param non-empty-list<list<TextPiece>> $items
     * @param Closure(): int $numId gives the numId for each list
     * @return bool whether there was a list to insert
     */
    public function insert(Element $paragraph, array $places, array $items, Closure $numId): bool
    {
        return $this->splitter->insert(
            $paragraph,
            $places,
            function (Element $place, Element $paragraph) use ($items, $numId): array {
                $id = $numId();

                return array_map(
                    fn (array $pieces): Element => $this->createItem($paragraph, $place, $pieces, $id),
                    $items,
                );
            },
        );
    }

    /**
     * @param list<TextPiece> $pieces
     */
    private function createItem(Element $paragraph, Element $place, array $pieces, int $numId): Element
    {
        $item = $this->xml->createElement($paragraph, 'p');

        foreach ($this->xml->elements('w:pPr', $paragraph) as $properties) {
            $item->append($properties->cloneNode(true));
        }

        $this->xml->remove('w:pPr/*[self::w:numPr or self::w:ind or self::w:rPr]', $item);

        $numbering = $this->xml->createElement(
            $paragraph,
            'numPr',
            [],
            $this->xml->createElement($paragraph, 'ilvl', ['val' => '0']),
            $this->xml->createElement($paragraph, 'numId', ['val' => (string) $numId]),
        );
        $this->xml->insertInOrder($this->xml->properties($item, 'pPr'), $numbering, self::BEFORE_NUMBERING);
        $this->runs->fill($item, $place, $pieces);

        return $item;
    }
}
