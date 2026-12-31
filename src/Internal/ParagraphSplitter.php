<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal;

use Closure;
use Dom\Element;

/**
 * Puts block content, such as a list or a table, in the place of Placeholders.
 *
 * @internal
 */
final class ParagraphSplitter
{
    /** The paragraph properties that come before w:pageBreakBefore. */
    private const array BEFORE_PAGE_BREAK = ['pStyle', 'keepNext', 'keepLines'];

    /** Run content that does not need a paragraph of its own. */
    private const string INVISIBLE = 'self::w:rPr or self::w:lastRenderedPageBreak or self::w:commentReference';

    private readonly Runs $runs;

    public function __construct(private readonly WordXml $xml)
    {
        $this->runs = new Runs($xml);
    }

    /**
     * Splits the paragraph at each of the runs and puts new content in the place of the run.
     *
     * @param list<Element> $places runs in the paragraph without content, in the order of the document
     * @param Closure(Element, Element): non-empty-list<Element> $create gives the paragraphs or tables for a run and
     *     its paragraph
     * @return bool whether there was a run to replace
     */
    public function insert(Element $paragraph, array $places, Closure $create): bool
    {
        if ($places === []) {
            return false;
        }

        // Tracked changes of the paragraph itself cannot be split.
        $this->xml->remove('w:pPr/w:pPrChange', $paragraph);
        $this->xml->remove(
            'w:pPr/w:rPr/*[self::w:ins or self::w:del or self::w:moveFrom or self::w:moveTo]',
            $paragraph,
        );
        $pageBreak = $this->xml->remove('w:pPr/w:pageBreakBefore', $paragraph);
        $sectionBreak = $this->xml->remove('w:pPr/w:sectPr', $paragraph);

        $texts = [$paragraph];
        $inserted = [];

        foreach ($places as $place) {
            [$new, $after] = $this->replacePlace($place, $texts[count($texts) - 1], $create);
            array_push($inserted, ...$new);
            $texts[] = $after;
        }

        $lastText = $texts[count($texts) - 1];
        $first = $this->hasContent($paragraph) ? $paragraph : $this->paragraphIn($inserted[0], false);
        $last = $inserted[count($inserted) - 1];

        // Only a paragraph can hold a section break.
        if ($this->hasContent($lastText) || $last->localName !== 'p') {
            $last = $lastText;
        }

        foreach ($pageBreak as $element) {
            $this->xml->insertInOrder($this->xml->properties($first, 'pPr'), $element, self::BEFORE_PAGE_BREAK);
        }

        foreach ($sectionBreak as $element) {
            $this->xml->properties($last, 'pPr')->append($element);
        }

        foreach ($texts as $text) {
            if ($this->hasContent($text)) {
                continue;
            }

            if ($this->xml->needsParagraph($text)) {
                // An empty list item would still show its bullet or number.
                $this->xml->remove('w:pPr/w:numPr', $text);
            } else {
                $this->mergeIntoNeighbour($text, $text === $lastText);
            }
        }

        return true;
    }

    /**
     * Splits the paragraph at the run and puts the new content in between.
     *
     * @param Closure(Element, Element): non-empty-list<Element> $create
     * @return array{non-empty-list<Element>, Element} the new content, and the paragraph with the text after it
     */
    private function replacePlace(Element $place, Element $paragraph, Closure $create): array
    {
        $after = $this->splitAt($place, $paragraph);
        $new = $create($place, $paragraph);
        $this->removeWithEmptyParents($place, $paragraph);
        $this->trim($paragraph, true);
        $this->trim($after, false);
        $paragraph->after(...[...$new, $after]);

        return [$new, $after];
    }

    /**
     * Moves what follows the run to a new paragraph, and splits links and the like around it.
     */
    private function splitAt(Element $place, Element $paragraph): Element
    {
        $after = $this->xml->createElement($paragraph, 'p');
        $after->append(...$this->copyProperties($paragraph));
        $child = $place;
        $rest = [];

        while ($child !== $paragraph && $child->parentElement !== null) {
            for ($node = $child->nextSibling; $node !== null; $node = $node->nextSibling) {
                $rest[] = $node;
            }

            $child = $child->parentElement;
            $copy = $child->cloneNode();

            if ($child !== $paragraph && $rest !== [] && $copy instanceof Element) {
                $copy->append(...$this->copyProperties($child), ...$rest);
                $rest = [$copy];
            }
        }

        $after->append(...$rest);

        return $after;
    }

    /**
     * @return list<Element> copies of the children that describe the element, such as w:pPr and w:sdtPr
     */
    private function copyProperties(Element $element): array
    {
        $copies = [];

        foreach ($this->xml->elements('*[' . self::isProperties() . ']', $element) as $properties) {
            $copy = $properties->cloneNode(true);

            if (!$copy instanceof Element) {
                continue;
            }

            // The ID of a content control may occur only once.
            $this->xml->remove('self::w:sdtPr/w:id', $copy);
            $copies[] = $copy;
        }

        return $copies;
    }

    private static function isProperties(): string
    {
        return 'substring(local-name(), string-length(local-name()) - 1) = "Pr"';
    }

    private function removeWithEmptyParents(Element $element, Element $paragraph): void
    {
        do {
            $parent = $element->parentElement;
            $element->remove();
            $element = $parent;
        } while (
            $element !== null && $element !== $paragraph
            && $this->xml->elements('*[not(' . self::isProperties() . ')]', $element) === []
        );
    }

    /**
     * Removes the spaces and at most one line break at the end or the start of the paragraph.
     */
    private function trim(Element $paragraph, bool $atEnd): void
    {
        $content = $this->xml->runContent($paragraph, '[not(' . self::INVISIBLE . ')]');
        $mayBreak = true;

        foreach ($atEnd ? array_reverse($content) : $content as $element) {
            if ($element->localName === 't') {
                $text = $element->textContent ?? '';
                $text = $atEnd ? rtrim($text, ' ') : ltrim($text, ' ');
                $this->runs->setContent($element, $text);

                if ($text !== '') {
                    return;
                }
            } elseif ($mayBreak && $this->xml->elements('self::w:br[not(@w:type)]', $element) !== []) {
                $this->runs->setContent($element, '');
                $mayBreak = false;
            } else {
                return;
            }
        }
    }

    private function hasContent(Element $paragraph): bool
    {
        $content = './/w:r/*[not(' . self::INVISIBLE . ')] | .//w:fldSimple | .//*[local-name() = "oMath"]';

        return $this->xml->elements($content, $paragraph) !== [];
    }

    /**
     * Removes a paragraph without content, and keeps its bookmarks and the like in the content next to it.
     */
    private function mergeIntoNeighbour(Element $paragraph, bool $intoPrevious): void
    {
        $rest = $this->xml->elements('*[not(self::w:pPr)]', $paragraph);
        $neighbour = $intoPrevious ? $paragraph->previousElementSibling : $paragraph->nextElementSibling;

        if ($neighbour !== null && $rest !== []) {
            $neighbour = $this->paragraphIn($neighbour, $intoPrevious);

            if ($intoPrevious) {
                $neighbour->append(...$rest);
            } else {
                $this->xml->properties($neighbour, 'pPr')->after(...$rest);
            }
        }

        $paragraph->remove();
    }

    /**
     * @return Element the paragraph itself, or the first or last paragraph of a table
     */
    private function paragraphIn(Element $element, bool $isLast): Element
    {
        $paragraphs = $this->xml->elements('descendant-or-self::w:p', $element);

        return $paragraphs[$isLast ? count($paragraphs) - 1 : 0] ?? $element;
    }
}
