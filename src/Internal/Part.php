<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal;

use Closure;
use Dom\Element;
use Jaggx\DocxProcessor\Exception\InvalidTemplate;
use Jaggx\DocxProcessor\Table;

/**
 * An XML part of the document that can contain Placeholders: the main document, a header or a footer.
 *
 * @internal
 */
final class Part
{
    public private(set) bool $changed = false;

    private readonly Blocks $blocks;

    private readonly Lists $lists;

    private readonly Tables $tables;

    private function __construct(private readonly WordXml $xml)
    {
        $this->blocks = new Blocks($xml);
        $this->lists = new Lists($xml);
        $this->tables = new Tables($xml);
    }

    /**
     * @throws InvalidTemplate if the XML is malformed, has a DOCTYPE or is not Transitional WordprocessingML
     */
    public static function fromXml(string $xml): self
    {
        return new self(WordXml::fromString($xml));
    }

    public function toXml(): string
    {
        return $this->xml->toString();
    }

    /**
     * @param array<list<TextPiece>> $values the pieces of each value, by name
     */
    public function setText(array $values): void
    {
        foreach ($this->fillableParagraphs($values) as $text) {
            if ($text->replaceAll($values)) {
                $this->changed = true;
            }
        }
    }

    /**
     * @param non-empty-list<list<TextPiece>> $items
     * @param Closure(): int $numId gives the numId for each list that is inserted
     */
    public function insertList(string $name, array $items, Closure $numId): void
    {
        foreach ($this->fillableParagraphs([$name => $items]) as $paragraph => $text) {
            if ($this->lists->insert($paragraph, $text->isolate($name), $items, $numId)) {
                $this->changed = true;
            }
        }
    }

    /**
     * @param string|null $styleId the ID of the table style, or null for the default look
     */
    public function insertTable(string $name, Table $table, TableLayout $layout, ?string $styleId): void
    {
        foreach ($this->fillableParagraphs([$name => $table]) as $paragraph => $text) {
            if ($this->tables->insert($paragraph, $text->isolate($name), $table, $layout, $styleId)) {
                $this->changed = true;
            }
        }
    }

    /**
     * @param int<0, max> $count
     */
    public function cloneBlock(string $name, int $count, bool $indexed): void
    {
        if ($this->blocks->clone($name, $count, $indexed)) {
            $this->changed = true;
        }
    }

    /**
     * @param array<mixed> $values the values by name
     * @return iterable<Element, ParagraphText> the text by paragraph, without the opening markers with these names
     */
    private function fillableParagraphs(array $values): iterable
    {
        $openings = null;

        foreach ($this->xml->paragraphs() as $paragraph) {
            $text = new ParagraphText($this->xml, $paragraph);
            $name = $text->onlyName();

            // Finding the Blocks reads every paragraph, so it waits until one can be an opening marker.
            if ($name !== null && isset($values[$name])) {
                $openings ??= $this->blocks->openings();

                if (in_array($paragraph, $openings, true)) {
                    continue;
                }
            }

            yield $paragraph => $text;
        }
    }
}
