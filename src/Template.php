<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor;

use Dom\Element;
use Jaggx\DocxProcessor\Exception\CannotSaveDocument;
use Jaggx\DocxProcessor\Exception\InvalidArgument;
use Jaggx\DocxProcessor\Exception\InvalidTemplate;
use Jaggx\DocxProcessor\Internal\Numbering;
use Jaggx\DocxProcessor\Internal\ParagraphText;
use Jaggx\DocxProcessor\Internal\Part;
use Jaggx\DocxProcessor\Internal\TextPiece;
use Jaggx\DocxProcessor\Internal\WordXml;
use ZipArchive;

final class Template
{
    private const string CONTENT_TYPE_PREFIX
        = 'application/vnd.openxmlformats-officedocument.wordprocessingml.';

    private const string MAIN_CONTENT_TYPE = self::CONTENT_TYPE_PREFIX . 'document.main+xml';

    private const array EDITABLE_CONTENT_TYPES = [
        self::MAIN_CONTENT_TYPE,
        self::CONTENT_TYPE_PREFIX . 'header+xml',
        self::CONTENT_TYPE_PREFIX . 'footer+xml',
    ];

    /**
     * @param array<string, Part> $parts the parts that can contain Placeholders, by their name in the zip
     */
    private function __construct(
        private readonly string $path,
        private readonly array $parts,
        private readonly Numbering $numbering,
    ) {
    }

    /**
     * @throws InvalidTemplate if the file is missing, unreadable, broken or not a Transitional .docx
     */
    public static function open(string $path): self
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new InvalidTemplate("The template \"$path\" does not exist or is not readable.");
        }

        $zip = new ZipArchive();

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new InvalidTemplate("The template \"$path\" is not a .docx file.");
        }

        try {
            // The main part is not always word/document.xml, so parts are recognised by their content type.
            $contentTypes = self::contentTypes($zip);

            $mainPart = array_search(self::MAIN_CONTENT_TYPE, $contentTypes, true);

            if ($mainPart === false) {
                throw new InvalidTemplate("The template \"$path\" is not a .docx file.");
            }

            $parts = [];

            foreach (array_intersect($contentTypes, self::EDITABLE_CONTENT_TYPES) as $name => $type) {
                $parts[$name] = Part::fromXml((string) $zip->getFromName($name));
            }

            $numbering = Numbering::open($zip, $mainPart);
        } finally {
            $zip->close();
        }

        return new self($path, $parts, $numbering);
    }

    /**
     * Replaces every occurrence of the Placeholder ${name} in the body, headers and footers.
     *
     * The value is literal text in the formatting of the Placeholder, which the pieces of a RichText can override.
     * "\n" becomes a line break and "\t" a tab.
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
        $pieces = array_map(
            static fn (string|RichText $value): array => is_string($value) ? [new TextPiece($value)] : $value->pieces,
            $values,
        );

        foreach ($this->parts as $part) {
            $part->setText($pieces);
        }

        return $this;
    }

    /**
     * Replaces every occurrence of the Placeholder ${name} in the body, headers and footers with a list.
     *
     * The paragraph is split: the text before and after the Placeholder gets its own paragraph, if there is any.
     * The items are in the formatting of the Placeholder, which a RichText can override.
     * Every numbered list starts at 1. An empty list only removes the Placeholder.
     * A name that is not in the document is ignored, and so is the opening marker of a Block.
     */
    public function insertList(string $name, BulletList|NumberedList $list): self
    {
        if ($list->items === []) {
            return $this->setText($name, '');
        }

        $numId = $list instanceof BulletList ? $this->numbering->bulletList(...) : $this->numbering->numberedList(...);

        foreach ($this->parts as $part) {
            $part->insertList($name, $list->items, $numId);
        }

        return $this;
    }

    /**
     * Does the same as insertList() with the items in an array.
     *
     * @param array<string|RichText> $items
     */
    public function insertBulletList(string $name, array $items): self
    {
        $list = BulletList::create();

        foreach ($items as $item) {
            $list->addItem($item);
        }

        return $this->insertList($name, $list);
    }

    /**
     * Does the same as insertList() with the items in an array.
     *
     * @param array<string|RichText> $items
     */
    public function insertNumberedList(string $name, array $items): self
    {
        $list = NumberedList::create();

        foreach ($items as $item) {
            $list->addItem($item);
        }

        return $this->insertList($name, $list);
    }

    /**
     * Replaces every Block with this name, markers included, with $count copies of its content.
     *
     * With $indexed, every name in the first Clone gets "#1" appended, in the second "#2", and so on.
     * A Block's markers are each alone in a paragraph, in the same body, cell, header or footer.
     * A name without such a Block is ignored.
     *
     * @throws InvalidArgument if the count is negative
     */
    public function cloneBlock(string $name, int $count, bool $indexed = false): self
    {
        if ($count < 0) {
            throw new InvalidArgument("A Block cannot be cloned $count times.");
        }

        if (self::isName($name)) {
            foreach ($this->parts as $part) {
                $part->cloneBlock($name, $count, $indexed);
            }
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
        // Written next to the output, so that the rename stays on one filesystem and is atomic.
        $temporaryPath = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';

        if (!$this->write($temporaryPath) || !@rename($temporaryPath, $path)) {
            @unlink($temporaryPath);

            throw new CannotSaveDocument("The document could not be saved to \"$path\".");
        }

        return $this;
    }

    private static function isName(string $name): bool
    {
        return preg_match('/^' . ParagraphText::NAME_PATTERN . '$/Du', $name) === 1;
    }

    private function write(string $path): bool
    {
        if (!@copy($this->path, $path)) {
            return false;
        }

        $changedParts = array_filter($this->parts, static fn (Part $part): bool => $part->changed);
        $changedFiles = array_map(static fn (Part $part): string => $part->toXml(), $changedParts)
            + $this->numbering->changedFiles();

        if ($changedFiles === []) {
            return true;
        }

        $zip = new ZipArchive();

        if ($zip->open($path) !== true) {
            return false;
        }

        foreach ($changedFiles as $name => $xml) {
            if (!$zip->addFromString($name, $xml)) {
                return false;
            }
        }

        return @$zip->close();
    }

    /**
     * @return array<string, string> the content type of each file in the zip, by its name
     */
    private static function contentTypes(ZipArchive $zip): array
    {
        $defaults = [];
        $overrides = [];
        $xml = $zip->getFromName('[Content_Types].xml');

        if ($xml === false) {
            return [];
        }

        // Part names and extensions are case-insensitive.
        foreach (WordXml::parse($xml)->documentElement->childNodes ?? [] as $node) {
            if (!$node instanceof Element) {
                continue;
            }

            $type = (string) $node->getAttribute('ContentType');

            if ($node->localName === 'Default') {
                $defaults[strtolower((string) $node->getAttribute('Extension'))] = $type;
            } elseif ($node->localName === 'Override') {
                $overrides[strtolower(ltrim((string) $node->getAttribute('PartName'), '/'))] = $type;
            }
        }

        $types = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = (string) $zip->getNameIndex($index);
            $key = strtolower($name);

            // This file is not a part itself, but a default for .xml would match it.
            if ($key !== '[content_types].xml') {
                $types[$name] = $overrides[$key] ?? $defaults[pathinfo($key, PATHINFO_EXTENSION)] ?? '';
            }
        }

        return $types;
    }
}
