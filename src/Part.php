<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor;

use Dom\Element;
use Dom\Node;
use Dom\XMLDocument;
use Dom\XPath;
use Jaggx\DocxProcessor\Exception\InvalidTemplate;
use Throwable;

/**
 * An XML part of the document that can contain Placeholders: the main document, a header or a footer.
 *
 * @internal
 */
final class Part
{
    /** A name with an optional Clone index, for use in a regex with the u flag. */
    public const string NAME_PATTERN = '[\p{L}\p{N}_.-]+(?:#\p{N}+)*';

    private const string WORD_NAMESPACE = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private const string XML_NAMESPACE = 'http://www.w3.org/XML/1998/namespace';

    private const string WORD_2010_NAMESPACE = 'http://schemas.microsoft.com/office/word/2010/wordml';

    private const string DRAWING_NAMESPACE = 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing';

    /** The elements that make up the text of a container. The others are properties and range markup. */
    private const array BLOCK_LEVEL = ['p', 'tbl', 'sdt', 'customXml', 'altChunk'];

    /** Ranges with a start and an end element that can be in different paragraphs. */
    private const array RANGES = ['bookmark', 'commentRange'];

    /** Run content that takes no space, so a Placeholder can continue after it. */
    private const array INVISIBLE = ['rPr', 'delText', 'lastRenderedPageBreak'];

    public private(set) bool $changed = false;

    private readonly XPath $xpath;

    private function __construct(private readonly XMLDocument $document)
    {
        $this->xpath = new XPath($document);
        $this->xpath->registerNamespace('w', self::WORD_NAMESPACE);
        $this->xpath->registerNamespace('w14', self::WORD_2010_NAMESPACE);
        $this->xpath->registerNamespace('wp', self::DRAWING_NAMESPACE);
    }

    /**
     * @throws InvalidTemplate if the XML is malformed, has a DOCTYPE or is not Transitional WordprocessingML
     */
    public static function fromXml(string $xml): self
    {
        $document = self::parse($xml);

        // Strict documents have the same content type and differ only in their namespace.
        if ($document->documentElement?->namespaceURI !== self::WORD_NAMESPACE) {
            throw new InvalidTemplate('The template has a part that is not Transitional WordprocessingML.');
        }

        return new self($document);
    }

    /**
     * @throws InvalidTemplate if the XML is malformed or has a DOCTYPE
     */
    public static function parse(string $xml): XMLDocument
    {
        try {
            $document = XMLDocument::createFromString($xml, LIBXML_NOERROR | LIBXML_NOWARNING);
        } catch (Throwable $exception) {
            throw new InvalidTemplate('The template has a part that is not well-formed XML.', previous: $exception);
        }

        if ($document->doctype !== null) {
            throw new InvalidTemplate('The template has a part with a DOCTYPE, which is not allowed.');
        }

        return $document;
    }

    public function toXml(): string
    {
        return (string) $this->document->saveXml();
    }

    /**
     * @param string $value valid XML characters only, with "\n" for a line break and "\t" for a tab
     */
    public function setText(string $name, string $value): void
    {
        $placeholder = '${' . $name . '}';
        $openings = null;

        foreach ($this->paragraphs() as $paragraph) {
            [$text, $textElements] = $this->read($paragraph);

            // Finding the Blocks reads every paragraph, so it waits until one can be an opening marker.
            if (trim($text, ' ') === $placeholder) {
                $openings ??= array_column($this->blocks($name), 0);

                if (in_array($paragraph, $openings, true)) {
                    continue;
                }
            }

            $this->replaceAll($text, $textElements, $placeholder, $value);
        }
    }

    /**
     * @param int<0, max> $count
     */
    public function cloneBlock(string $name, int $count, bool $indexed): void
    {
        foreach ($this->blocks($name) as [$opening, $closing]) {
            $this->replaceBlock($opening, $closing, $count, $indexed);
            $this->changed = true;
        }
    }

    /**
     * @return list<array{Element, Element}> the marker paragraphs of each complete Block, inner Blocks first
     */
    private function blocks(string $name): array
    {
        // Most documents have few Blocks or none, and this is much faster than reading every paragraph.
        if ($this->paragraphs('[contains(., "/")]') === []) {
            return [];
        }

        $blocks = [];
        $openings = [];

        foreach ($this->paragraphs() as $paragraph) {
            $text = trim($this->read($paragraph)[0], ' ');

            if ($text === '${' . $name . '}') {
                $openings[] = $paragraph;
            } elseif ($text === '${/' . $name . '}') {
                $opening = array_find_key(
                    array_reverse($openings, true),
                    static fn (Element $opening): bool => $opening->parentNode === $paragraph->parentNode,
                );

                if ($opening !== null) {
                    $blocks[] = [$openings[$opening], $paragraph];
                    unset($openings[$opening]);
                }
            }
        }

        return $blocks;
    }

    /**
     * @param int<0, max> $count
     */
    private function replaceBlock(Element $opening, Element $closing, int $count, bool $indexed): void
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
            $joint = $this->createElement($closing, 'p');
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

            foreach ($this->elements('descendant-or-self::*[@w14:paraId or @w14:textId]', $node) as $element) {
                $element->removeAttributeNS(self::WORD_2010_NAMESPACE, 'paraId');
                $element->removeAttributeNS(self::WORD_2010_NAMESPACE, 'textId');
            }

            foreach ($this->elements('descendant::wp:docPr', $node) as $element) {
                $element->setAttribute('id', (string) ++$drawingId);
            }

            // Last, because it can remove the node itself.
            foreach ($this->elements("descendant-or-self::*[$once]", $node) as $element) {
                $element->remove();
            }
        }

        return $drawingId;
    }

    private function highestDrawingId(): int
    {
        return max([0, ...array_map(
            static fn (Element $element): int => (int) $element->getAttribute('id'),
            $this->elements('//wp:docPr'),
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
            foreach ($node instanceof Element ? $this->paragraphs(context: $node) : [] as $paragraph) {
                [$text, $textElements] = $this->read($paragraph);
                preg_match_all('~\$\{/?' . self::NAME_PATTERN . '\K\}~u', $text, $braces, PREG_OFFSET_CAPTURE);

                // From last to first, so that the remaining offsets stay correct.
                foreach (array_reverse($braces[0]) as [, $offset]) {
                    $start = self::startOf($textElements, $offset);
                    $element = $textElements[$start];
                    $this->setContent(
                        $element,
                        substr_replace($element->textContent ?? '', $index, $offset - $start, 0),
                    );
                }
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

        if (!$isNeeded && $this->elements('w:pPr/w:sectPr', $paragraph) === []) {
            $paragraph->remove();

            return;
        }

        // An empty list item would still show its bullet or number.
        foreach ($this->elements('*[not(self::w:pPr)] | w:pPr/w:numPr', $paragraph) as $element) {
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
                foreach ($node instanceof Element ? $this->elements($expression, $node) : [] as $element) {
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

            foreach ($this->elements("//w:{$kind}Start | //w:{$kind}End") as $element) {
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
        return (string) $element->getAttributeNS(self::WORD_NAMESPACE, 'id');
    }

    /**
     * @param array<int, Element> $textElements
     */
    private function replaceAll(string $text, array $textElements, string $placeholder, string $value): void
    {
        $offsets = [];
        $offset = strpos($text, $placeholder);

        while ($offset !== false) {
            $offsets[] = $offset;
            $offset = strpos($text, $placeholder, $offset + strlen($placeholder));
        }

        // From last to first, so that the offsets of the remaining occurrences stay correct.
        foreach (array_reverse($offsets) as $offset) {
            $this->replace($textElements, $offset, $offset + strlen($placeholder), $value);
            $this->changed = true;
        }
    }

    /**
     * @return array{string, array<int, Element>} the text, and its w:t elements by the offset at which they start
     */
    private function read(Element $paragraph): array
    {
        $text = '';
        $textElements = [];
        $runContent = './/w:r[not(ancestor::w:txbxContent or ancestor::w:del or ancestor::w:moveFrom)]/*';

        foreach ($this->elements($runContent, $paragraph) as $element) {
            if ($element->namespaceURI === self::WORD_NAMESPACE && $element->localName === 't') {
                if ($element->textContent !== '') {
                    $textElements[strlen($text)] = $element;
                    $text .= $element->textContent;
                }
            } elseif (!in_array($element->localName, self::INVISIBLE, true)) {
                // Tabs, breaks, images and the like: stops a Placeholder from being found across them.
                $text .= "\n";
            }
        }

        return [$text, $textElements];
    }

    /**
     * @param array<int, Element> $textElements
     * @return int the offset at which the element that contains $offset starts
     */
    private static function startOf(array $textElements, int $offset): int
    {
        return max(array_filter(array_keys($textElements), static fn (int $at): bool => $at <= $offset) ?: [0]);
    }

    /**
     * @param array<int, Element> $textElements
     */
    private function replace(array $textElements, int $start, int $end, string $value): void
    {
        $first = self::startOf($textElements, $start);
        $last = self::startOf($textElements, $end - 1);

        $element = $textElements[$first];
        $before = substr($element->textContent ?? '', 0, $start - $first);
        $after = substr($textElements[$last]->textContent ?? '', $end - $last);

        foreach ($textElements as $at => $covered) {
            if ($at > $first && $at <= $last) {
                $this->setContent($covered, $at === $last ? $after : '');
            }
        }

        $this->insert($element, $before, $value, $first === $last ? $after : '');
    }

    /**
     * Puts the text before the Placeholder, the value and the text after it in the run of $element.
     */
    private function insert(Element $element, string $before, string $value, string $after): void
    {
        $pieces = preg_split('/([\n\t])/', $value, flags: PREG_SPLIT_DELIM_CAPTURE) ?: [''];
        $pieces[0] = $before . $pieces[0];
        $pieces[count($pieces) - 1] .= $after;

        $position = $element;

        foreach (array_slice($pieces, 1) as $index => $piece) {
            $isSeparator = $index % 2 === 0;

            if (!$isSeparator && $piece === '') {
                continue;
            }

            $new = $this->createElement($element, $isSeparator ? ($piece === "\t" ? 'tab' : 'br') : 't');

            if (!$isSeparator) {
                $this->setContent($new, $piece);
            }

            $position->after($new);
            $position = $new;
        }

        // The run stays even when it becomes empty, because its parent may require one.
        $this->setContent($element, $pieces[0], keepRun: true);
    }

    /**
     * Sets the text of a w:t, or removes it when there is none, together with a run left without content.
     */
    private function setContent(Element $element, string $text, bool $keepRun = false): void
    {
        if ($text !== '') {
            $element->textContent = $text;
            $element->setAttributeNS(self::XML_NAMESPACE, 'xml:space', 'preserve');

            return;
        }

        $run = $element->parentElement;
        $element->remove();

        if (!$keepRun && $run !== null && $this->elements('*[not(self::w:rPr)]', $run) === []) {
            $run->remove();
        }
    }

    private function createElement(Element $sibling, string $name): Element
    {
        $prefix = $sibling->prefix === null ? '' : $sibling->prefix . ':';

        return $this->document->createElementNS(self::WORD_NAMESPACE, $prefix . $name);
    }

    /**
     * @return list<Element> the paragraphs, outside text boxes, that can contain a name
     */
    private function paragraphs(string $condition = '', ?Element $context = null): array
    {
        // The condition only skips paragraphs that cannot match, which is much faster than reading their runs.
        $path = 'descendant-or-self::w:p[contains(., "{")][not(ancestor::w:txbxContent)]' . $condition;

        return $this->elements($path, $context ?? $this->document->documentElement);
    }

    /**
     * @return list<Element>
     */
    private function elements(string $expression, ?Element $context = null): array
    {
        $elements = [];

        foreach ($this->xpath->query($expression, $context) as $node) {
            if ($node instanceof Element) {
                $elements[] = $node;
            }
        }

        return $elements;
    }
}
