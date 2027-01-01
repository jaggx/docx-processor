<?php

declare(strict_types=1);

function temporaryDirectory(): string
{
    $directory = sys_get_temp_dir() . '/docx-processor-' . bin2hex(random_bytes(8));
    mkdir($directory);

    register_shutdown_function(static function () use ($directory): void {
        $files = new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS);

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }

        rmdir($directory);
    });

    return $directory;
}

/**
 * @param array<string, string> $parts
 */
function docxWithParts(array $parts, string $fixture = 'minimal.docx'): string
{
    $path = temporaryDirectory() . '/template.docx';
    copy(fixture($fixture), $path);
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

/**
 * @param array<string, string> $parts
 */
function docxWithContentType(string $partName, string $type, array $parts): string
{
    $override = '<Override PartName="' . $partName . '" '
        . 'ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.' . $type . '+xml"/>';
    $types = readPart(fixture('minimal.docx'), '[Content_Types].xml');

    return docxWithParts(['[Content_Types].xml' => str_replace('</Types>', $override . '</Types>', $types)] + $parts);
}

function docxWithHeader(string $xml): string
{
    return docxWithContentType('/word/header1.xml', 'header', ['word/header1.xml' => $xml]);
}

function numberingRelationship(string $target): string
{
    return '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Target="' . $target . '" '
        . 'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/numbering"/></Relationships>';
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
 * @param array<string, string> $parts
 */
function docxWithStyles(string $styles, array $parts = []): string
{
    return docxWithParts([
        'word/_rels/document.xml.rels' => str_replace(
            'relationships/numbering',
            'relationships/styles',
            numberingRelationship('styles.xml'),
        ),
        'word/styles.xml' => '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . $styles . '</w:styles>',
    ] + $parts);
}

function bytesOf(string $path): string
{
    return (string) file_get_contents($path);
}

function asFile(string $bytes): string
{
    $path = temporaryDirectory() . '/out.docx';
    file_put_contents($path, $bytes);

    return $path;
}
