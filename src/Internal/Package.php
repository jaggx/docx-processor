<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal;

use Dom\Element;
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

    private const string IMAGE_RELATIONSHIP_TYPE
        = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/image';

    private bool $hasNewParts = false;

    /** The relationships of the main part. */
    private readonly PackageXml $relationships;

    /**
     * @param array<string, string> $types the content type of each part, by its name in the zip
     */
    private function __construct(
        private readonly string $path,
        private readonly PackageXml $contentTypes,
        private readonly array $types,
        public readonly string $mainPart,
    ) {
        $this->relationships = $this->relationshipsOf($mainPart);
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
            $contentTypes = PackageXml::fromString($xml);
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
        foreach ($this->relationships->elements() as $relationship) {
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
     * @return string|null the name of the part to which the main part has a relationship with this ID
     */
    public function relatedPartById(string $id): ?string
    {
        foreach ($this->relationships->elements() as $relationship) {
            if ($relationship->getAttribute('Id') === $id) {
                return $this->find($this->resolve((string) $relationship->getAttribute('Target')));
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

        foreach ($this->relationships->elements() as $relationship) {
            // Any relationship of this type points to a part that does not exist.
            if ($relationship->getAttribute('Type') === $relationshipType) {
                $relationship->remove();
            } else {
                $ids[] = $relationship->getAttribute('Id');
            }
        }

        $directory = self::directory($this->mainPart);
        $file = self::unused($baseName . '%s.xml', fn (string $file): bool
            => $this->find($directory . $file) !== null);
        $name = $directory . $file;

        foreach ($this->contentTypes->elements() as $type) {
            if (strcasecmp((string) $type->getAttribute('PartName'), '/' . $name) === 0) {
                $type->remove();
            }
        }

        $this->relationships->append('Relationship', [
            'Id' => self::unused("rId_$baseName%s", static fn (string $id): bool => in_array($id, $ids, true)),
            'Type' => $relationshipType,
            'Target' => $file,
        ]);
        $this->contentTypes->append('Override', ['PartName' => '/' . $name, 'ContentType' => $contentType]);
        $this->hasNewParts = true;

        return $name;
    }

    /**
     * Writes a copy of the package with these files changed or added.
     *
     * @param array<string, string> $files the content by name
     * @param array<string, array<string, ImageFile>> $images the images by relationship ID, by the part that has them
     * @throws CannotSaveDocument if the output cannot be written; no partial output is left behind
     */
    public function save(string $path, array $files, array $images = []): void
    {
        if ($this->hasNewParts) {
            $files[$this->relationshipsName($this->mainPart)] = $this->relationships->toString();
            $files[self::CONTENT_TYPES_NAME] = $this->contentTypes->toString();
        }

        $files = $this->imageFiles(array_filter($images)) + $files;

        // Written next to the output, so that the rename stays on one filesystem and is atomic.
        $temporaryPath = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';

        if (!$this->write($temporaryPath, $files) || !@rename($temporaryPath, $path)) {
            @unlink($temporaryPath);

            throw new CannotSaveDocument("The document could not be saved to \"$path\".");
        }
    }

    /**
     * Connects the images to their parts in copies, because the next save can have other images.
     *
     * @param array<string, non-empty-array<string, ImageFile>> $images
     * @return array<string, string> the content by name
     */
    private function imageFiles(array $images): array
    {
        if ($images === []) {
            return [];
        }

        $files = [];
        $contentTypes = $this->contentTypes->copy();

        foreach ($images as $part => $partImages) {
            $relationships = $part === $this->mainPart ? $this->relationships->copy() : $this->relationshipsOf($part);
            $ids = array_map(
                static fn (Element $relationship): ?string => $relationship->getAttribute('Id'),
                $relationships->elements(),
            );

            foreach ($partImages as $id => $image) {
                $target = "media/$id.$image->extension";
                $name = self::directory($part) . $target;

                // The ID follows from the content, so an existing one is of the same image in an earlier output.
                if (!in_array($id, $ids, true)) {
                    $relationships->append('Relationship', [
                        'Id' => $id,
                        'Type' => self::IMAGE_RELATIONSHIP_TYPE,
                        'Target' => $target,
                    ]);
                }

                if (!isset($files[$name])) {
                    self::declareImage($contentTypes, $name, $image);
                    $files[$name] = $image->content;
                }
            }

            $files[$this->relationshipsName($part)] = $relationships->toString();
        }

        $files[self::CONTENT_TYPES_NAME] = $contentTypes->toString();

        return $files;
    }

    private static function declareImage(PackageXml $contentTypes, string $name, ImageFile $image): void
    {
        $default = null;

        foreach ($contentTypes->elements() as $type) {
            if (strcasecmp((string) $type->getAttribute('PartName'), '/' . $name) === 0) {
                return;
            }

            if (strcasecmp((string) $type->getAttribute('Extension'), $image->extension) === 0) {
                $default = $type->getAttribute('ContentType');
            }
        }

        if ($default === null) {
            $contentTypes->append('Default', [
                'Extension' => $image->extension,
                'ContentType' => $image->contentType,
            ]);
        } elseif ($default !== $image->contentType) {
            $contentTypes->append('Override', ['PartName' => '/' . $name, 'ContentType' => $image->contentType]);
        }
    }

    /**
     * @throws InvalidTemplate if the relationships are broken
     */
    private function relationshipsOf(string $part): PackageXml
    {
        $name = $this->relationshipsName($part);

        return PackageXml::fromString($this->find($name) === null ? self::EMPTY_RELATIONSHIPS : $this->read($name));
    }

    private function relationshipsName(string $part): string
    {
        $name = self::directory($part) . '_rels/' . basename($part) . '.rels';

        return $this->find($name) ?? $name;
    }

    /**
     * @return string the directory of a part, which its relationships are relative to
     */
    private static function directory(string $part): string
    {
        return dirname($part) === '.' ? '' : dirname($part) . '/';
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
    private static function types(ZipArchive $zip, PackageXml $contentTypes): array
    {
        $defaults = [];
        $overrides = [];

        // Part names and extensions are case-insensitive.
        foreach ($contentTypes->elements() as $element) {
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

        $path = str_starts_with($target, '/') ? $target : self::directory($this->mainPart) . $target;

        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        return implode('/', $segments);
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
