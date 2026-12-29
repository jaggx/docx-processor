<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor;

use Dom\Element;

/**
 * The text of a paragraph, which Word can spread over any number of runs.
 *
 * It is read once, so an edit makes it out of date: create a new one to edit the paragraph again.
 *
 * @internal
 */
final class ParagraphText
{
    /** A name with an optional Clone index, for use in a regex with the u flag. */
    public const string NAME_PATTERN = '[\p{L}\p{N}_.-]+(?:#\p{N}+)*';

    private const string XML_NAMESPACE = 'http://www.w3.org/XML/1998/namespace';

    /** Run content that takes no space, so a Placeholder can continue after it. */
    private const array INVISIBLE = ['rPr', 'delText', 'lastRenderedPageBreak'];

    private readonly string $text;

    /** @var array<int, Element> the w:t elements by the offset in the text at which they start */
    private readonly array $textElements;

    public function __construct(private readonly WordXml $xml, Element $paragraph)
    {
        [$this->text, $this->textElements] = $this->read($paragraph);
    }

    /**
     * Whether the paragraph has no other text than this, apart from spaces around it.
     */
    public function isOnly(string $text): bool
    {
        return trim($this->text, ' ') === $text;
    }

    /**
     * Replaces every occurrence of the Placeholder, in the formatting of the run in which it starts.
     *
     * @param string $value valid XML characters only, with "\n" for a line break and "\t" for a tab
     * @return bool whether there was an occurrence
     */
    public function replaceAll(string $placeholder, string $value): bool
    {
        $offsets = [];
        $offset = strpos($this->text, $placeholder);

        while ($offset !== false) {
            $offsets[] = $offset;
            $offset = strpos($this->text, $placeholder, $offset + strlen($placeholder));
        }

        // From last to first, so that the offsets of the remaining occurrences stay correct.
        foreach (array_reverse($offsets) as $offset) {
            $this->replace($offset, $offset + strlen($placeholder), $value);
        }

        return $offsets !== [];
    }

    /**
     * Appends a Clone index to every name, Block markers included.
     */
    public function appendIndex(string $index): void
    {
        preg_match_all('~\$\{/?' . self::NAME_PATTERN . '\K\}~u', $this->text, $braces, PREG_OFFSET_CAPTURE);

        // From last to first, so that the remaining offsets stay correct.
        foreach (array_reverse($braces[0]) as [, $offset]) {
            $start = $this->startOf($offset);
            $element = $this->textElements[$start];
            $this->setContent($element, substr_replace($element->textContent ?? '', $index, $offset - $start, 0));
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

        foreach ($this->xml->elements($runContent, $paragraph) as $element) {
            if ($element->namespaceURI === WordXml::WORD_NAMESPACE && $element->localName === 't') {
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
     * @return int the offset at which the element that contains $offset starts
     */
    private function startOf(int $offset): int
    {
        return max(array_filter(array_keys($this->textElements), static fn (int $at): bool => $at <= $offset) ?: [0]);
    }

    private function replace(int $start, int $end, string $value): void
    {
        $first = $this->startOf($start);
        $last = $this->startOf($end - 1);

        $element = $this->textElements[$first];
        $before = substr($element->textContent ?? '', 0, $start - $first);
        $after = substr($this->textElements[$last]->textContent ?? '', $end - $last);

        foreach ($this->textElements as $at => $covered) {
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

            $new = $this->xml->createElement($element, $isSeparator ? ($piece === "\t" ? 'tab' : 'br') : 't');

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

        if (!$keepRun && $run !== null && $this->xml->elements('*[not(self::w:rPr)]', $run) === []) {
            $run->remove();
        }
    }
}
