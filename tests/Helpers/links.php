<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Content\RichText;

const LINK_TYPE = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink';

function siteLink(string $text = 'X', string $url = 'https://example.com'): RichText
{
    return RichText::create()->addLink($text, $url);
}

/**
 * @return array<string, string> the address of each link by relationship ID
 */
function linkTargets(string $path, string $part = 'word/_rels/document.xml.rels'): array
{
    $targets = [];
    preg_match_all('~<Relationship [^>]*' . LINK_TYPE . '[^>]*>~', readPart($path, $part), $relationships);

    foreach ($relationships[0] as $relationship) {
        expect($relationship)->toContain('TargetMode="External"');
        preg_match('~ Id="([^"]*)"~', $relationship, $id);
        preg_match('~ Target="([^"]*)"~', $relationship, $target);
        $targets[$id[1] ?? ''] = html_entity_decode($target[1] ?? '');
    }

    return $targets;
}

/**
 * Describes the links as [text], without formatting.
 */
function linkOutline(string $xml): string
{
    $xml = (string) preg_replace('~<w:hyperlink[^>]*>~', '[', $xml);

    return strip_tags(str_replace(['</w:hyperlink>', '</w:p>'], [']', "\n"], $xml));
}
