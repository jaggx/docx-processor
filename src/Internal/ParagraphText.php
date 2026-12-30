<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal;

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

    /** The run properties that come before the last one a TextPiece can set, in the order the schema requires. */
    private const array PROPERTY_ORDER = [
        'rStyle', 'rFonts', 'b', 'bCs', 'i', 'iCs', 'caps', 'smallCaps', 'strike', 'dstrike', 'outline', 'shadow',
        'emboss', 'imprint', 'noProof', 'snapToGrid', 'vanish', 'webHidden', 'color', 'spacing', 'w', 'kern',
        'position', 'sz', 'szCs', 'highlight', 'u',
    ];

    private readonly string $text;

    /** @var array<int, Element> the w:t elements by the offset in the text at which they start */
    private readonly array $textElements;

    public function __construct(private readonly WordXml $xml, Element $paragraph)
    {
        [$this->text, $this->textElements] = $this->read($paragraph);
    }

    /**
     * The name in a paragraph with a single Placeholder or Block marker and no other text, apart from spaces around it.
     *
     * @return non-empty-string|null the name, which starts with a slash in a closing marker
     */
    public function onlyName(): ?string
    {
        $isMatch = preg_match('~^ *\$\{(/?' . self::NAME_PATTERN . ')\} *$~Du', $this->text, $match) === 1;

        return $isMatch ? $match[1] : null;
    }

    /**
     * Replaces every Placeholder that has a value. The pieces start from the formatting of the run in which it starts.
     *
     * @param array<list<TextPiece>> $values the pieces of each value, by name
     * @return bool whether there was such a Placeholder
     */
    public function replaceAll(array $values): bool
    {
        $pattern = '~\$\{(' . self::NAME_PATTERN . ')\}~u';
        preg_match_all($pattern, $this->text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $isChanged = false;

        // From last to first, so that the offsets of the remaining Placeholders stay correct.
        foreach (array_reverse($matches) as [[$placeholder, $offset], [$name]]) {
            if (isset($values[$name])) {
                $pieces = array_filter($values[$name], static fn (TextPiece $piece): bool => $piece->text !== '');
                $this->replace($offset, $offset + strlen($placeholder), array_values($pieces));
                $isChanged = true;
            }
        }

        return $isChanged;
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

    /**
     * @param list<TextPiece> $pieces none of them empty
     */
    private function replace(int $start, int $end, array $pieces): void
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

        $after = $first === $last ? $after : '';

        if (count($pieces) > 1 || ($pieces[0]->properties ?? []) !== []) {
            $this->insertRuns($element, $before, $pieces, $after);
        } else {
            $this->insert($element, $before, $pieces[0]->text ?? '', $after);
        }
    }

    /**
     * Splits the run of $element at the Placeholder and puts a run for each piece in between.
     *
     * @param list<TextPiece> $pieces
     */
    private function insertRuns(Element $element, string $before, array $pieces, string $after): void
    {
        $run = $element->parentElement;

        if ($run === null) {
            return;
        }

        $rest = $this->copyWithoutContent($run);

        if ($after !== '') {
            $this->setContent($this->appendText($rest), $after);
        }

        while ($element->nextSibling !== null) {
            $rest->append($element->nextSibling);
        }

        if ($this->hasContent($rest)) {
            $run->after($rest);
        }

        foreach (array_reverse($pieces) as $piece) {
            $new = $this->copyWithoutContent($run);
            $this->setProperties($new, $piece->properties);
            $this->insert($this->appendText($new), '', $piece->text, '');
            $run->after($new);
        }

        $this->setContent($element, $before);
    }

    private function copyWithoutContent(Element $run): Element
    {
        $copy = $this->xml->createElement($run, 'r');

        foreach ($this->xml->elements('w:rPr', $run) as $properties) {
            $copy->append($properties->cloneNode(true));
        }

        return $copy;
    }

    private function appendText(Element $run): Element
    {
        $element = $this->xml->createElement($run, 't');
        $run->append($element);

        return $element;
    }

    /**
     * @param array<string, string|null> $values the w:val of each property, or null for none, by element name
     */
    private function setProperties(Element $run, array $values): void
    {
        if ($values === []) {
            return;
        }

        $properties = $this->xml->elements('w:rPr', $run)[0] ?? null;

        if ($properties === null) {
            $properties = $this->xml->createElement($run, 'rPr');
            $run->prepend($properties);
        }

        foreach ($values as $name => $value) {
            foreach ($this->xml->elements('w:' . $name, $properties) as $existing) {
                $existing->remove();
            }

            $new = $this->xml->createElement($run, $name);

            if ($value !== null) {
                $new->setAttributeNS(WordXml::WORD_NAMESPACE, ($run->prefix ?? 'w') . ':val', $value);
            }

            $earlier = array_slice(self::PROPERTY_ORDER, 0, (int) array_search($name, self::PROPERTY_ORDER, true));
            $next = $properties->firstElementChild;

            while ($next !== null && in_array($next->localName, $earlier, true)) {
                $next = $next->nextElementSibling;
            }

            $properties->insertBefore($new, $next);
        }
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

        if (!$keepRun && $run !== null && !$this->hasContent($run)) {
            $run->remove();
        }
    }

    private function hasContent(Element $run): bool
    {
        return $this->xml->elements('*[not(self::w:rPr)]', $run) !== [];
    }
}
