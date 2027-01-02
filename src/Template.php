<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor;

use Closure;
use Jaggx\DocxProcessor\Content\BulletList;
use Jaggx\DocxProcessor\Content\Cell;
use Jaggx\DocxProcessor\Content\Image;
use Jaggx\DocxProcessor\Content\NumberedList;
use Jaggx\DocxProcessor\Content\RichText;
use Jaggx\DocxProcessor\Content\Table;
use Jaggx\DocxProcessor\Exception\CannotSaveDocument;
use Jaggx\DocxProcessor\Exception\InvalidArgument;
use Jaggx\DocxProcessor\Exception\InvalidTemplate;
use Jaggx\DocxProcessor\Internal\Document\InsertedContent;
use Jaggx\DocxProcessor\Internal\Document\Part;
use Jaggx\DocxProcessor\Internal\Document\Styles;
use Jaggx\DocxProcessor\Internal\Document\WordXml;
use Jaggx\DocxProcessor\Internal\Image\ImageFile;
use Jaggx\DocxProcessor\Internal\Image\Images;
use Jaggx\DocxProcessor\Internal\Image\Sections;
use Jaggx\DocxProcessor\Internal\Image\TextArea;
use Jaggx\DocxProcessor\Internal\Lists\ListContent;
use Jaggx\DocxProcessor\Internal\Lists\Numbering;
use Jaggx\DocxProcessor\Internal\Package\Package;
use Jaggx\DocxProcessor\Internal\Table\TableContent;
use Jaggx\DocxProcessor\Internal\Text\Links;
use Jaggx\DocxProcessor\Internal\Text\Runs;
use Jaggx\DocxProcessor\Internal\Text\Syntax;
use Jaggx\DocxProcessor\Internal\Text\TextPiece;

final class Template
{
    private const array EDITABLE_CONTENT_TYPES = [
        Package::MAIN_CONTENT_TYPE,
        Package::CONTENT_TYPE_PREFIX . 'header+xml',
        Package::CONTENT_TYPE_PREFIX . 'footer+xml',
    ];

    /**
     * @param array<string, Part> $parts the parts that can contain Placeholders, by their name in the zip
     */
    private function __construct(
        private readonly Package $package,
        private readonly array $parts,
        private readonly Numbering $numbering,
        private readonly Styles $styles,
    ) {
    }

    /**
     * Opens a Template, in which a Placeholder is a name between the delimiters.
     *
     * The closing marker of a Block has the prefix before its name, as in ${/name}.
     * Delimiters cannot contain letters, digits, "_", ".", "-" or "#", and the prefix needs at least one other
     * character.
     *
     * @throws InvalidArgument if the delimiters or the prefix are not possible
     * @throws InvalidTemplate if the file is missing, unreadable, broken or not a Transitional .docx, or cannot be
     *     copied to a temporary file
     */
    public static function open(
        string $path,
        string $openingDelimiter = '${',
        string $closingDelimiter = '}',
        string $closingBlockPrefix = '/',
    ): self {
        $syntax = new Syntax($openingDelimiter, $closingDelimiter, $closingBlockPrefix);

        return self::from(Package::open($path), $syntax);
    }

    /**
     * Opens a Template from the bytes of a .docx file, with the same delimiters and prefix as open().
     *
     * @throws InvalidArgument if the delimiters or the prefix are not possible
     * @throws InvalidTemplate if the bytes are not a Transitional .docx, or cannot be put in a temporary file
     */
    public static function fromBytes(
        string $bytes,
        string $openingDelimiter = '${',
        string $closingDelimiter = '}',
        string $closingBlockPrefix = '/',
    ): self {
        $syntax = new Syntax($openingDelimiter, $closingDelimiter, $closingBlockPrefix);

        return self::from(Package::fromBytes($bytes), $syntax);
    }

    /**
     * Lists the Placeholders that are in the document now, also those inside Blocks.
     *
     * @return list<string> each name once
     */
    public function placeholders(): array
    {
        return $this->names(static fn (Part $part): array => $part->placeholders());
    }

    /**
     * Lists the Blocks that are in the document now, also those inside other Blocks.
     *
     * A marker without its other half is not a Block: an opening marker is then a Placeholder.
     *
     * @return list<string> each name once
     */
    public function blocks(): array
    {
        return $this->names(static fn (Part $part): array => $part->blocks());
    }

    /**
     * Replaces every occurrence of the Placeholder ${name} in the body, headers, footers and text boxes.
     *
     * The value is literal text in the formatting of the Placeholder, which the pieces of a RichText can override.
     * "\n" becomes a line break and "\t" a tab.
     * A paragraph break in a RichText splits the paragraph; the text around the Placeholder stays next to it.
     * A name that is not in the document is ignored, and so is the opening marker of a Block.
     */
    public function setText(string $name, string|RichText $value): self
    {
        return $this->setMultipleText([$name => $value]);
    }

    /**
     * Does the same as setText() for several names at once, which is faster than a call for each.
     *
     * A Placeholder inside a value is not filled by the same call.
     *
     * @param array<string|RichText> $values the values by name
     */
    public function setMultipleText(array $values): self
    {
        $paragraphs = array_map(TextPiece::paragraphsFrom(...), $values);

        foreach ($this->parts as $part) {
            $part->setText($paragraphs);
        }

        return $this;
    }

    /**
     * Replaces every occurrence of the Placeholder ${name} in the body, headers, footers and text boxes with an image.
     *
     * The image is in the line, between the text before and after the Placeholder.
     * An exact line spacing becomes a minimum, because it would cut off the image.
     * A name that is not in the document is ignored, and so is the opening marker of a Block.
     */
    public function setImage(string $name, Image $image): self
    {
        return $this->setMultipleImages([$name => $image]);
    }

    /**
     * Does the same as setImage() for several names at once, which is faster than a call for each.
     *
     * @param array<Image> $images the images by name
     */
    public function setMultipleImages(array $images): self
    {
        foreach ($this->parts as $part) {
            $part->setImages($images);
        }

        return $this;
    }

    /**
     * Replaces every occurrence of the Placeholder ${name} in the body, headers, footers and text boxes with a list.
     *
     * The paragraph is split: the text before and after the Placeholder gets its own paragraph, if there is any.
     * The items are in the formatting of the Placeholder, which a RichText can override.
     * Every numbered list starts at 1. An empty list only removes the Placeholder.
     * A name that is not in the document is ignored, and so is the opening marker of a Block.
     */
    public function insertList(string $name, BulletList|NumberedList $list): self
    {
        return $this->insertMultipleLists([$name => $list]);
    }

    /**
     * Does the same as insertList() for several names at once, which is faster than a call for each.
     *
     * A Placeholder inside an item is not filled by the same call.
     *
     * @param array<BulletList|NumberedList> $lists the lists by name
     */
    public function insertMultipleLists(array $lists): self
    {
        return $this->insert(array_map(
            fn (BulletList|NumberedList $list): ?Closure => ListContent::factory($list, $this->numbering),
            $lists,
        ));
    }

    /**
     * Does the same as insertList() with the items in an array.
     *
     * @param array<string|RichText> $items
     */
    public function insertBulletList(string $name, array $items): self
    {
        return $this->insertItems($name, BulletList::create(), $items);
    }

    /**
     * Does the same as insertList() with the items in an array.
     *
     * @param array<string|RichText> $items
     */
    public function insertNumberedList(string $name, array $items): self
    {
        return $this->insertItems($name, NumberedList::create(), $items);
    }

    /**
     * Replaces every occurrence of the Placeholder ${name} in the body, headers, footers and text boxes with a table.
     *
     * The paragraph is split: the text before and after the Placeholder gets its own paragraph, if there is any.
     * The cells have the paragraph style and text formatting of the Placeholder, which their options can override.
     * A table without cells only removes the Placeholder.
     * A name that is not in the document is ignored, and so is the opening marker of a Block.
     *
     * @param Table|array<array<string|RichText|Cell>> $table a table, or only its rows
     * @throws InvalidArgument if cells overlap, or the number of columns is above 63 or not that of the column widths
     */
    public function insertTable(string $name, Table|array $table): self
    {
        return $this->insertMultipleTables([$name => $table]);
    }

    /**
     * Does the same as insertTable() for several names at once, which is faster than a call for each.
     *
     * A Placeholder inside a cell is not filled by the same call. If one of the tables is invalid, none is inserted.
     *
     * @param array<Table|array<array<string|RichText|Cell>>> $tables the tables, or only their rows, by name
     * @throws InvalidArgument if cells overlap, or the number of columns is above 63 or not that of the column widths
     */
    public function insertMultipleTables(array $tables): self
    {
        return $this->insert(array_map(
            fn (Table|array $table): ?Closure => TableContent::factory(
                is_array($table) ? self::tableFrom($table) : $table,
                $this->styles,
            ),
            $tables,
        ));
    }

    /**
     * Replaces every Block with this name, markers included, with $count Clones of its content.
     *
     * With $indexed, every name in the first Clone gets "#1" appended, in the second "#2", and so on.
     * A Block's markers are each alone in a paragraph, apart from page and column breaks, and in the same body, cell,
     * text box, header or footer. A break between the markers is content.
     * A name without such a Block is ignored.
     *
     * @throws InvalidArgument if the count is negative
     */
    public function cloneBlock(string $name, int $count, bool $indexed = false): self
    {
        if ($count < 0) {
            throw new InvalidArgument("A block must be cloned 0 or more times, not $count.");
        }

        foreach ($this->parts as $part) {
            $part->cloneBlock($name, $count, $indexed);
        }

        return $this;
    }

    /**
     * Deletes the markers of every Block with this name and keeps the content.
     */
    public function keepBlock(string $name): self
    {
        return $this->cloneBlock($name, 1);
    }

    /**
     * Deletes every Block with this name, content included.
     */
    public function removeBlock(string $name): self
    {
        return $this->cloneBlock($name, 0);
    }

    /**
     * @throws CannotSaveDocument if the output cannot be written; no partial output is left behind
     */
    public function saveAs(string $path): self
    {
        $this->package->save($path, ...$this->changes());

        return $this;
    }

    /**
     * Returns the bytes of the .docx file that saveAs() would write.
     *
     * @throws CannotSaveDocument if the output cannot be put in a temporary file
     */
    public function toBytes(): string
    {
        return $this->package->toBytes(...$this->changes());
    }

    private static function from(Package $package, Syntax $syntax): self
    {
        $styles = Styles::open($package);
        $mainXml = WordXml::fromString($package->read($package->mainPart));
        $sections = new Sections($package, $mainXml);
        $parts = [];

        foreach ($package->partsOfType(self::EDITABLE_CONTENT_TYPES) as $name) {
            $isMain = $name === $package->mainPart;
            $xml = $isMain ? $mainXml : WordXml::fromString($package->read($name));
            $textArea = $isMain
                ? $sections->textAreaAt(...)
                : static fn (): TextArea => $sections->textAreaOf($name);
            $parts[$name] = new Part(
                $xml,
                $syntax,
                new Images($xml, $styles, $textArea),
                new Links($xml, $styles->linkStyle()),
            );
        }

        return new self($package, $parts, Numbering::open($package), $styles);
    }

    /**
     * @return array{
     *     array<string, string>,
     *     array<string, array<string, ImageFile>>,
     *     array<string, array<string, string>>,
     * } the content of the changed parts, and the images and links in them by relationship ID, all by the name of the
     *     part
     */
    private function changes(): array
    {
        $changedParts = array_filter($this->parts, static fn (Part $part): bool => $part->changed);
        $files = array_map(static fn (Part $part): string => $part->toXml(), $changedParts);
        $images = array_map(static fn (Part $part): array => $part->images(), $changedParts);

        $links = array_map(static fn (Part $part): array => $part->links(), $changedParts);

        return [$files + $this->numbering->changedParts(), $images, $links];
    }

    /**
     * @param Closure(Part): list<string> $namesIn
     * @return list<string> each name once
     */
    private function names(Closure $namesIn): array
    {
        return array_values(array_unique(array_merge(...array_values(array_map($namesIn, $this->parts)))));
    }

    /**
     * @param array<string|RichText> $items
     */
    private function insertItems(string $name, BulletList|NumberedList $list, array $items): self
    {
        foreach ($items as $item) {
            $list->addItem($item);
        }

        return $this->insertList($name, $list);
    }

    /**
     * @param array<array<string|RichText|Cell>> $rows
     */
    private static function tableFrom(array $rows): Table
    {
        $table = Table::create();

        foreach ($rows as $row) {
            $table->addRow($row);
        }

        return $table;
    }

    /**
     * @param array<(Closure(WordXml, Runs): InsertedContent)|null> $createContents by name, with null to only
     *     remove the Placeholder
     */
    private function insert(array $createContents): self
    {
        $contents = array_filter($createContents);

        // Before the insertion, so that names inside the new content stay.
        $this->setMultipleText(array_map(static fn (): string => '', array_diff_key($createContents, $contents)));

        foreach ($this->parts as $part) {
            $part->insert($contents);
        }

        return $this;
    }
}
