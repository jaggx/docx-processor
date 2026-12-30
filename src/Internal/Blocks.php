<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal;

use Dom\Element;
use Dom\Node;

/**
 * The Blocks of a part. They are looked up again for every operation, so there is no state to keep in sync.
 *
 * @internal
 */
final class Blocks
{
    /** The elements that make up the text of a container. The others are properties and range markup. */
    private const array BLOCK_LEVEL = ['p', 'tbl', 'sdt', 'customXml', 'altChunk'];

    /** Ranges with a start and an end element that can be in different paragraphs. */
    private const array RANGES = ['bookmark', 'commentRange'];

    public function __construct(private readonly WordXml $xml)
    {
    }

    /**
     * @return list<Element> the opening marker paragraph of each complete Block
     */
    public function openings(): array
    {
        return array_column($this->find(), 0);
    }

    /**
     * Replaces every Block with this name, markers included, with copies of its content.
     *
     * @param int<0, max> $count
     * @return bool whether there was such a Block
     */
    public function clone(string $name, int $count, bool $indexed): bool
    {
        $blocks = $this->find($name);

        foreach ($blocks as [$opening, $closing]) {
            $this->replace($opening, $closing, $count, $indexed);
        }

        return $blocks !== [];
    }

    /**
     * @param string|null $name only the Blocks with this name, or null for all Blocks
     * @return list<array{Element, Element}> the marker paragraphs of each complete Block, inner Blocks first
     */
    private function find(?string $name = null): array
    {
        // Most documents have few Blocks or none, and this is much faster than reading every paragraph.
        if ($this->xml->paragraphs('[contains(., "/")]') === []) {
            return [];
        }

        $blocks = [];
        $openings = [];

        foreach ($this->xml->paragraphs() as $paragraph) {
            $marker = new ParagraphText($this->xml, $paragraph)->onlyName();

            if ($marker === null || ($name !== null && ltrim($marker, '/') !== $name)) {
                continue;
            }

            if ($marker[0] !== '/') {
                $openings[$marker][] = $paragraph;
            } else {
                $marker = substr($marker, 1);
                $opening = array_find_key(
                    array_reverse($openings[$marker] ?? [], true),
                    static fn (Element $opening): bool => $opening->parentNode === $paragraph->parentNode,
                );

                if ($opening !== null) {
                    $blocks[] = [$openings[$marker][$opening], $paragraph];
                    unset($openings[$marker][$opening]);
                }
            }
        }

        return $blocks;
    }

    /**
     * @param int<0, max> $count
     */
    private function replace(Element $opening, Element $closing, int $count, bool $indexed): void
    {
        $content = [];

        for ($node = $opening->nextSibling; $node !== null && $node !== $closing; $node = $node->nextSibling) {
            $content[] = $node;
        }

        $ranges = $this->ranges([$opening, $closing, ...($count === 0 ? $content : [])]);
        $clones = $count === 0 ? [] : [$content];
        // Every place where content is joined has a paragraph, which is removed at the end if it is not needed.
        $joints = [$opening];

        if ($count === 0) {
            foreach ($content as $node) {
                $node->parentNode?->removeChild($node);
            }
        }

        $drawingId = $count > 1 ? $this->highestDrawingId() : 0;

        for ($number = 2; $number <= $count; $number++) {
            $joint = $this->xml->createElement($closing, 'p');
            $closing->before($joint);
            $joints[] = $joint;
            $clone = [];

            foreach ($content as $node) {
                $copy = $node->cloneNode(true);
                $closing->before($copy);
                $clone[] = $copy;
            }

            $drawingId = $this->makeUnique($clone, $drawingId);
            $clones[] = $clone;
        }

        if ($indexed) {
            foreach ($clones as $index => $clone) {
                $this->appendIndex($clone, '#' . ($index + 1));
            }
        }

        foreach ([...$joints, $closing] as $joint) {
            $this->removeUnlessNeeded($joint);
        }

        $this->removeBrokenRanges($ranges);
    }

    /**
     * Removes or renumbers what may occur only once in a document.
     *
     * @param list<Node> $clone
     * @return int the highest drawing ID in use
     */
    private function makeUnique(array $clone, int $drawingId): int
    {
        $once = 'self::w:bookmarkStart or self::w:bookmarkEnd or self::w:commentRangeStart'
            . ' or self::w:commentRangeEnd or self::w:commentReference or self::w:id[parent::w:sdtPr]';

        foreach ($clone as $node) {
            if (!$node instanceof Element) {
                continue;
            }

            foreach ($this->xml->elements('descendant-or-self::*[@w14:paraId or @w14:textId]', $node) as $element) {
                $element->removeAttributeNS(WordXml::WORD_2010_NAMESPACE, 'paraId');
                $element->removeAttributeNS(WordXml::WORD_2010_NAMESPACE, 'textId');
            }

            foreach ($this->xml->elements('descendant::wp:docPr', $node) as $element) {
                $element->setAttribute('id', (string) ++$drawingId);
            }

            // Last, because it can remove the node itself.
            foreach ($this->xml->elements("descendant-or-self::*[$once]", $node) as $element) {
                $element->remove();
            }
        }

        return $drawingId;
    }

    private function highestDrawingId(): int
    {
        return max([0, ...array_map(
            static fn (Element $element): int => (int) $element->getAttribute('id'),
            $this->xml->elements('//wp:docPr'),
        )]);
    }

    /**
     * Appends a Clone index to every name in the nodes, Block markers included.
     *
     * @param list<Node> $clone
     */
    private function appendIndex(array $clone, string $index): void
    {
        foreach ($clone as $node) {
            foreach ($node instanceof Element ? $this->xml->paragraphs(context: $node) : [] as $paragraph) {
                new ParagraphText($this->xml, $paragraph)->appendIndex($index);
            }
        }
    }

    /**
     * Removes a marker paragraph, or only its text if the document needs a paragraph there.
     */
    private function removeUnlessNeeded(Element $paragraph): void
    {
        $previous = $paragraph->previousElementSibling;
        $next = $paragraph->nextElementSibling;

        while ($previous !== null && !in_array($previous->localName, self::BLOCK_LEVEL, true)) {
            $previous = $previous->previousElementSibling;
        }

        while ($next !== null && !in_array($next->localName, self::BLOCK_LEVEL, true)) {
            $next = $next->nextElementSibling;
        }

        // Word merges tables that touch, and a cell must end with a paragraph.
        $isNeeded = ($previous === null || $previous->localName === 'tbl')
            && ($next === null || ($previous !== null && $next->localName === 'tbl'));

        if (!$isNeeded && $this->xml->elements('w:pPr/w:sectPr', $paragraph) === []) {
            $paragraph->remove();

            return;
        }

        // An empty list item would still show its bullet or number.
        foreach ($this->xml->elements('*[not(self::w:pPr)] | w:pPr/w:numPr', $paragraph) as $element) {
            $element->remove();
        }
    }

    /**
     * @param list<Node> $nodes
     * @return array<string, array<string, true>> the IDs of the ranges that start or end in the nodes, by kind
     */
    private function ranges(array $nodes): array
    {
        $ranges = [];

        foreach (self::RANGES as $kind) {
            $expression = "descendant-or-self::*[self::w:{$kind}Start or self::w:{$kind}End]";

            foreach ($nodes as $node) {
                foreach ($node instanceof Element ? $this->xml->elements($expression, $node) : [] as $element) {
                    $ranges[$kind][self::id($element)] = true;
                }
            }
        }

        return $ranges;
    }

    /**
     * Removes what is left of the ranges that lost their start or their end.
     *
     * @param array<string, array<string, true>> $ranges
     */
    private function removeBrokenRanges(array $ranges): void
    {
        foreach ($ranges as $kind => $ids) {
            $halves = [];

            foreach ($this->xml->elements("//w:{$kind}Start | //w:{$kind}End") as $element) {
                if (isset($ids[self::id($element)])) {
                    $halves[self::id($element)][] = $element;
                }
            }

            foreach ($halves as $elements) {
                if (count($elements) === 1) {
                    $elements[0]->remove();
                }
            }
        }
    }

    private static function id(Element $element): string
    {
        return (string) $element->getAttributeNS(WordXml::WORD_NAMESPACE, 'id');
    }
}
