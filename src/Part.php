<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor;

use Dom\Element;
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
    private const string WORD_NAMESPACE = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private const string XML_NAMESPACE = 'http://www.w3.org/XML/1998/namespace';

    /** Run content that takes no space, so a Placeholder can continue after it. */
    private const array INVISIBLE = ['rPr', 'delText', 'lastRenderedPageBreak'];

    public private(set) bool $changed = false;

    private readonly XPath $xpath;

    private function __construct(private readonly XMLDocument $document)
    {
        $this->xpath = new XPath($document);
        $this->xpath->registerNamespace('w', self::WORD_NAMESPACE);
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
        // The condition only skips paragraphs that cannot match, which is much faster than reading their runs.
        foreach ($this->elements('//w:p[contains(., "{")][not(ancestor::w:txbxContent)]') as $paragraph) {
            $this->setTextInParagraph($paragraph, '${' . $name . '}', $value);
        }
    }

    private function setTextInParagraph(Element $paragraph, string $placeholder, string $value): void
    {
        $text = '';
        /** @var array<int, Element> $textElements by the offset at which their text starts */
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
     * @param array<int, Element> $textElements
     */
    private function replace(array $textElements, int $start, int $end, string $value): void
    {
        $starts = array_keys($textElements);
        $first = max(array_filter($starts, static fn (int $at): bool => $at <= $start) ?: [0]);
        $last = max(array_filter($starts, static fn (int $at): bool => $at < $end) ?: [0]);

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
