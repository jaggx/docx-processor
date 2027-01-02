<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Package;

use Jaggx\DocxProcessor\Exception\CannotSaveDocument;
use Jaggx\DocxProcessor\Exception\InvalidTemplate;
use Jaggx\DocxProcessor\Internal\Image\ImageFile;
use ZipArchive;

/**
 * The zip file of a .docx, read from a temporary copy so that later changes to the original do not matter.
 *
 * @internal
 */
final class Package
{
    public const string CONTENT_TYPE_PREFIX
        = 'application/vnd.openxmlformats-officedocument.wordprocessingml.';

    public const string MAIN_CONTENT_TYPE = self::CONTENT_TYPE_PREFIX . 'document.main+xml';

    public const string RELATIONSHIP_TYPE_PREFIX
        = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/';

    private const string CONTENT_TYPES_NAME = '[Content_Types].xml';

    private const string IMAGE_RELATIONSHIP_TYPE = self::RELATIONSHIP_TYPE_PREFIX . 'image';

    private const string LINK_RELATIONSHIP_TYPE = self::RELATIONSHIP_TYPE_PREFIX . 'hyperlink';

    private bool $hasNewParts = false;

    /** The relationships of the main part. */
    private readonly Relationships $relationships;

    /**
     * @param array<string, string> $types the content type of each part, by its name in the zip
     */
    private function __construct(
        private readonly TemporaryFile $source,
        private readonly ContentTypes $contentTypes,
        private readonly array $types,
        public readonly string $mainPart,
    ) {
        $this->relationships = $this->relationshipsOf($mainPart);
    }

    /**
     * @throws InvalidTemplate if the file is missing, unreadable, broken or not a .docx, or cannot be copied to a
     *     temporary file
     */
    public static function open(string $path): self
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new InvalidTemplate("The template \"$path\" does not exist or is not readable.");
        }

        return self::from(TemporaryFile::copyOf($path), "The template \"$path\"");
    }

    /**
     * @throws InvalidTemplate if the bytes are not a .docx or cannot be put in a temporary file
     */
    public static function fromBytes(string $bytes): self
    {
        return self::from(TemporaryFile::create($bytes), 'The template');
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
     * @throws InvalidTemplate if the temporary file can no longer be opened
     */
    public function read(string $name): string
    {
        $zip = self::openZip($this->source)
            ?? throw new InvalidTemplate('The temporary file of the template can no longer be opened.');

        return (string) $zip->getFromName($name);
    }

    /**
     * @return string|null the name of the part to which the main part has a relationship of this type
     */
    public function relatedPart(string $relationshipType): ?string
    {
        foreach ($this->relationships->targetsOfType($relationshipType) as $target) {
            $name = $this->find($target);

            if ($name !== null) {
                return $name;
            }
        }

        return null;
    }

    /**
     * @return string|null the name of the part to which the main part has a relationship with this ID
     */
    public function relatedPartById(string $id): ?string
    {
        $target = $this->relationships->target($id);

        return $target === null ? null : $this->find($target);
    }

    /**
     * Makes a new part known, with a relationship from the main part. Its content is given to save().
     *
     * @return string the name of the part, which starts with $baseName
     */
    public function addPart(string $baseName, string $contentType, string $relationshipType): string
    {
        $directory = self::directory($this->mainPart);
        $file = $baseName . '.xml';

        for ($number = 2; $this->find($directory . $file) !== null; $number++) {
            $file = $baseName . $number . '.xml';
        }

        // Any other relationship of this type points to a part that does not exist.
        $this->relationships->replace('rId_' . $baseName, $relationshipType, $file);
        $this->contentTypes->declare($directory . $file, $contentType);
        $this->hasNewParts = true;

        return $directory . $file;
    }

    /**
     * Writes a copy of the package with these files changed or added.
     *
     * @param array<string, string> $files the content by name
     * @param array<string, array<string, ImageFile>> $images the images by relationship ID, by the part that has them
     * @param array<string, array<string, string>> $links the addresses by relationship ID, by the part that has them
     * @throws CannotSaveDocument if the output cannot be written; no partial output is left behind
     */
    public function save(string $path, array $files, array $images = [], array $links = []): void
    {
        // Written next to the output, so that the rename stays on one filesystem and is atomic.
        $temporaryPath = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';

        if (!$this->write($temporaryPath, $files, $images, $links) || !@rename($temporaryPath, $path)) {
            @unlink($temporaryPath);

            throw new CannotSaveDocument("The document could not be saved to \"$path\".");
        }
    }

    /**
     * Returns what save() would write.
     *
     * @param array<string, string> $files the content by name
     * @param array<string, array<string, ImageFile>> $images the images by relationship ID, by the part that has them
     * @param array<string, array<string, string>> $links the addresses by relationship ID, by the part that has them
     * @throws CannotSaveDocument if the output cannot be put in a temporary file
     */
    public function toBytes(array $files, array $images = [], array $links = []): string
    {
        $file = TemporaryFile::create();
        $bytes = $file !== null && $this->write($file->path(), $files, $images, $links)
            ? @file_get_contents($file->path())
            : false;

        if ($bytes === false) {
            throw new CannotSaveDocument('The document could not be written to a temporary file.');
        }

        return $bytes;
    }

    /**
     * Connects the images and links to their parts in copies, because the next save can have others.
     *
     * @param array<string, non-empty-array<string, ImageFile>> $images
     * @param array<string, non-empty-array<string, string>> $links
     * @return array<string, string> the content by name
     */
    private function relatedFiles(array $images, array $links): array
    {
        $files = [];
        $contentTypes = $this->contentTypes->copy();

        foreach (array_keys($images + $links) as $part) {
            $relationships = $part === $this->mainPart ? $this->relationships->copy() : $this->relationshipsOf($part);

            foreach ($images[$part] ?? [] as $id => $image) {
                $target = "media/$id.$image->extension";
                $name = self::directory($part) . $target;

                // The ID follows from the content, so an existing one is of the same image in an earlier output.
                $relationships->add($id, self::IMAGE_RELATIONSHIP_TYPE, $target);
                $contentTypes->declare($name, $image->contentType);
                $files[$name] = $image->content;
            }

            foreach ($links[$part] ?? [] as $id => $url) {
                $relationships->add($id, self::LINK_RELATIONSHIP_TYPE, $url, isExternal: true);
            }

            $files[$this->relationshipsName($part)] = $relationships->toString();
        }

        if ($images !== []) {
            $files[self::CONTENT_TYPES_NAME] = $contentTypes->toString();
        }

        return $files;
    }

    /**
     * @throws InvalidTemplate if the relationships are broken
     */
    private function relationshipsOf(string $part): Relationships
    {
        $name = $this->find($this->relationshipsName($part));

        return Relationships::fromString($name === null ? null : $this->read($name), self::directory($part));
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
     * @param array<string, array<string, ImageFile>> $images
     * @param array<string, array<string, string>> $links
     */
    private function write(string $path, array $files, array $images, array $links): bool
    {
        if ($this->hasNewParts) {
            $files[$this->relationshipsName($this->mainPart)] = $this->relationships->toString();
            $files[self::CONTENT_TYPES_NAME] = $this->contentTypes->toString();
        }

        $files = $this->relatedFiles(array_filter($images), array_filter($links)) + $files;

        if (!@copy($this->source->path(), $path)) {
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

    /**
     * @param TemporaryFile|null $source null if it could not be written
     * @param string $template what an error calls the Template
     */
    private static function from(?TemporaryFile $source, string $template): self
    {
        if ($source === null) {
            throw new InvalidTemplate("$template could not be written to a temporary file.");
        }

        $zip = self::openZip($source);
        $xml = $zip?->getFromName(self::CONTENT_TYPES_NAME) ?? false;

        if ($zip !== null && $xml !== false) {
            $contentTypes = ContentTypes::fromString($xml);
            $types = self::types($zip, $contentTypes);
            // The main part is not always word/document.xml.
            $mainPart = array_search(self::MAIN_CONTENT_TYPE, $types, true);

            if ($mainPart !== false) {
                return new self($source, $contentTypes, $types, $mainPart);
            }
        }

        throw new InvalidTemplate("$template is not a .docx file.");
    }

    private static function openZip(TemporaryFile $source): ?ZipArchive
    {
        $zip = new ZipArchive();

        // PHP warns about an empty file.
        return @$zip->open($source->path(), ZipArchive::RDONLY) === true ? $zip : null;
    }

    /**
     * @return array<string, string> the content type of each part, by its name in the zip
     */
    private static function types(ZipArchive $zip, ContentTypes $contentTypes): array
    {
        $types = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = (string) $zip->getNameIndex($index);

            // This file is not a part itself, but a default for .xml would match it.
            if (strcasecmp($name, self::CONTENT_TYPES_NAME) !== 0) {
                $types[$name] = $contentTypes->of($name) ?? '';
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
}
