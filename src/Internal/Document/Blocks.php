<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Document;

use Dom\Element;
use Dom\Node;
use Jaggx\DocxProcessor\Internal\Text\ParagraphSplitter;
use Jaggx\DocxProcessor\Internal\Text\ParagraphText;
use Jaggx\DocxProcessor\Internal\Text\Runs;
use Jaggx\DocxProcessor\Internal\Text\Syntax;

/**
 * @internal
 */
final class Blocks
{
    /** Ranges with a start and an end element that can be in different paragraphs. */
    private const array RANGES = ['bookmark', 'commentRange'];

    public function __construct(
        private readonly WordXml $xml,
        private readonly Syntax $syntax,
        private readonly Runs $runs,
        private readonly ParagraphSplitter $splitter,
    ) {
    }

    /**
     * @return list<array{Element, int}> the paragraph and segment of the opening marker of each complete Block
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
     * Replaces every Block with this name, markers included, with Clones of its content.
     *
     * @param int<0, max> $count
     * @return bool whether there was such a Block
     */
    public function clone(string $name, int $count, bool $indexed): bool
    {
        $blocks = $this->find($name);

        if ($this->separateMarkers($blocks)) {
            $blocks = $this->find($name);
        }

        foreach ($blocks as [[$opening], [$closing]]) {
            $this->replace($opening, $closing, $count, $indexed);
        }

        return $blocks !== [];
    }

    /**
     * Gives the markers that share a paragraph with page or column breaks a paragraph of their own.
     *
     * @param array<int, array{array{Element, int}, array{Element, int}, string}> $blocks
     * @return bool whether a paragraph was split
     */
    private function separateMarkers(array $blocks): bool
    {
        $paragraphs = [];
        $segments = [];

        foreach ($blocks as [$opening, $closing]) {
            foreach ([$opening, $closing] as [$paragraph, $segment]) {
                $id = spl_object_id($paragraph);
                $paragraphs[$id] = $paragraph;
                $segments[$id][] = $segment;
            }
        }

        $isSplit = false;

        foreach ($paragraphs as $id => $paragraph) {
            sort($segments[$id]);
            $places = new ParagraphText($this->xml, $this->syntax, $this->runs, $paragraph)->separate($segments[$id]);
            $this->splitter->split($paragraph, $places);
            $isSplit = $isSplit || $places !== [];
        }

        return $isSplit;
    }

    /**
     * @param string|null $name only the Blocks with this name, or null for all Blocks
     * @return array<int, array{array{Element, int}, array{Element, int}, string}> the paragraph and segment of both
     *     markers and the name of each complete Block, inner Blocks first, by the position of the opening marker
     */
    private function find(?string $name = null): array
    {
        // Most documents have few Blocks or none, and this is much faster than reading every paragraph.
        if ($this->xml->paragraphs([$this->syntax->character, $this->syntax->closingBlockCharacter]) === []) {
            return [];
        }

        $blocks = [];
        $openings = [];

        foreach ($this->markers($name) as $position => [$paragraph, $segment, $found, $isClosing]) {
            if (!$isClosing) {
                $openings[$found][$position] = [$paragraph, $segment];
            } else {
                $opening = array_find_key(
                    array_reverse($openings[$found] ?? [], true),
                    static fn (array $opening): bool => $opening[0]->parentNode === $paragraph->parentNode,
                );

                if ($opening !== null) {
                    $blocks[$opening] = [$openings[$found][$opening], [$paragraph, $segment], $found];
                    unset($openings[$found][$opening]);
                }
            }
        }

        return $blocks;
    }

    /**
     * @param string|null $name only the markers with this name, or null for all markers
     * @return list<array{Element, int, string, bool}> the paragraph, segment and name of everything that can be a
     *     marker, and whether it is a closing one, in the order of the document
     */
    private function markers(?string $name): array
    {
        $markers = [];

        foreach ($this->xml->paragraphs([$this->syntax->character]) as $paragraph) {
            $names = new ParagraphText($this->xml, $this->syntax, $this->runs, $paragraph)->loneNames();

            foreach ($names as $segment => [$found, $isClosing]) {
                if ($name === null || $found === $name) {
                    $markers[] = [$paragraph, $segment, $found, $isClosing];
                }
            }
        }

        return $markers;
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

        $drawingId = $count > 1 ? $this->xml->highestDrawingId() : 0;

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
            $this->xml->remove('*[not(self::w:pPr)]', $joint);
            $this->xml->removeEmptyParagraph($joint);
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

    /**
     * @param list<Node> $clone
     */
    private function appendIndex(array $clone, string $index): void
    {
        foreach ($clone as $node) {
            $paragraphs = $node instanceof Element
                ? $this->xml->paragraphs([$this->syntax->character], $node)
                : [];

            foreach ($paragraphs as $paragraph) {
                new ParagraphText($this->xml, $this->syntax, $this->runs, $paragraph)->appendIndex($index);
            }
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
                    $halves[WordXml::attribute($element, 'id')][$element->localName][] = $element;
                }
            }

            foreach ($halves as $elements) {
                // Both copies of a text box have the same ranges, so there can be more than one of each half.
                if (count($elements) === 1) {
                    foreach (array_merge(...array_values($elements)) as $element) {
                        $element->remove();
                    }
                }
            }
        }
    }
}
