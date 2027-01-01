<?php

declare(strict_types=1);

use Dom\Element;
use Dom\XMLDocument;
use Dom\XPath;

/**
 * Finds what is wrong with a WordprocessingML part, apart from Word's own attributes that the schema does not know.
 *
 * The content of a text box is checked on its own, because the schema does not know the shapes around it.
 *
 * @return list<string>
 */
function schemaErrors(string $xml): array
{
    $document = XMLDocument::createFromString($xml);
    $errors = [];

    // From last to first, so that a text box in a text box is taken out before the outer one is checked.
    foreach (array_reverse(iterator_to_array($document->getElementsByTagNameNS(WORD, 'txbxContent'))) as $box) {
        if ($box->firstElementChild === null) {
            $errors[] = 'A text box is empty.';
        }

        $content = XMLDocument::createFromString(documentXml(''));
        $body = $content->getElementsByTagNameNS(WORD, 'body')->item(0);

        foreach (iterator_to_array($box->childNodes) as $node) {
            $body?->append($content->importNode($node, true));
        }

        $box->replaceChildren($document->createElementNS(WORD, 'w:p'));
        array_push($errors, ...schemaErrors((string) $content->saveXml()));
    }

    foreach (iterator_to_array($document->getElementsByTagNameNS(COMPATIBILITY, 'AlternateContent')) as $shape) {
        $shape->remove();
    }

    $useInternalErrors = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $document->schemaValidate(dirname(__DIR__) . '/Schemas/wordprocessingml.xsd');
    $schemaErrors = array_map(static fn (LibXMLError $error): string => trim($error->message), libxml_get_errors());
    libxml_clear_errors();
    libxml_use_internal_errors($useInternalErrors);

    $ignored = '~attribute \'\{(http://schemas\.openxmlformats\.org/markup-compatibility/2006\}Ignorable'
        . '|http://schemas\.microsoft\.com/office/word/2010/wordml\}(paraId|textId))\' is not allowed\.$~';
    array_push($errors, ...array_values(array_filter(
        $schemaErrors,
        static fn (string $error): bool => preg_match($ignored, $error) !== 1,
    )));

    // Word cannot open a cell that does not end with a paragraph, but the schema allows it.
    $xpath = new XPath($document);
    $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
    $lastBlock = '(w:p | w:tbl | w:sdt | w:customXml | w:altChunk)[last()]';

    foreach ($xpath->query("//w:tc[not({$lastBlock}[not(self::w:tbl)])]") as $cell) {
        $errors[] = 'A cell is empty or ends with a table: ' . $document->saveXml($cell);
    }

    return $errors;
}

function expectValidChanges(string $template, string $output): void
{
    $zip = new ZipArchive();
    $zip->open($output, ZipArchive::RDONLY);
    $errors = [];

    for ($index = 0; $index < $zip->numFiles; $index++) {
        $name = (string) $zip->getNameIndex($index);
        $xml = (string) $zip->getFromIndex($index);

        $isWordPart = $name !== '[Content_Types].xml' && !str_ends_with($name, '.rels')
            && !str_contains($name, 'media/');

        if ($isWordPart && $xml !== readPart($template, $name)) {
            foreach (schemaErrors($xml) as $error) {
                $errors[] = $name . ': ' . $error;
            }
        }
    }

    $zip->close();

    expect($errors)->toBe([]);
}

/**
 * @param list<string> $definitions the types and groups that make up the element
 * @return list<string> the names of the children, in the order of the schema
 */
function schemaChildren(array $definitions): array
{
    $schema = XMLDocument::createFromFile(dirname(__DIR__) . '/Schemas/ecma-376/wml.xsd');
    $xpath = new XPath($schema);
    $xpath->registerNamespace('xsd', 'http://www.w3.org/2001/XMLSchema');
    $names = [];

    foreach ($definitions as $definition) {
        foreach ($xpath->query("/xsd:schema/*[@name=\"$definition\"]//xsd:element") as $element) {
            $names[] = $element instanceof Element ? (string) $element->getAttribute('name') : '';
        }
    }

    return $names;
}
