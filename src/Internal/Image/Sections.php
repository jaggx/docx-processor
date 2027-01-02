<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Image;

use Closure;
use Dom\Element;
use Jaggx\DocxProcessor\Internal\Document\WordXml;
use Jaggx\DocxProcessor\Internal\Package\Package;

/**
 * The page sizes, margins and columns, which the main document has for each of its sections.
 *
 * @internal
 */
final class Sections
{
    /** What Word uses for a section that does not say it, in twips: a Letter page with margins of an inch. */
    private const int DEFAULT_PAGE_WIDTH = 12240;

    private const int DEFAULT_PAGE_HEIGHT = 15840;

    private const int DEFAULT_MARGIN = 1440;

    private const int DEFAULT_COLUMN_SPACE = 720;

    public function __construct(private readonly Package $package, private readonly WordXml $xml)
    {
    }

    /**
     * @return Closure(Element): TextArea gives the space on the page at a paragraph of this part
     */
    public function textAreaIn(string $part): Closure
    {
        return $part === $this->package->mainPart
            ? $this->textAreaAt(...)
            : fn (): TextArea => $this->textAreaOf($part);
    }

    /**
     * @return TextArea the space in a column at this paragraph of the main document
     */
    private function textAreaAt(Element $paragraph): TextArea
    {
        // The properties of a section are at its end.
        $section = $this->xml->elements('(w:pPr/w:sectPr | following::w:sectPr)[1]', $paragraph)[0] ?? null;
        $area = $this->textArea($section);

        return new TextArea($this->columnWidth($section, $area->width), $area->height);
    }

    /**
     * @return TextArea the space in a header or footer, in the smallest of the sections that have it
     */
    private function textAreaOf(string $part): TextArea
    {
        $current = [];
        $areas = [];

        foreach ($this->xml->elements('//w:sectPr[not(parent::w:sectPrChange)]') as $section) {
            // A section without a header or footer of its own has that of the section before it.
            foreach ($this->xml->elements('w:headerReference | w:footerReference', $section) as $reference) {
                $id = (string) $reference->getAttributeNS(WordXml::RELATIONSHIP_NAMESPACE, 'id');
                $kind = $reference->localName . WordXml::attribute($reference, 'type');
                $current[$kind] = $this->package->relatedPartById($id);
            }

            if (in_array($part, $current, true)) {
                $areas[] = $this->textArea($section);
            }
        }

        return $areas === [] ? $this->textArea(null) : new TextArea(
            min(array_column($areas, 'width')),
            min(array_column($areas, 'height')),
        );
    }

    private function textArea(?Element $section): TextArea
    {
        $margin = fn (string $side): int => $this->measure($section, 'w:pgMar', $side, self::DEFAULT_MARGIN);

        return new TextArea(
            $this->measure($section, 'w:pgSz', 'w', self::DEFAULT_PAGE_WIDTH)
                - $margin('left') - $margin('right') - $this->measure($section, 'w:pgMar', 'gutter', 0),
            // A negative margin only means that a high header or footer covers the text.
            $this->measure($section, 'w:pgSz', 'h', self::DEFAULT_PAGE_HEIGHT)
                - abs($margin('top')) - abs($margin('bottom')),
        );
    }

    /**
     * @return int the width of the narrowest column, because it is not known in which one a paragraph ends up
     */
    private function columnWidth(?Element $section, int $textWidth): int
    {
        $columns = $section === null ? [] : $this->xml->elements('w:cols/w:col', $section);

        if ($columns !== []) {
            $widths = array_map(
                static fn (Element $column): int => (int) WordXml::attribute($column, 'w'),
                $columns,
            );

            if (min($widths) > 0) {
                return min($widths);
            }
        }

        $count = max(1, $this->measure($section, 'w:cols', 'num', 1));
        $space = $this->measure($section, 'w:cols', 'space', self::DEFAULT_COLUMN_SPACE);

        return intdiv($textWidth - ($count - 1) * $space, $count);
    }

    private function measure(?Element $section, string $path, string $attribute, int $default): int
    {
        $element = $section === null ? null : $this->xml->elements($path, $section)[0] ?? null;
        $value = $element === null ? '' : WordXml::attribute($element, $attribute);

        return is_numeric($value) ? (int) $value : $default;
    }
}
