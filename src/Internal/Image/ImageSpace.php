<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Image;

use Closure;
use Dom\Element;
use Jaggx\DocxProcessor\Internal\Document\Styles;
use Jaggx\DocxProcessor\Internal\Document\WordXml;

/**
 * Finds how large an image can be in a paragraph.
 *
 * @internal
 */
final class ImageSpace
{
    /** The padding of a cell in Word if nothing sets it, in twips. */
    private const int DEFAULT_PADDING = 108;

    /** A whole in fiftieths of a percent. */
    private const int FULL_WIDTH = 5000;

    private readonly TextBoxSpace $textBoxSpace;

    /**
     * @param Closure(Element): TextArea $textArea the space on the page at a paragraph
     */
    public function __construct(
        private readonly WordXml $xml,
        private readonly Styles $styles,
        private readonly Closure $textArea,
    ) {
        $this->textBoxSpace = new TextBoxSpace($xml);
    }

    public function at(Element $paragraph): TextArea
    {
        $area = $this->areaAround($paragraph);
        $width = $this->widthAround($paragraph, $area->width);

        foreach ([['left', 'start'], ['right', 'end']] as $sides) {
            $width -= max(0, $this->indent($paragraph, $sides));
        }

        return new TextArea($width, $area->height);
    }

    /**
     * @return TextArea the space in the text box that contains the paragraph, or else on the page
     */
    private function areaAround(Element $paragraph): TextArea
    {
        // The outermost paragraph is the one in the text of the page.
        $anchor = $this->xml->elements('ancestor-or-self::w:p', $paragraph)[0] ?? $paragraph;
        $page = ($this->textArea)($anchor);
        $textBox = $this->xml->elements('ancestor::w:txbxContent[1]', $paragraph)[0] ?? null;

        return $textBox === null ? $page : $this->textBoxSpace->in($textBox, $page);
    }

    /**
     * @param list<string> $sides the names that an indent can have
     */
    private function indent(Element $paragraph, array $sides): int
    {
        foreach ($this->styles->paragraphProperties($this->xml, $paragraph, 'ind') as $indent) {
            foreach ($sides as $side) {
                if (WordXml::attribute($indent, $side) !== '') {
                    return (int) WordXml::attribute($indent, $side);
                }
            }
        }

        return 0;
    }

    /**
     * @return int the width inside the cell that contains the paragraph or table, or else that of the page or text box
     */
    private function widthAround(Element $element, int $areaWidth): int
    {
        // A cell around the text box does not limit what is in the text box.
        $container = 'ancestor::*[self::w:tc or self::w:txbxContent][1]';
        $cell = $this->xml->elements($container . '[self::w:tc]', $element)[0] ?? null;
        $table = $this->xml->elements('ancestor::w:tbl[1]', $element)[0] ?? null;

        if ($cell === null || $table === null) {
            return $areaWidth;
        }

        $outerWidth = $this->widthAround($table, $areaWidth);
        $tableWidth = $this->width('w:tblPr/w:tblW', $table, $outerWidth) ?? $outerWidth;
        $cellWidth = $this->width('w:tcPr/w:tcW', $cell, $tableWidth);

        return $cellWidth === null ? $outerWidth : $cellWidth
            - $this->padding($cell, $table, ['left', 'start'])
            - $this->padding($cell, $table, ['right', 'end']);
    }

    /**
     * @param int $whole what a percentage is a share of
     * @return int|null null if the width depends on the content
     */
    private function width(string $path, Element $context, int $whole): ?int
    {
        $element = $this->xml->elements($path, $context)[0] ?? null;
        $value = $element === null ? '' : WordXml::attribute($element, 'w');
        $type = $element === null ? '' : WordXml::attribute($element, 'type');

        $width = match (true) {
            str_ends_with($value, '%') => (int) ((float) $value / 100 * $whole),
            $type === 'pct' => (int) ((float) $value / self::FULL_WIDTH * $whole),
            $type === 'dxa', $type === '' => (int) $value,
            default => 0,
        };

        return $width > 0 ? $width : null;
    }

    /**
     * @param list<string> $sides the names that a side can have
     */
    private function padding(Element $cell, Element $table, array $sides): int
    {
        $style = $this->xml->elements('w:tblPr/w:tblStyle', $table)[0] ?? null;
        $side = '*[' . implode(' or ', array_map(static fn (string $name): string => "self::w:$name", $sides)) . ']';
        $padding = $this->xml->elements('w:tcPr/w:tcMar/' . $side, $cell)[0]
            ?? $this->xml->elements('w:tblPr/w:tblCellMar/' . $side, $table)[0]
            ?? $this->styles->properties(
                'table',
                $style === null ? '' : WordXml::attribute($style, 'val'),
                'w:tblPr/w:tblCellMar/' . $side,
            )[0]
            ?? null;

        return $padding === null ? self::DEFAULT_PADDING : (int) WordXml::attribute($padding, 'w');
    }
}
