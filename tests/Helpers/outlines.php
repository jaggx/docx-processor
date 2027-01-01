<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Template;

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
