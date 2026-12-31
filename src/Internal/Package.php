<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal;

use Dom\Element;
use Dom\XMLDocument;
use Jaggx\DocxProcessor\Exception\CannotSaveDocument;
use Jaggx\DocxProcessor\Exception\InvalidTemplate;
use ZipArchive;

/**
 * The zip file of a .docx, with the content types and relationships that connect its parts.
 *
 * @internal
 */
final class Package
{
    public const string CONTENT_TYPE_PREFIX
        = 'application/vnd.openxmlformats-officedocument.wordprocessingml.';

    public const string MAIN_CONTENT_TYPE = self::CONTENT_TYPE_PREFIX . 'document.main+xml';

    private const string CONTENT_TYPES_NAME = '[Content_Types].xml';

    private const string EMPTY_RELATIONSHIPS
        = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>';

    private bool $hasNewParts = false;

    /** The directory of the main part, which its relationships are relative to. */
    private readonly string $directory;

    private readonly string $relationshipsName;

    private readonly XMLDocument $relationships;

    /**
     * @param array<string, string> $types the content type of each part, by its name in the zip
     */
    private function __construct(
        private readonly string $path,
        private readonly XMLDocument $contentTypes,
        private readonly array $types,
        string $mainPart,
    ) {
        $this->directory = dirname($mainPart) === '.' ? '' : dirname($mainPart) . '/';
        $relationshipsName = $this->directory . '_rels/' . basename($mainPart) . '.rels';
        $existing = $this->find($relationshipsName);
        $this->relationshipsName = $existing ?? $relationshipsName;
        $this->relationships = WordXml::parse($existing === null ? self::EMPTY_RELATIONSHIPS : $this->read($existing));
    }

    /**
     * @throws InvalidTemplate if the file is missing, unreadable, broken or not a .docx
     */
    public static function open(string $path): self
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new InvalidTemplate("The template \"$path\" does not exist or is not readable.");
        }

        $zip = self::openZip($path);
        $xml = $zip->getFromName(self::CONTENT_TYPES_NAME);

        if ($xml !== false) {
            $contentTypes = WordXml::parse($xml);
            $types = self::types($zip, $contentTypes);
            // The main part is not always word/document.xml.
            $mainPart = array_search(self::MAIN_CONTENT_TYPE, $types, true);

            if ($mainPart !== false) {
                return new self($path, $contentTypes, $types, $mainPart);
            }
        }

        throw self::notDocx($path);
    }

    /**
     * @param list<string> $contentTypes
     * @return list<string> the names of the parts with one of these content types
     */
    public function partsOfType(array $contentTypes): array
    {
        return array_keys(array_intersect($this->types, $contentTypes));
    }

    /**
     * @throws InvalidTemplate if the file can no longer be opened
     */
    public function read(string $name): string
    {
        return (string) self::openZip($this->path)->getFromName($name);
    }

    /**
     * @return string|null the name of the part to which the main part has a relationship of this type
     */
    public function relatedPart(string $relationshipType): ?string
    {
        foreach (self::children($this->relationships) as $relationship) {
            if ($relationship->getAttribute('Type') === $relationshipType) {
                $name = $this->find($this->resolve((string) $relationship->getAttribute('Target')));

                if ($name !== null) {
                    return $name;
                }
            }
        }

        return null;
    }

    /**
     * Makes a new part known, with a relationship from the main part. Its content is given to save().
     *
     * @return string the name of the part, which starts with $baseName
     */
    public function addPart(string $baseName, string $contentType, string $relationshipType): string
    {
        $ids = [];

        foreach (self::children($this->relationships) as $relationship) {
            // Any relationship of this type points to a part that does not exist.
            if ($relationship->getAttribute('Type') === $relationshipType) {
                $relationship->remove();
            } else {
                $ids[] = $relationship->getAttribute('Id');
            }
        }

        $file = self::unused($baseName . '%s.xml', fn (string $file): bool
            => $this->find($this->directory . $file) !== null);
        $name = $this->directory . $file;

        foreach (self::children($this->contentTypes) as $type) {
            if (strcasecmp((string) $type->getAttribute('PartName'), '/' . $name) === 0) {
                $type->remove();
            }
        }

        self::append($this->relationships, 'Relationship', [
            'Id' => self::unused("rId_$baseName%s", static fn (string $id): bool => in_array($id, $ids, true)),
            'Type' => $relationshipType,
            'Target' => $file,
        ]);
        self::append($this->contentTypes, 'Override', ['PartName' => '/' . $name, 'ContentType' => $contentType]);
        $this->hasNewParts = true;

        return $name;
    }

    /**
     * Writes a copy of the package with these files changed or added.
     *
     * @param array<string, string> $files the content by name
     * @throws CannotSaveDocument if the output cannot be written; no partial output is left behind
     */
    public function save(string $path, array $files): void
    {
        if ($this->hasNewParts) {
            $files[$this->relationshipsName] = (string) $this->relationships->saveXml();
            $files[self::CONTENT_TYPES_NAME] = (string) $this->contentTypes->saveXml();
        }

        // Written next to the output, so that the rename stays on one filesystem and is atomic.
        $temporaryPath = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';

        if (!$this->write($temporaryPath, $files) || !@rename($temporaryPath, $path)) {
            @unlink($temporaryPath);

            throw new CannotSaveDocument("The document could not be saved to \"$path\".");
        }
    }

    /**
     * @param array<string, string> $files
     */
    private function write(string $path, array $files): bool
    {
        if (!@copy($this->path, $path)) {
            return false;
        }

        if ($files === []) {
            return true;
        }

        $zip = new ZipArchive();

        if ($zip->open($path) !== true) {
            return false;
        }

        foreach ($files as $name => $content) {
            if (!$zip->addFromString($name, $content)) {
                return false;
            }
        }

        return @$zip->close();
    }

    private static function openZip(string $path): ZipArchive
    {
        $zip = new ZipArchive();

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw self::notDocx($path);
        }

        return $zip;
    }

    private static function notDocx(string $path): InvalidTemplate
    {
        return new InvalidTemplate("The template \"$path\" is not a .docx file.");
    }

    /**
     * @return array<string, string> the content type of each part, by its name in the zip
     */
    private static function types(ZipArchive $zip, XMLDocument $contentTypes): array
    {
        $defaults = [];
        $overrides = [];

        // Part names and extensions are case-insensitive.
        foreach (self::children($contentTypes) as $element) {
            $type = (string) $element->getAttribute('ContentType');

            if ($element->localName === 'Default') {
                $defaults[strtolower((string) $element->getAttribute('Extension'))] = $type;
            } elseif ($element->localName === 'Override') {
                $overrides[strtolower(ltrim((string) $element->getAttribute('PartName'), '/'))] = $type;
            }
        }

        $types = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = (string) $zip->getNameIndex($index);
            $key = strtolower($name);

            // This file is not a part itself, but a default for .xml would match it.
            if ($key !== strtolower(self::CONTENT_TYPES_NAME)) {
                $types[$name] = $overrides[$key] ?? $defaults[pathinfo($key, PATHINFO_EXTENSION)] ?? '';
            }
        }

        return $types;
    }

    /**
     * @return string|null the name as it is in the zip, which can differ in case and in percent-encoding
     */
    private function find(string $name): ?string
    {
        foreach ([$name, rawurldecode($name)] as $candidate) {
            foreach (array_keys($this->types) as $existing) {
                if (strcasecmp((string) $existing, $candidate) === 0) {
                    return (string) $existing;
                }
            }
        }

        return null;
    }

    /**
     * @return string the name of the target of a relationship of the main part
     */
    private function resolve(string $target): string
    {
        $segments = [];

        foreach (explode('/', str_starts_with($target, '/') ? $target : $this->directory . $target) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        return implode('/', $segments);
    }

    /**
     * @return list<Element>
     */
    private static function children(XMLDocument $document): array
    {
        $children = [];

        foreach ($document->documentElement->childNodes ?? [] as $node) {
            if ($node instanceof Element) {
                $children[] = $node;
            }
        }

        return $children;
    }

    /**
     * @param array<string, string> $attributes
     */
    private static function append(XMLDocument $document, string $name, array $attributes): void
    {
        $root = $document->documentElement;

        if ($root === null) {
            return;
        }

        $prefix = $root->prefix === null ? '' : $root->prefix . ':';
        $element = $document->createElementNS($root->namespaceURI, $prefix . $name);

        foreach ($attributes as $attribute => $value) {
            $element->setAttribute($attribute, $value);
        }

        $root->append($element);
    }

    /**
     * @param callable(string): bool $isUsed
     */
    private static function unused(string $format, callable $isUsed): string
    {
        for ($number = 1; $isUsed($name = sprintf($format, $number === 1 ? '' : $number)); $number++) {
            continue;
        }

        return $name;
    }
}
