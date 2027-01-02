<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Text;

use Dom\Element;
use Jaggx\DocxProcessor\Internal\Document\WordXml;

/**
 * Reads the paragraphs of a part that can contain Placeholders or Block markers.
 *
 * @internal
 */
final readonly class Paragraphs
{
    public function __construct(private WordXml $xml, private Syntax $syntax, private Runs $runs)
    {
    }

    /**
     * Each text is read when it is its turn, so the paragraphs before it can be edited in the meantime.
     *
     * @param Element|null $context the element to search, itself included, or null for the whole part
     * @return iterable<Element, ParagraphText> the text by paragraph, in the order of the document
     */
    public function withNames(?Element $context = null): iterable
    {
        foreach ($this->xml->paragraphs([$this->syntax->character], $context) as $paragraph) {
            yield $paragraph => $this->read($paragraph);
        }
    }

    public function read(Element $paragraph): ParagraphText
    {
        return new ParagraphText($this->xml, $this->syntax, $this->runs, $paragraph);
    }

    /**
     * Whether there can be a closing Block marker, which is much faster to find out than reading every paragraph.
     */
    public function canHaveBlocks(): bool
    {
        return $this->xml->paragraphs([$this->syntax->character, $this->syntax->closingBlockCharacter]) !== [];
    }
}
