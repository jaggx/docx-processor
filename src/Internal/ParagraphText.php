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
    private const string NAME_PATTERN = '[\p{L}\p{N}_.-]+(?:#\p{N}+)*';

    /** Run content that takes no space, so a Placeholder can continue after it. */
    private const array INVISIBLE = ['rPr', 'delText', 'lastRenderedPageBreak'];

    private readonly string $text;

    /** @var array<int, Element> the w:t elements by the offset in the text at which they start */
    private readonly array $textElements;

    private readonly Runs $runs;

    public function __construct(private readonly WordXml $xml, Element $paragraph)
    {
        $this->runs = new Runs($xml);
        [$this->text, $this->textElements] = $this->read($paragraph);
    }

    /**
     * The name in a paragraph with a single Placeholder or Block marker and no other text, apart from spaces around it.
     *
     * @return array{string, bool}|null the name, and whether it is in a closing marker
     */
    public function onlyName(): ?array
    {
        $isMatch = preg_match('~^ *\$\{(/?)(' . self::NAME_PATTERN . ')\} *$~Du', $this->text, $match) === 1;

        return $isMatch ? [$match[2], $match[1] !== ''] : null;
    }

    /**
     * @return list<string> the name of each Placeholder, in the order of the text
     */
    public function names(): array
    {
        return array_reverse(array_column($this->placeholders(), 0));
    }

    /**
     * Replaces every Placeholder that has a value. The pieces start from the formatting of the run in which it starts.
     *
     * @param array<list<TextPiece>> $values the pieces of each value, by name
     * @return bool whether there was such a Placeholder
     */
    public function replaceAll(array $values): bool
    {
        $isChanged = false;

        foreach ($this->placeholders() as [$name, $start, $end]) {
            if (isset($values[$name])) {
                $pieces = array_filter($values[$name], static fn (TextPiece $piece): bool => $piece->text !== '');
                $this->replace($start, $end, array_values($pieces));
                $isChanged = true;
            }
        }

        return $isChanged;
    }

    /**
     * Replaces every Placeholder with this name with a run that has its formatting and no content.
     *
     * @return list<Element> the runs, in the order of the document
     */
    public function isolate(string $name): array
    {
        $runs = [];

        foreach ($this->placeholders() as [$found, $start, $end]) {
            if ($found === $name) {
                [$element, $before, $after] = $this->cut($start, $end);
                $runs = [...$this->insertRuns($element, $before, [new TextPiece('')], $after), ...$runs];
            }
        }

        return $runs;
    }

    /**
     * Appends a Clone index to every name, Block markers included.
     */
    public function appendIndex(string $index): void
    {
        preg_match_all('~\$\{/?' . self::NAME_PATTERN . '\K\}~u', $this->text, $braces, PREG_OFFSET_CAPTURE);

        foreach (array_reverse($braces[0]) as [, $offset]) {
            $start = $this->startOf($offset);
            $element = $this->textElements[$start];
            $this->runs->setContent($element, substr_replace($element->textContent ?? '', $index, $offset - $start, 0));
        }
    }

    /**
     * @return list<array{string, int, int}> the name, start and end of each Placeholder, from last to first, so that
     *     the offsets of the remaining Placeholders stay correct during an edit
     */
    private function placeholders(): array
    {
        $pattern = '~\$\{(' . self::NAME_PATTERN . ')\}~u';
        preg_match_all($pattern, $this->text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        return array_map(
            static fn (array $match): array => [$match[1][0], $match[0][1], $match[0][1] + strlen($match[0][0])],
            array_reverse($matches),
        );
    }

    /**
     * @return array{string, array<int, Element>} the text, and its w:t elements by the offset at which they start
     */
    private function read(Element $paragraph): array
    {
        $text = '';
        $textElements = [];

        foreach ($this->xml->runContent($paragraph) as $element) {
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
        [$element, $before, $after] = $this->cut($start, $end);

        if (count($pieces) > 1 || ($pieces[0]->properties ?? []) !== []) {
            $this->insertRuns($element, $before, $pieces, $after);
        } else {
            $this->runs->insert($element, $before, $pieces[0]->text ?? '', $after);
        }
    }

    /**
     * Removes the text from the elements after the one in which it starts.
     *
     * @return array{Element, string, string} the element in which it starts, and the text to keep before and after
     */
    private function cut(int $start, int $end): array
    {
        $first = $this->startOf($start);
        $last = $this->startOf($end - 1);

        $element = $this->textElements[$first];
        $before = substr($element->textContent ?? '', 0, $start - $first);
        $after = substr($this->textElements[$last]->textContent ?? '', $end - $last);

        foreach ($this->textElements as $at => $covered) {
            if ($at > $first && $at <= $last) {
                $this->runs->setContent($covered, $at === $last ? $after : '');
            }
        }

        return [$element, $before, $first === $last ? $after : ''];
    }

    /**
     * Splits the run of $element at the Placeholder and puts a run for each piece in between.
     *
     * @param list<TextPiece> $pieces
     * @return list<Element> the runs of the pieces
     */
    private function insertRuns(Element $element, string $before, array $pieces, string $after): array
    {
        $run = $element->parentElement;

        if ($run === null) {
            return [];
        }

        $rest = $this->runs->copyWithoutContent($run);

        if ($after !== '') {
            $this->runs->setContent($this->runs->appendText($rest), $after);
        }

        while ($element->nextSibling !== null) {
            $rest->append($element->nextSibling);
        }

        if ($this->runs->hasContent($rest)) {
            $run->after($rest);
        }

        $new = array_map(fn (TextPiece $piece): Element => $this->runs->create($run, $piece), $pieces);
        $run->after(...$new);

        $this->runs->setContent($element, $before);

        return $new;
    }
}
