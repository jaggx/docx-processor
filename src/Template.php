<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor;

use Jaggx\DocxProcessor\Exception\CannotSaveDocument;
use Jaggx\DocxProcessor\Exception\InvalidTemplate;
use ZipArchive;

final class Template
{
    private const string MAIN_CONTENT_TYPE
        = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml';

    private function __construct(private readonly string $path)
    {
    }

    /**
     * @throws InvalidTemplate if the file is missing, unreadable or not a .docx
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

        $contentTypes = $zip->getFromName('[Content_Types].xml');
        $zip->close();

        // The main part is not always word/document.xml, so it is recognised by its content type.
        if ($contentTypes === false || !str_contains($contentTypes, self::MAIN_CONTENT_TYPE)) {
            throw new InvalidTemplate("The template \"$path\" is not a .docx file.");
        }

        return new self($path);
    }

    /**
     * @throws CannotSaveDocument if the output cannot be written; no partial output is left behind
     */
    public function saveAs(string $path): self
    {
        // Written next to the output, so that the rename stays on one filesystem and is atomic.
        $temporaryPath = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';

        if (!@copy($this->path, $temporaryPath) || !@rename($temporaryPath, $path)) {
            @unlink($temporaryPath);

            throw new CannotSaveDocument("The document could not be saved to \"$path\".");
        }

        return $this;
    }
}
