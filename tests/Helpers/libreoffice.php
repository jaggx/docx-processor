<?php

declare(strict_types=1);

use Dom\Node;
use Dom\XMLDocument;
use Dom\XPath;

/**
 * Converts the document and returns the content of the new file.
 */
function convertWithLibreOffice(string $path, string $filter): string
{
    // Its own profile, because LibreOffice cannot run twice at the same time with the same one.
    $directory = temporaryDirectory();
    $arguments = ["-env:UserInstallation=file://$directory/profile", '--headless', '--convert-to', $filter];
    $arguments = [...$arguments, '--outdir', $directory . '/converted', $path];
    exec('soffice ' . implode(' ', array_map(escapeshellarg(...), $arguments)) . ' 2>&1', $output);
    $files = glob($directory . '/converted/*') ?: [];

    // Some versions report success when they cannot open the document.
    return $files === []
        ? throw new RuntimeException('LibreOffice cannot convert the document: ' . implode("\n", $output))
        : (string) file_get_contents($files[0]);
}

/**
 * Opens the document in LibreOffice and returns what it made of it, as OpenDocument XML.
 *
 * A line break has the text "|" and a tab "→".
 */
function openInLibreOffice(string $path): XPath
{
    $document = XMLDocument::createFromString(convertWithLibreOffice($path, 'fodt'));
    $xpath = new XPath($document);

    foreach (['office', 'style', 'text', 'table', 'drawing'] as $name) {
        $xpath->registerNamespace($name, "urn:oasis:names:tc:opendocument:xmlns:$name:1.0");
    }

    $xpath->registerNamespace('fo', 'urn:oasis:names:tc:opendocument:xmlns:xsl-fo-compatible:1.0');
    $xpath->registerNamespace('svg', 'urn:oasis:names:tc:opendocument:xmlns:svg-compatible:1.0');

    foreach (['line-break' => '|', 'tab' => '→'] as $name => $text) {
        foreach ($xpath->query("//text:$name") as $element) {
            $element->textContent = $text;
        }
    }

    return $xpath;
}

/**
 * @return list<string> the text of the document with the bullets and numbers that LibreOffice shows
 */
function linesInLibreOffice(string $path): array
{
    $text = convertWithLibreOffice($path, 'txt:Text (encoded):UTF8');

    return array_map(trim(...), explode("\n", trim($text, "\u{FEFF}\r\n")));
}

/**
 * @return list<string> the text of the elements or attributes
 */
function textOf(XPath $document, string $query): array
{
    $nodes = iterator_to_array($document->query($query), false);

    return array_map(static fn (Node $node): string => (string) $node->textContent, $nodes);
}

/**
 * Returns a property from the style of the first element that matches the query.
 */
function styleOf(XPath $document, string $query, string $property): string
{
    $name = textOf($document, "($query)[1]/@*[local-name() = 'style-name']")[0] ?? '';

    return textOf($document, "//style:style[@style:name = '$name']/*/@$property")[0] ?? '';
}

/**
 * @param string $length as LibreOffice writes it: in inches or centimetres, depending on the locale
 */
function centimetres(string $length): float
{
    return round((float) $length * (str_ends_with($length, 'in') ? 2.54 : 1), 1);
}
