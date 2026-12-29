<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Template;

function temporaryDirectory(): string
{
    $directory = sys_get_temp_dir() . '/docx-processor-' . bin2hex(random_bytes(8));
    mkdir($directory);

    register_shutdown_function(static function () use ($directory): void {
        array_map(unlink(...), glob($directory . '/*.*') ?: []);
        rmdir($directory);
    });

    return $directory;
}

/**
 * Copies minimal.docx with some of its parts replaced or added.
 *
 * @param array<string, string> $parts
 */
function docxWithParts(array $parts): string
{
    $path = temporaryDirectory() . '/template.docx';
    copy(fixture('minimal.docx'), $path);
    $zip = new ZipArchive();
    $zip->open($path);

    foreach ($parts as $name => $xml) {
        $zip->addFromString($name, $xml);
    }

    $zip->close();

    return $path;
}

function docxWithBody(string $body): string
{
    $xml = readPart(fixture('minimal.docx'), 'word/document.xml');

    return docxWithParts([
        'word/document.xml' => (string) preg_replace('~<w:p .*</w:p>~s', addcslashes($body, '\\$'), $xml),
    ]);
}

function readPart(string $path, string $part = 'word/document.xml'): string
{
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::RDONLY);
    $xml = $zip->getFromName($part);
    $zip->close();

    return (string) $xml;
}

/**
 * @param array<string, string> $values
 */
function fill(string $template, array $values): string
{
    $output = temporaryDirectory() . '/out.docx';
    $document = Template::open($template);

    foreach ($values as $name => $value) {
        $document->setText($name, $value);
    }

    $document->saveAs($output);

    return $output;
}

/**
 * Fills ${a} in a body and returns the body that comes out.
 */
function fillBody(string $body, string $value, string $name = 'a'): string
{
    $xml = readPart(fill(docxWithBody($body), [$name => $value]));

    return (string) preg_replace('~^.*<w:body>|<w:sectPr.*$~s', '', $xml);
}
