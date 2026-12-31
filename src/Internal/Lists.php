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
    /** The paragraph properties that come before w:pageBreakBefore. */
    private const array BEFORE_PAGE_BREAK = ['pStyle', 'keepNext', 'keepLines'];

    /** The paragraph properties that come before w:numPr. */
    private const array BEFORE_NUMBERING = [
        ...self::BEFORE_PAGE_BREAK, 'pageBreakBefore', 'framePr', 'widowControl',
    ];

    /** Run content that does not need a paragraph of its own. */
    private const string INVISIBLE = 'self::w:rPr or self::w:lastRenderedPageBreak or self::w:commentReference';

    private readonly Runs $runs;

    public function __construct(private readonly WordXml $xml)
    {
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
        if ($places === []) {
            return false;
        }

        // Tracked changes of the paragraph itself cannot be split.
        $this->take($paragraph, 'w:pPr/w:pPrChange');
        $this->take($paragraph, 'w:pPr/w:rPr/*[self::w:ins or self::w:del or self::w:moveFrom or self::w:moveTo]');
        $pageBreak = $this->take($paragraph, 'w:pPr/w:pageBreakBefore');
        $sectionBreak = $this->take($paragraph, 'w:pPr/w:sectPr');

        $texts = [$paragraph];
        $all = [$paragraph];

        foreach ($places as $place) {
            $before = $texts[count($texts) - 1];
            $after = $this->splitAt($place, $before);
            $id = $numId();
            $list = array_map(
                fn (array $pieces): Element => $this->createItem($before, $place, $pieces, $id),
                $items,
            );
            $this->removeWithEmptyParents($place, $before);
            $this->trim($before, true);
            $this->trim($after, false);
            $new = [...$list, $after];
            $before->after(...$new);
            $texts[] = $after;
            array_push($all, ...$new);
        }

        foreach ($texts as $text) {
            if (!$this->hasContent($text)) {
                $this->mergeIntoNeighbour($text, $text === $texts[count($texts) - 1]);
                $all = array_values(array_filter($all, static fn (Element $other): bool => $other !== $text));
            }
        }

        foreach ($pageBreak as $element) {
            $this->xml->insertInOrder($this->properties($all[0]), $element, self::BEFORE_PAGE_BREAK);
        }

        foreach ($sectionBreak as $element) {
            $this->properties($all[count($all) - 1])->append($element);
        }

        return true;
    }

    /**
     * @return list<Element> the elements, which are no longer in the document
     */
    private function take(Element $context, string $expression): array
    {
        $elements = $this->xml->elements($expression, $context);

        foreach ($elements as $element) {
            $element->remove();
        }

        return $elements;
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
            $this->take($copy, 'self::w:sdtPr/w:id');
            $copies[] = $copy;
        }

        return $copies;
    }

    private static function isProperties(): string
    {
        return 'substring(local-name(), string-length(local-name()) - 1) = "Pr"';
    }

    /**
     * @param list<TextPiece> $pieces
     */
    private function createItem(Element $paragraph, Element $place, array $pieces, int $numId): Element
    {
        $item = $this->xml->createElement($paragraph, 'p');
        $item->append(...$this->copyProperties($paragraph));
        $this->take($item, 'w:pPr/*[self::w:numPr or self::w:ind or self::w:rPr]');

        $numbering = $this->xml->createElement($paragraph, 'numPr');
        $numbering->append(
            $this->xml->createElement($paragraph, 'ilvl', ['val' => '0']),
            $this->xml->createElement($paragraph, 'numId', ['val' => (string) $numId]),
        );
        $properties = $this->properties($item);
        $this->xml->insertInOrder($properties, $numbering, self::BEFORE_NUMBERING);

        // The bullet or number has the formatting of the paragraph mark.
        foreach ($this->xml->elements('w:rPr[*]', $place) as $format) {
            $properties->append($format->cloneNode(true));
        }

        $this->take($item, 'w:pPr/w:rPr/w:rPrChange');

        foreach ($pieces as $piece) {
            if ($piece->text !== '') {
                $item->append($this->runs->create($place, $piece));
            }
        }

        return $item;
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
        $runContent = './/w:r[not(ancestor::w:txbxContent)]/*[not(' . self::INVISIBLE . ')]';
        $content = $this->xml->elements($runContent, $paragraph);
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
     * Removes a paragraph without content, and keeps its bookmarks and the like in the list next to it.
     */
    private function mergeIntoNeighbour(Element $paragraph, bool $intoPrevious): void
    {
        $rest = $this->xml->elements('*[not(self::w:pPr)]', $paragraph);

        if ($intoPrevious) {
            $paragraph->previousElementSibling?->append(...$rest);
        } elseif ($paragraph->nextElementSibling !== null) {
            $this->properties($paragraph->nextElementSibling)->after(...$rest);
        }

        $paragraph->remove();
    }

    private function properties(Element $paragraph): Element
    {
        $properties = $this->xml->elements('w:pPr', $paragraph)[0] ?? null;

        if ($properties === null) {
            $properties = $this->xml->createElement($paragraph, 'pPr');
            $paragraph->prepend($properties);
        }

        return $properties;
    }
}
