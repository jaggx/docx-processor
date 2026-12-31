<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal;

use Closure;
use Dom\Element;
use Jaggx\DocxProcessor\Exception\InvalidTemplate;

/**
 * An XML part of the document that can contain Placeholders: the main document, a header or a footer.
 *
 * @internal
 */
final class Part
{
    public private(set) bool $changed = false;

    private readonly Blocks $blocks;

    private readonly ParagraphSplitter $splitter;

    private function __construct(private readonly WordXml $xml)
    {
        $this->blocks = new Blocks($xml);
        $this->splitter = new ParagraphSplitter($xml);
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
     * @return list<string> the name of each Placeholder, in the order of the document
     */
    public function placeholders(): array
    {
        $names = [];

        foreach ($this->fillableParagraphs() as $text) {
            array_push($names, ...$text->names());
        }

        return $names;
    }

    /**
     * @return list<string> the name of each Block, in the order of the document
     */
    public function blocks(): array
    {
        return $this->blocks->names();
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
     * Replaces every Placeholder with this name with content that cannot be inside a paragraph.
     *
     * @param Closure(WordXml): BlockContent $createContent
     */
    public function insert(string $name, Closure $createContent): void
    {
        $content = $createContent($this->xml);

        foreach ($this->fillableParagraphs([$name => $content]) as $paragraph => $text) {
            if ($this->splitter->insert($paragraph, $text->isolate($name), $content)) {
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
     * @param array<mixed>|null $values the values by name, or null for all names
     * @return iterable<Element, ParagraphText> the text by paragraph, without the opening markers with these names
     */
    private function fillableParagraphs(?array $values = null): iterable
    {
        $openings = null;

        foreach ($this->xml->paragraphs() as $paragraph) {
            $text = new ParagraphText($this->xml, $paragraph);
            [$name, $isClosing] = $text->onlyName() ?? [null, false];

            // Finding the Blocks reads every paragraph, so it waits until one can be an opening marker.
            if ($name !== null && !$isClosing && ($values === null || isset($values[$name]))) {
                $openings ??= $this->blocks->openings();

                if (in_array($paragraph, $openings, true)) {
                    continue;
                }
            }

            yield $paragraph => $text;
        }
    }
}
