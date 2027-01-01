<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal;

use Closure;
use Dom\Element;
use Jaggx\DocxProcessor\Image;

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

    public function __construct(private readonly WordXml $xml, private readonly Images $images)
    {
        $this->blocks = new Blocks($xml);
        $this->splitter = new ParagraphSplitter($xml);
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
     * @param array<non-empty-list<list<TextPiece>>> $values the paragraphs of each value, by name
     */
    public function setText(array $values): void
    {
        foreach ($this->fillableParagraphs($values) as $paragraph => $text) {
            $breaks = $text->replaceAll($values);

            if ($breaks !== null) {
                $this->splitter->split($paragraph, $breaks);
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

    public function setImage(string $name, Image $image): void
    {
        foreach ($this->fillableParagraphs([$name => $image]) as $paragraph => $text) {
            foreach ($text->isolate($name) as $run) {
                $this->images->insert($paragraph, $run, $image);
                $this->changed = true;
            }
        }
    }

    /**
     * @return array<string, ImageFile> the images that were set and are still in the document, by relationship ID
     */
    public function images(): array
    {
        return $this->images->used();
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
     * @return iterable<Element, ParagraphText> the text by paragraph, where the opening markers with these
     *     names are ignored
     */
    private function fillableParagraphs(?array $values = null): iterable
    {
        $openings = null;

        foreach ($this->xml->paragraphs() as $paragraph) {
            $text = new ParagraphText($this->xml, $paragraph);

            foreach ($text->loneNames() as $segment => [$name, $isClosing]) {
                // Finding the Blocks reads every paragraph, so it waits until one can have an opening marker.
                if (!$isClosing && ($values === null || isset($values[$name]))) {
                    $openings ??= $this->blocks->openings();

                    if (in_array([$paragraph, $segment], $openings, true)) {
                        $text->ignoreSegment($segment);
                    }
                }
            }

            yield $paragraph => $text;
        }
    }
}
