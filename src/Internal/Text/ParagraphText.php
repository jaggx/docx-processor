<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Text;

use Dom\Element;
use Jaggx\DocxProcessor\Internal\Document\WordXml;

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

    /** Stands for a page or column break in the text, and cannot occur in XML itself. */
    private const string PAGE_BREAK = "\f";

    private readonly string $text;

    /** @var array<int, Element> the w:t elements by the offset in the text at which they start */
    private readonly array $textElements;

    /** @var list<Element> the page and column breaks, which divide the text into segments */
    private readonly array $pageBreaks;

    /** @var array<int, true> the segments with a name that is not a Placeholder */
    private array $ignoredSegments = [];

    private readonly Runs $runs;

    public function __construct(private readonly WordXml $xml, Element $paragraph)
    {
        $this->runs = new Runs($xml);
        [$this->text, $this->textElements, $this->pageBreaks] = $this->read($paragraph);
    }

    /**
     * Finds each Placeholder or Block marker with no other text in its segment, apart from spaces around it.
     *
     * @return array<int, array{string, bool}> the name, and whether it is in a closing marker, by segment
     */
    public function loneNames(): array
    {
        $names = [];

        foreach (explode(self::PAGE_BREAK, $this->text) as $segment => $text) {
            if (preg_match('~^ *\$\{(/?)(' . self::NAME_PATTERN . ')\} *$~Du', $text, $match) === 1) {
                $names[$segment] = [$match[2], $match[1] !== ''];
            }
        }

        return $names;
    }

    /**
     * Leaves the name in this segment out of the Placeholders.
     */
    public function ignoreSegment(int $segment): void
    {
        $this->ignoredSegments[$segment] = true;
    }

    /**
     * Marks where the paragraph must be split to separate the segments from the breaks around them.
     *
     * @param list<int> $segments in the order of the text
     * @return list<Element> new elements without content, in the order of the document
     */
    public function separate(array $segments): array
    {
        $places = [];

        foreach ($segments as $segment) {
            if (isset($this->pageBreaks[$segment - 1])) {
                $places[] = $place = $this->xml->createElement('t');
                $this->pageBreaks[$segment - 1]->after($place);
            }

            if (isset($this->pageBreaks[$segment])) {
                $places[] = $place = $this->xml->createElement('t');
                $this->pageBreaks[$segment]->before($place);
            }
        }

        return $places;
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
     * @param array<non-empty-list<list<TextPiece>>> $values the paragraphs of each value, by name
     * @return list<Element>|null the runs without content where a new paragraph must start, in the order of the
     *     document, or null if there was no such Placeholder
     */
    public function replaceAll(array $values): ?array
    {
        $breaks = null;

        foreach ($this->placeholders() as [$name, $start, $end]) {
            if (isset($values[$name])) {
                $breaks = [...$this->replace($start, $end, $values[$name]), ...$breaks ?? []];
            }
        }

        return $breaks;
    }

    /**
     * Replaces every Placeholder that has a value with a run that has its formatting and no content.
     *
     * @template T of object
     * @param array<T> $values the values by name
     * @return list<array{Element, T}> each run with its value, in the order of the document
     */
    public function isolate(array $values): array
    {
        $places = [];

        foreach ($this->placeholders() as [$name, $start, $end]) {
            if (isset($values[$name])) {
                [$element, $before, $after] = $this->cut($start, $end);

                foreach ($this->insertRuns($element, $before, [TextPiece::create('')], $after) as $run) {
                    $places[] = [$run, $values[$name]];
                }
            }
        }

        return array_reverse($places);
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

        $placeholders = array_map(
            static fn (array $match): array => [$match[1][0], $match[0][1], $match[0][1] + strlen($match[0][0])],
            array_reverse($matches),
        );

        return $this->ignoredSegments === [] ? $placeholders : array_values(array_filter(
            $placeholders,
            fn (array $placeholder): bool => !isset(
                $this->ignoredSegments[substr_count($this->text, self::PAGE_BREAK, 0, $placeholder[1])],
            ),
        ));
    }

    /**
     * @return array{string, array<int, Element>, list<Element>} the text, its w:t elements by the offset at which they
     *     start, and the page and column breaks
     */
    private function read(Element $paragraph): array
    {
        $text = '';
        $textElements = [];
        $pageBreaks = [];

        foreach ($this->xml->runContent($paragraph) as $element) {
            if ($element->namespaceURI === WordXml::WORD_NAMESPACE && $element->localName === 't') {
                if ($element->textContent !== '') {
                    $textElements[strlen($text)] = $element;
                    $text .= $element->textContent;
                }
            } elseif (
                $element->localName === 'br'
                && in_array(WordXml::attribute($element, 'type'), ['page', 'column'], true)
            ) {
                $pageBreaks[] = $element;
                $text .= self::PAGE_BREAK;
            } elseif (!in_array($element->localName, self::INVISIBLE, true)) {
                // Tabs, line breaks, images and the like: stops a Placeholder from being found across them.
                $text .= "\n";
            }
        }

        return [$text, $textElements, $pageBreaks];
    }

    /**
     * @return int the offset at which the element that contains $offset starts
     */
    private function startOf(int $offset): int
    {
        return max(array_filter(array_keys($this->textElements), static fn (int $at): bool => $at <= $offset) ?: [0]);
    }

    /**
     * @param non-empty-list<list<TextPiece>> $paragraphs
     * @return list<Element> the runs without content where a new paragraph must start
     */
    private function replace(int $start, int $end, array $paragraphs): array
    {
        [$element, $before, $after] = $this->cut($start, $end);
        $pieces = [];
        $breaks = [];

        foreach ($paragraphs as $index => $paragraph) {
            if ($index > 0) {
                $breaks[count($pieces)] = true;
                $pieces[] = TextPiece::create('');
            }

            foreach ($paragraph as $piece) {
                if ($piece->text !== '') {
                    $pieces[] = $piece;
                }
            }
        }

        if ($breaks !== [] || count($pieces) > 1 || ($pieces[0]->properties ?? []) !== []) {
            $runs = $this->insertRuns($element, $before, $pieces, $after);

            return array_values(array_intersect_key($runs, $breaks));
        }

        $this->runs->insert($element, $before, $pieces[0]->text ?? '', $after);

        return [];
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
