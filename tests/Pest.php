<?php

declare(strict_types=1);

use Dom\Element;
use Dom\XMLDocument;
use Dom\XPath;
use Jaggx\DocxProcessor\Content\Cell;
use Jaggx\DocxProcessor\Content\Image;
use Jaggx\DocxProcessor\Content\RichText;
use Jaggx\DocxProcessor\Content\Table;
use Jaggx\DocxProcessor\Template;

const TABLE = '<w:tbl><w:tblPr/><w:tblGrid/><w:tr><w:tc><w:p/></w:tc></w:tr></w:tbl>';
const RED_RUN = '<w:r><w:rPr><w:color w:val="FF0000"/></w:rPr><w:t xml:space="preserve">X</w:t></w:r>';
const WORD = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
const COMPATIBILITY = 'http://schemas.openxmlformats.org/markup-compatibility/2006';
const BULLETS = '<w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr>';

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
    $document->schemaValidate(__DIR__ . '/Schemas/wordprocessingml.xsd');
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

/**
 * Saves the document, checks the parts that differ from the template and returns the path.
 */
function save(Template $document, string $template): string
{
    $output = temporaryDirectory() . '/out.docx';
    $document->saveAs($output);

    expectValidChanges($template, $output);

    return $output;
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
 * @param array<string, string|RichText> $values
 */
function fill(string $template, array $values): string
{
    $document = Template::open($template);

    foreach ($values as $name => $value) {
        $document->setText($name, $value);
    }

    return save($document, $template);
}

/**
 * @param Closure(Template): mixed $edit
 */
function editBody(string $body, Closure $edit): string
{
    $template = docxWithBody($body);
    $document = Template::open($template);
    $edit($document);
    $xml = readPart(save($document, $template));

    return (string) preg_replace('~^.*<w:body>|<w:sectPr(?!.*<w:sectPr).*$~s', '', $xml);
}

function fillBody(string $body, string|RichText $value, string $name = 'a'): string
{
    return editBody($body, static fn (Template $document): Template => $document->setText($name, $value));
}

/**
 * @param array<string|RichText> $values
 */
function fillAtOnce(string $body, array $values): string
{
    return editBody($body, static fn (Template $document): Template => $document->setMultipleText($values));
}

function formatRun(string $properties, RichText $value): string
{
    $body = '<w:p><w:r><w:rPr>' . $properties . '</w:rPr><w:t>${a}</w:t></w:r></w:p>';

    return (string) preg_replace('~^.*?<w:rPr>|</w:rPr>.*$~s', '', fillBody($body, $value));
}

function documentXml(string $body): string
{
    return '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" '
        . 'xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006" '
        . 'xmlns:w14="http://schemas.microsoft.com/office/word/2010/wordml" mc:Ignorable="w14">'
        . '<w:body>' . $body . '</w:body></w:document>';
}

function paragraph(string $text): string
{
    return '<w:p><w:r><w:t>' . $text . '</w:t></w:r></w:p>';
}

/**
 * Creates a run with a text box as Word writes it: a shape, and a copy for programs that only know older shapes.
 */
function textBox(
    string $content,
    string $bodyProperties = '<wps:bodyPr/>',
    string $textBoxAttributes = '',
    string $style = 'width:200pt;height:100pt',
): string {
    return '<w:r><mc:AlternateContent><mc:Choice '
        . 'xmlns:wps="http://schemas.microsoft.com/office/word/2010/wordprocessingShape" Requires="wps">'
        . '<w:drawing><wp:inline xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing">'
        . '<wp:extent cx="2540000" cy="1270000"/><wp:docPr id="1" name="Text Box 1"/>'
        . '<a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
        . '<a:graphicData uri="http://schemas.microsoft.com/office/word/2010/wordprocessingShape">'
        . '<wps:wsp><wps:cNvSpPr txBox="1"/><wps:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="2540000" cy="1270000"/>'
        . '</a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></wps:spPr><wps:txbx><w:txbxContent>' . $content
        . '</w:txbxContent></wps:txbx>' . $bodyProperties . '</wps:wsp></a:graphicData></a:graphic></wp:inline>'
        . '</w:drawing></mc:Choice><mc:Fallback>' . oldTextBox($content, $style, $textBoxAttributes)
        . '</mc:Fallback></mc:AlternateContent></w:r>';
}

/**
 * Creates the w:pict of a text box as Word wrote it before 2010.
 */
function oldTextBox(string $content, string $style = '', string $attributes = ''): string
{
    return '<w:pict><v:shape xmlns:v="urn:schemas-microsoft-com:vml" style="' . $style . '"><v:textbox' . $attributes
        . '><w:txbxContent>' . $content . '</w:txbxContent></v:textbox></v:shape></w:pict>';
}

/**
 * Returns the text of the edited body, one line per paragraph.
 *
 * @param Closure(Template): mixed $edit
 */
function editBlocks(Closure $edit, string $fixture = 'blocks.docx'): string
{
    $document = Template::open(fixture($fixture));
    $edit($document);

    return strip_tags(str_replace('</w:p>', "\n", readPart(save($document, fixture($fixture)))));
}

/**
 * Describes the edited body, one line per paragraph, with "[numId]" in front of list items.
 *
 * @param Closure(Template): mixed $edit
 */
function outline(string $body, Closure $edit): string
{
    $xml = editBody($body, $edit);
    $xml = (string) preg_replace('~<w:numPr>.*?<w:numId w:val="(\d+)"/></w:numPr>~', '[$1] ', $xml);

    return strip_tags(str_replace(['<w:br/>', '<w:p/>', '</w:p>'], ['|', "\n", "\n"], $xml));
}

/**
 * @param list<string|RichText> $items
 * @return Closure(Template): Template
 */
function bullets(array $items = ['1', '2']): Closure
{
    return static fn (Template $document): Template => $document->insertBulletList('a', $items);
}

/**
 * @return array{array<string>, string} the format of each list by its numId, and the whole part
 */
function listFormats(string $path, string $part = 'word/numbering.xml'): array
{
    $xml = readPart($path, $part);
    preg_match_all('~<w:abstractNum w:abstractNumId="(\d+)".*?<w:numFmt w:val="(\w+)"~s', $xml, $definitions);
    preg_match_all('~<w:num w:numId="(\d+)"[^>]*><w:abstractNumId w:val="(\d+)"~', $xml, $lists);
    $formats = array_combine($definitions[1], $definitions[2]);

    return [
        array_combine($lists[1], array_map(static fn (string $id): string => $formats[$id], $lists[2])),
        $xml,
    ];
}

/**
 * @param Table|array<array<string|RichText|Cell>> $table
 */
function insertTable(Table|array $table, string $body = '<w:p><w:r><w:t>${a}</w:t></w:r></w:p>'): string
{
    return editBody($body, static fn (Template $document): Template => $document->insertTable('a', $table));
}

/**
 * Describes the document, one line per row or paragraph, with the spans of each cell in front of its text.
 */
function tableOutline(string $xml): string
{
    $xml = (string) preg_replace_callback(
        '~<w:tcPr>(.*?)</w:tcPr>~',
        static fn (array $match): string => (preg_match('~<w:gridSpan w:val="(\d+)"~', $match[1], $span) === 1
            ? "($span[1])" : '') . (preg_match('~<w:vMerge w:val="(\w+)"~', $match[1], $merge) === 1
            ? "($merge[1])" : ''),
        $xml,
    );
    $xml = str_replace('<w:p/>', '<w:p></w:p>', $xml);

    return strip_tags(str_replace(['</w:p></w:tc></w:tr>', '</w:p></w:tc>', '</w:p>'], ["\n", '|', "\n"], $xml));
}

/**
 * @return list<string> the content of each element with this name
 */
function contents(string $xml, string $name): array
{
    preg_match_all("~<w:$name>(.*?)</w:$name>~s", $xml, $matches);

    return $matches[1];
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

function png(int $width = 96, int $height = 48): string
{
    $chunk = static fn (string $type, string $data): string
        => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));

    return "\x89PNG\r\n\x1A\n" . $chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 0, 0, 0, 0))
        . $chunk('IDAT', (string) gzcompress(str_repeat("\0" . str_repeat("\x80", $width), $height)))
        . $chunk('IEND', '');
}

/**
 * Creates the segments of a JPEG image that say its size and orientation, without image data.
 */
function jpeg(int $width, int $height, int $orientation, bool $isLittleEndian = false): string
{
    [$short, $long] = $isLittleEndian ? ['v', 'V'] : ['n', 'N'];
    $tiff = ($isLittleEndian ? 'II' : 'MM') . pack($short . $long, 42, 8) . pack($short, 2)
        . pack("$short$short$long$short$short", 0x0100, 3, 1, 9, 0)
        . pack("$short$short$long$short$short", 0x0112, 3, 1, $orientation, 0) . pack($long, 0);
    $segment = static fn (string $marker, string $data): string
        => "\xFF" . $marker . pack('n', strlen($data) + 2) . $data;

    return "\xFF\xD8" . $segment("\xE0", "JFIF\0\1\1\0\0\1\0\1\0\0") . $segment("\xE1", "Exif\0\0" . $tiff)
        . $segment("\xC0", pack('Cnn', 8, $height, $width) . "\1\1\x11\0") . "\xFF\xD9";
}

function imageBody(Image $image, string $body = '<w:p><w:r><w:t>${a}</w:t></w:r></w:p>'): string
{
    return editBody($body, static fn (Template $document): Template => $document->setImage('a', $image));
}

/**
 * @return list<array{int, int}> the width and height of each image in the XML, in twips
 */
function imageSizes(string $xml): array
{
    preg_match_all('~<wp:extent cx="(\d+)" cy="(\d+)"/>~', $xml, $matches, PREG_SET_ORDER);

    return array_map(
        static fn (array $match): array => [intdiv((int) $match[1], 635), intdiv((int) $match[2], 635)],
        $matches,
    );
}

/**
 * @return list<array{int, int}> the size of the image in each text box, in twips
 */
function sizesInTextBoxes(string $body, int $width = 2000, int $height = 1000): array
{
    $xml = imageBody(Image::fromString(png($width, $height)), $body);

    return array_merge(...array_map(imageSizes(...), contents($xml, 'txbxContent')));
}

/**
 * @return list<string> the names of the images in the document
 */
function mediaFiles(string $path): array
{
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::RDONLY);
    $names = [];

    for ($index = 0; $index < $zip->numFiles; $index++) {
        $names[] = (string) $zip->getNameIndex($index);
    }

    $zip->close();

    return array_values(array_filter($names, static fn (string $name): bool => str_contains($name, 'media/')));
}

/**
 * @param list<string> $definitions the types and groups that make up the element
 * @return list<string> the names of the children, in the order of the schema
 */
function schemaChildren(array $definitions): array
{
    $schema = XMLDocument::createFromFile(__DIR__ . '/Schemas/ecma-376/wml.xsd');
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
