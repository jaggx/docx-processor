<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Document;

use Closure;
use Dom\Element;
use Jaggx\DocxProcessor\Content\Image;
use Jaggx\DocxProcessor\Internal\Image\ImageFile;
use Jaggx\DocxProcessor\Internal\Image\Images;
use Jaggx\DocxProcessor\Internal\Text\Links;
use Jaggx\DocxProcessor\Internal\Text\ParagraphSplitter;
use Jaggx\DocxProcessor\Internal\Text\ParagraphText;
use Jaggx\DocxProcessor\Internal\Text\Runs;
use Jaggx\DocxProcessor\Internal\Text\Syntax;
use Jaggx\DocxProcessor\Internal\Text\TextPiece;

/**
 * An XML part of the document that can contain Placeholders: the main document, a header or a footer.
 *
 * @internal
 */
final class Part
{
    public private(set) bool $changed = false;

    private readonly Runs $runs;

    private readonly Blocks $blocks;

    private readonly ParagraphSplitter $splitter;

    public function __construct(
        private readonly WordXml $xml,
        private readonly Syntax $syntax,
        private readonly Images $images,
        private readonly Links $links,
    ) {
        $this->runs = new Runs($xml, $links);
        $this->splitter = new ParagraphSplitter($xml, $this->runs);
        $this->blocks = new Blocks($xml, $syntax, $this->runs, $this->splitter);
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
                $this->splitter->separateLinks($paragraph);
                $this->splitter->split($paragraph, $breaks);
                $this->changed = true;
            }
        }
    }

    /**
     * Replaces the Placeholders with content that cannot be inside a paragraph.
     *
     * @param array<Closure(WordXml, Runs): InsertedContent> $createContents by name
     */
    public function insert(array $createContents): void
    {
        $contents = array_map(
            fn (Closure $createContent): InsertedContent => $createContent($this->xml, $this->runs),
            $createContents,
        );

        foreach ($this->fillableParagraphs($contents) as $paragraph => $text) {
            if ($this->splitter->insert($paragraph, $text->isolate($contents))) {
                $this->changed = true;
            }
        }
    }

    /**
     * @param array<Image> $images the images by name
     */
    public function setImages(array $images): void
    {
        foreach ($this->fillableParagraphs($images) as $paragraph => $text) {
            foreach ($text->isolate($images) as [$run, $image]) {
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
     * @return array<string, string> the addresses of the links that were added and are still in the document, by
     *     relationship ID
     */
    public function links(): array
    {
        return $this->links->used();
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
        if ($values === []) {
            return;
        }

        $openings = null;

        foreach ($this->xml->paragraphs([$this->syntax->character]) as $paragraph) {
            $text = new ParagraphText($this->xml, $this->syntax, $this->runs, $paragraph);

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
