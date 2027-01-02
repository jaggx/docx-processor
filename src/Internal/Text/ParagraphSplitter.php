<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Text;

use Dom\Element;
use Dom\Node;
use Jaggx\DocxProcessor\Internal\Document\InsertedContent;
use Jaggx\DocxProcessor\Internal\Document\WordXml;

/**
 * Splits paragraphs, to start a new one or to put block content, such as a list or a table, in between.
 *
 * @internal
 */
final class ParagraphSplitter
{
    /** Run content that does not need a paragraph of its own. */
    private const string INVISIBLE = 'self::w:rPr or self::w:lastRenderedPageBreak or self::w:commentReference';

    public function __construct(private readonly WordXml $xml, private readonly Runs $runs)
    {
    }

    /**
     * Splits links and tracked insertions around the links in them, because they cannot contain one.
     */
    public function separateLinks(Element $paragraph): void
    {
        $textBoxes = count($this->xml->elements('ancestor::w:txbxContent', $paragraph));
        $inSameText = "[count(ancestor::w:txbxContent) = $textBoxes]";
        $outer = "ancestor::*[self::w:hyperlink or self::w:ins or self::w:moveTo]$inSameText";

        foreach ($this->xml->elements(".//w:hyperlink{$inSameText}[$outer]", $paragraph) as $link) {
            $around = $this->xml->elements($outer, $link)[0] ?? null;
            $parent = $around?->parentElement;

            if ($around !== null && $parent !== null) {
                $around->after($link->cloneNode(true), ...$this->takeRest($link, $parent));
                $this->removeWithEmptyParents($link, $parent);
            }
        }
    }

    /**
     * Starts a new paragraph with the same formatting in the place of each of the runs.
     *
     * @param list<Element> $places runs in the paragraph without content, in the order of the document
     */
    public function split(Element $paragraph, array $places): void
    {
        if ($places === []) {
            return;
        }

        [$pageBreak, $sectionBreak] = $this->prepare($paragraph);
        $last = $paragraph;

        foreach ($places as $place) {
            $after = $this->splitAt($place, $last);
            $this->removeWithEmptyParents($place, $last);
            $last->after($after);
            $last = $after;
        }

        $this->addProperties($paragraph, $pageBreak);
        $this->addProperties($last, $sectionBreak);
    }

    /**
     * Splits the paragraph at each of the runs and puts new content in the place of the run.
     *
     * @param list<array{Element, InsertedContent}> $places runs in the paragraph without content, each with the new
     *     content, in the order of the document
     * @return bool whether there was a run to replace
     */
    public function insert(Element $paragraph, array $places): bool
    {
        if ($places === []) {
            return false;
        }

        [$pageBreak, $sectionBreak] = $this->prepare($paragraph);
        $texts = [$paragraph];
        $inserted = [];

        foreach ($places as [$place, $content]) {
            [$new, $after] = $this->replacePlace($place, $texts[count($texts) - 1], $content);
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

        $this->addProperties($first, $pageBreak);
        $this->addProperties($last, $sectionBreak);

        foreach ($texts as $text) {
            if (!$this->hasContent($text)) {
                $this->mergeIntoNeighbour($text, $text === $lastText);
            }
        }

        return true;
    }

    /**
     * Removes the properties that must not be copied to every piece of the paragraph.
     *
     * @return array{list<Element>, list<Element>} the page break before the first piece and section break of the last
     */
    private function prepare(Element $paragraph): array
    {
        // Tracked changes of the paragraph itself cannot be split.
        $this->xml->remove('w:pPr/w:pPrChange', $paragraph);
        $this->xml->remove(
            'w:pPr/w:rPr/*[self::w:ins or self::w:del or self::w:moveFrom or self::w:moveTo]',
            $paragraph,
        );

        return [
            $this->xml->remove('w:pPr/w:pageBreakBefore', $paragraph),
            $this->xml->remove('w:pPr/w:sectPr', $paragraph),
        ];
    }

    /**
     * @param list<Element> $properties
     */
    private function addProperties(Element $paragraph, array $properties): void
    {
        foreach ($properties as $element) {
            $this->xml->insertInOrder($this->xml->properties($paragraph, 'pPr'), $element);
        }
    }

    /**
     * Splits the paragraph at the run and puts the new content in between.
     *
     * @return array{non-empty-list<Element>, Element} the new content, and the paragraph with the text after it
     */
    private function replacePlace(Element $place, Element $paragraph, InsertedContent $content): array
    {
        $after = $this->splitAt($place, $paragraph);
        $new = $content->create($paragraph, $place);
        $this->removeWithEmptyParents($place, $paragraph);
        $this->trim($paragraph, true);
        $this->trim($after, false);
        $paragraph->after(...[...$new, $after]);

        return [$new, $after];
    }

    /**
     * Moves what follows the run to a new paragraph.
     */
    private function splitAt(Element $place, Element $paragraph): Element
    {
        $after = $this->xml->createElement('p');
        $after->append(...$this->copyProperties($paragraph), ...$this->takeRest($place, $paragraph));

        return $after;
    }

    /**
     * Finds what follows the element in $container, and splits links and the like around it.
     *
     * @return list<Node> nodes to move to another place
     */
    private function takeRest(Element $place, Element $container): array
    {
        $child = $place;
        $rest = [];

        while ($child !== $container && $child->parentElement !== null) {
            for ($node = $child->nextSibling; $node !== null; $node = $node->nextSibling) {
                $rest[] = $node;
            }

            $child = $child->parentElement;
            $copy = $child->cloneNode();

            if ($child !== $container && $rest !== [] && $copy instanceof Element) {
                $copy->append(...$this->copyProperties($child), ...$rest);
                $rest = [$copy];
            }
        }

        return $rest;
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
     * Removes a paragraph without content if possible, and keeps its bookmarks and the like in the content next to it.
     */
    private function mergeIntoNeighbour(Element $paragraph, bool $intoPrevious): void
    {
        $neighbour = $intoPrevious ? $paragraph->previousElementSibling : $paragraph->nextElementSibling;

        if (!$this->xml->removeEmptyParagraph($paragraph)) {
            return;
        }

        $rest = $this->xml->elements('*[not(self::w:pPr)]', $paragraph);

        if ($neighbour !== null && $rest !== []) {
            $neighbour = $this->paragraphIn($neighbour, $intoPrevious);

            if ($intoPrevious) {
                $neighbour->append(...$rest);
            } else {
                $this->xml->properties($neighbour, 'pPr')->after(...$rest);
            }
        }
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
