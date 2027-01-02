<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Text;

use Dom\Element;
use Jaggx\DocxProcessor\Internal\Document\WordXml;

/**
 * Creates runs and edits their content.
 *
 * @internal
 */
final class Runs
{
    private const string XML_NAMESPACE = 'http://www.w3.org/XML/1998/namespace';

    public function __construct(private readonly WordXml $xml, private readonly Links $links)
    {
    }

    /**
     * Creates a run with the formatting of $run, apart from what the piece overrides, or a link with such a run.
     */
    public function create(Element $run, TextPiece $piece): Element
    {
        $new = $this->copyWithoutContent($run);
        $this->setProperties($new, $piece->properties);
        $this->insert($this->appendText($new), '', $piece->text, '');

        return $piece->link === null ? $new : $this->links->create($new, $piece->link);
    }

    /**
     * Adds the pieces to a new paragraph, in the formatting of $run.
     *
     * @param list<TextPiece> $pieces
     */
    public function fill(Element $paragraph, Element $run, array $pieces): void
    {
        // The paragraph mark gives a bullet or number its formatting, and an empty paragraph its height.
        foreach ($this->xml->elements('w:rPr[*]', $run) as $format) {
            $this->xml->insertInOrder($this->xml->properties($paragraph, 'pPr'), $format->cloneNode(true));
        }

        $this->xml->remove('w:pPr/w:rPr/w:rPrChange', $paragraph);

        foreach ($pieces as $piece) {
            if ($piece->text !== '') {
                $paragraph->append($this->create($run, $piece));
            }
        }
    }

    public function copyWithoutContent(Element $run): Element
    {
        $copy = $this->xml->createElement('r');

        foreach ($this->xml->elements('w:rPr', $run) as $properties) {
            $copy->append($properties->cloneNode(true));
        }

        return $copy;
    }

    public function appendText(Element $run): Element
    {
        $element = $this->xml->createElement('t');
        $run->append($element);

        return $element;
    }

    /**
     * Puts the text in place of the content of a w:t, with elements for the breaks and tabs in $value.
     */
    public function insert(Element $element, string $before, string $value, string $after): void
    {
        $pieces = preg_split('/([\n\t\f])/', $value, flags: PREG_SPLIT_DELIM_CAPTURE) ?: [''];
        $pieces[0] = $before . $pieces[0];
        $pieces[count($pieces) - 1] .= $after;

        $position = $element;

        foreach (array_slice($pieces, 1) as $index => $piece) {
            $isSeparator = $index % 2 === 0;

            if (!$isSeparator && $piece === '') {
                continue;
            }

            $new = match (true) {
                !$isSeparator => $this->xml->createElement('t'),
                $piece === "\t" => $this->xml->createElement('tab'),
                $piece === "\f" => $this->xml->createElement('br', ['type' => 'page']),
                default => $this->xml->createElement('br'),
            };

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
    public function setContent(Element $element, string $text, bool $keepRun = false): void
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

    public function hasContent(Element $run): bool
    {
        return $this->xml->elements('*[not(self::w:rPr)]', $run) !== [];
    }

    /**
     * @param array<string, string|null> $values the w:val of each property, or null for none, by element name
     */
    private function setProperties(Element $run, array $values): void
    {
        if ($values === []) {
            return;
        }

        $properties = $this->xml->properties($run, 'rPr');

        foreach ($values as $name => $value) {
            $this->xml->remove('w:' . $name, $properties);
            $new = $this->xml->createElement($name, $value === null ? [] : ['val' => $value]);
            $this->xml->insertInOrder($properties, $new);
        }
    }
}
