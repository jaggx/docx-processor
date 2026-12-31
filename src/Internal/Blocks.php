<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal;

use Dom\Element;
use Dom\Node;

/**
 * @internal
 */
final class Blocks
{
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
     * @return list<string> the name of each complete Block, in the order of the opening markers
     */
    public function names(): array
    {
        $blocks = $this->find();
        ksort($blocks);

        return array_column($blocks, 2);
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
     * @return array<int, array{Element, Element, string}> the marker paragraphs and name of each complete Block, inner
     *     Blocks first, by the position of the opening marker
     */
    private function find(?string $name = null): array
    {
        // Most documents have few Blocks or none, and this is much faster than reading every paragraph.
        if ($this->xml->paragraphs('[contains(., "/")]') === []) {
            return [];
        }

        $blocks = [];
        $openings = [];

        foreach ($this->xml->paragraphs() as $position => $paragraph) {
            [$found, $isClosing] = new ParagraphText($this->xml, $paragraph)->onlyName() ?? [null, false];

            if ($found === null || ($name !== null && $found !== $name)) {
                continue;
            }

            if (!$isClosing) {
                $openings[$found][$position] = $paragraph;
            } else {
                $opening = array_find_key(
                    array_reverse($openings[$found] ?? [], true),
                    static fn (Element $opening): bool => $opening->parentNode === $paragraph->parentNode,
                );

                if ($opening !== null) {
                    $blocks[$opening] = [$openings[$found][$opening], $paragraph, $found];
                    unset($openings[$found][$opening]);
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
        $content = self::nodesBetween($opening, $closing);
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
            $joint = $this->xml->createElement('p');
            $clone = array_map(static fn (Node $node): Node => $node->cloneNode(true), $content);
            $closing->before($joint, ...$clone);
            $drawingId = $this->makeUnique($clone, $drawingId);
            $joints[] = $joint;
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
     * @return list<Node>
     */
    private static function nodesBetween(Element $opening, Element $closing): array
    {
        $nodes = [];

        for ($node = $opening->nextSibling; $node !== null && $node !== $closing; $node = $node->nextSibling) {
            $nodes[] = $node;
        }

        return $nodes;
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
            $this->xml->remove("descendant-or-self::*[$once]", $node);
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
        if (!$this->xml->needsParagraph($paragraph)) {
            $paragraph->remove();

            return;
        }

        // An empty list item would still show its bullet or number.
        $this->xml->remove('*[not(self::w:pPr)] | w:pPr/w:numPr', $paragraph);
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
                    $ranges[$kind][WordXml::attribute($element, 'id')] = true;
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
                if (isset($ids[WordXml::attribute($element, 'id')])) {
                    $halves[WordXml::attribute($element, 'id')][] = $element;
                }
            }

            foreach ($halves as $elements) {
                if (count($elements) === 1) {
                    $elements[0]->remove();
                }
            }
        }
    }
}
