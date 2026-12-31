<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal;

use Dom\Element;
use Jaggx\DocxProcessor\Align;
use Jaggx\DocxProcessor\Border;
use Jaggx\DocxProcessor\Borders;
use Jaggx\DocxProcessor\BorderStyle;
use Jaggx\DocxProcessor\Length;
use Jaggx\DocxProcessor\Padding;
use Jaggx\DocxProcessor\Table;
use Jaggx\DocxProcessor\VerticalAlign;

/**
 * Puts tables in the place of Placeholders.
 *
 * @internal
 */
final class Tables
{
    /** The width of the grid of a table with a relative width, in twips: about the text width of an A4 page. */
    private const int NOMINAL_WIDTH = 9000;

    /** The width of a table in fiftieths of a percent, for the relative widths of its cells. */
    private const int FULL_WIDTH = 5000;

    private readonly ParagraphSplitter $splitter;

    private readonly Runs $runs;

    public function __construct(private readonly WordXml $xml)
    {
        $this->splitter = new ParagraphSplitter($xml);
        $this->runs = new Runs($xml);
    }

    /**
     * Splits the paragraph at each of the runs and puts a copy of the table in the place of the run.
     *
     * @param list<Element> $places runs in the paragraph without content, in the order of the document
     * @param string|null $styleId the ID of the table style, or null for the default look
     * @return bool whether there was a table to insert
     */
    public function insert(
        Element $paragraph,
        array $places,
        Table $table,
        TableLayout $layout,
        ?string $styleId,
    ): bool {
        return $this->splitter->insert(
            $paragraph,
            $places,
            fn (Element $place, Element $paragraph): array
                => [$this->createTable($paragraph, $place, $table, $layout, $styleId)],
        );
    }

    private function createTable(
        Element $paragraph,
        Element $place,
        Table $table,
        TableLayout $layout,
        ?string $styleId,
    ): Element {
        $isHeader = $table->rows[0]->isHeader;
        $element = $this->xml->createElement(
            $paragraph,
            'tbl',
            [],
            $this->createTableProperties($paragraph, $table, $styleId, $isHeader),
            $this->createGrid($paragraph, $table, $layout),
        );

        foreach ($layout->rows as $index => $slots) {
            $row = $table->rows[$index];
            $isHeader = $isHeader && $row->isHeader;
            $element->append($this->xml->createElement(
                $paragraph,
                'tr',
                [],
                ...$this->createRowProperties($paragraph, $isHeader, $row->isSplittable),
                ...array_map(
                    fn (TableSlot $slot): Element => $this->createCell($paragraph, $place, $table, $layout, $slot),
                    $slots,
                ),
            ));
        }

        return $element;
    }

    private function createTableProperties(
        Element $paragraph,
        Table $table,
        ?string $styleId,
        bool $hasHeader,
    ): Element {
        $properties = $this->xml->createElement($paragraph, 'tblPr');

        if ($styleId !== null) {
            $properties->append($this->xml->createElement($paragraph, 'tblStyle', ['val' => $styleId]));
        }

        $properties->append($this->createWidth($paragraph, 'tblW', $table->width->value, $table->width->isPercent));

        if ($table->align !== null) {
            $properties->append($this->createAlignment($paragraph, $table->align));
        }

        $borders = self::borders($table->borders, $styleId === null ? Border::create() : null);
        $padding = self::padding($table->padding, $styleId === null ? Length::points(5.4) : null);

        $properties->append(
            ...$this->createBorders($paragraph, 'tblBorders', $borders),
            ...[$this->xml->createElement($paragraph, 'tblLayout', ['type' => 'fixed'])],
            ...$this->createPadding($paragraph, 'tblCellMar', $padding),
            ...[$this->xml->createElement($paragraph, 'tblLook', [
                // Word 2007 only reads this sum of the attributes below.
                'val' => $hasHeader ? '0420' : '0400',
                'firstRow' => $hasHeader ? '1' : '0',
                'lastRow' => '0',
                'firstColumn' => '0',
                'lastColumn' => '0',
                'noHBand' => '0',
                'noVBand' => '1',
            ])],
        );

        return $properties;
    }

    private function createGrid(Element $paragraph, Table $table, TableLayout $layout): Element
    {
        $grid = $this->xml->createElement($paragraph, 'tblGrid');
        $total = $table->width->isPercent ? self::NOMINAL_WIDTH : $table->width->value;

        for ($column = 0; $column < $layout->columnCount; $column++) {
            $width = (string) $layout->width($column, 1, $total);
            $grid->append($this->xml->createElement($paragraph, 'gridCol', ['w' => $width]));
        }

        return $grid;
    }

    /**
     * @return list<Element>
     */
    private function createRowProperties(Element $paragraph, bool $isHeader, bool $isSplittable): array
    {
        $names = [...($isSplittable ? [] : ['cantSplit']), ...($isHeader ? ['tblHeader'] : [])];

        return $names === [] ? [] : [$this->xml->createElement(
            $paragraph,
            'trPr',
            [],
            ...array_map(fn (string $name): Element => $this->xml->createElement($paragraph, $name), $names),
        )];
    }

    private function createCell(
        Element $paragraph,
        Element $place,
        Table $table,
        TableLayout $layout,
        TableSlot $slot,
    ): Element {
        $cell = $slot->cell;
        $paragraphs = $slot->merge === 'continue' || $cell->paragraphs === [] ? [[]] : $cell->paragraphs;

        return $this->xml->createElement(
            $paragraph,
            'tc',
            [],
            $this->createCellProperties($paragraph, $table, $layout, $slot),
            ...array_map(
                fn (array $pieces): Element => $this->createParagraph($paragraph, $place, $pieces, $cell->align),
                $paragraphs,
            ),
        );
    }

    private function createCellProperties(
        Element $paragraph,
        Table $table,
        TableLayout $layout,
        TableSlot $slot,
    ): Element {
        $cell = $slot->cell;
        $total = $table->width->isPercent ? self::FULL_WIDTH : $table->width->value;
        $width = $layout->width($slot->column, $cell->columnSpan, $total);
        $properties = $this->xml->createElement(
            $paragraph,
            'tcPr',
            [],
            $this->createWidth($paragraph, 'tcW', $width, $table->width->isPercent),
        );

        if ($cell->columnSpan > 1) {
            $span = (string) $cell->columnSpan;
            $properties->append($this->xml->createElement($paragraph, 'gridSpan', ['val' => $span]));
        }

        if ($slot->merge !== null) {
            $properties->append($this->xml->createElement($paragraph, 'vMerge', ['val' => $slot->merge]));
        }

        $borders = self::borders($cell->borders);
        unset($borders['insideH'], $borders['insideV']);
        $properties->append(...$this->createBorders($paragraph, 'tcBorders', $borders));

        if ($cell->background !== null) {
            $properties->append($this->xml->createElement(
                $paragraph,
                'shd',
                ['val' => 'clear', 'color' => 'auto', 'fill' => $cell->background],
            ));
        }

        $properties->append(...$this->createPadding($paragraph, 'tcMar', self::padding($cell->padding)));

        if ($cell->verticalAlign !== null) {
            $properties->append($this->xml->createElement($paragraph, 'vAlign', ['val' => match ($cell->verticalAlign) {
                VerticalAlign::Top => 'top',
                VerticalAlign::Center => 'center',
                VerticalAlign::Bottom => 'bottom',
            }]));
        }

        return $properties;
    }

    /**
     * @param list<TextPiece> $pieces
     */
    private function createParagraph(Element $paragraph, Element $place, array $pieces, ?Align $align): Element
    {
        $new = $this->xml->createElement($paragraph, 'p');

        foreach ($this->xml->elements('w:pPr/w:pStyle', $paragraph) as $style) {
            $this->xml->properties($new, 'pPr')->append($style->cloneNode(true));
        }

        if ($align !== null) {
            $this->xml->properties($new, 'pPr')->append($this->createAlignment($paragraph, $align));
        }

        $this->runs->fill($new, $place, $pieces);

        return $new;
    }

    private function createWidth(Element $paragraph, string $name, int $width, bool $isPercent = false): Element
    {
        return $this->xml->createElement(
            $paragraph,
            $name,
            ['w' => (string) $width, 'type' => $isPercent ? 'pct' : 'dxa'],
        );
    }

    private function createAlignment(Element $paragraph, Align $align): Element
    {
        return $this->xml->createElement($paragraph, 'jc', ['val' => match ($align) {
            Align::Left => 'left',
            Align::Center => 'center',
            Align::Right => 'right',
            Align::Justify => 'both',
        }]);
    }

    /**
     * @return array<string, Border> the borders that are set by element name, in the order of the schema
     */
    private static function borders(?Borders $borders, ?Border $default = null): array
    {
        return array_filter([
            'top' => $borders->top ?? $default,
            'left' => $borders->left ?? $default,
            'bottom' => $borders->bottom ?? $default,
            'right' => $borders->right ?? $default,
            'insideH' => $borders->insideHorizontal ?? $default,
            'insideV' => $borders->insideVertical ?? $default,
        ]);
    }

    /**
     * @return array<string, Length> the sides that are set by element name, in the order of the schema
     */
    private static function padding(?Padding $padding, ?Length $defaultSide = null): array
    {
        return array_filter([
            'top' => $padding?->top,
            'left' => $padding->left ?? $defaultSide,
            'bottom' => $padding?->bottom,
            'right' => $padding->right ?? $defaultSide,
        ]);
    }

    /**
     * @param array<string, Border> $borders
     * @return list<Element> one element, or none without borders
     */
    private function createBorders(Element $paragraph, string $name, array $borders): array
    {
        $sides = [];

        foreach ($borders as $side => $border) {
            $sides[] = $this->xml->createElement(
                $paragraph,
                $side,
                $border->style === BorderStyle::None ? ['val' => 'nil'] : [
                    'val' => match ($border->style) {
                        BorderStyle::Single => 'single',
                        BorderStyle::Double => 'double',
                        BorderStyle::Dashed => 'dashed',
                        BorderStyle::Dotted => 'dotted',
                    },
                    'sz' => (string) $border->width,
                    'space' => '0',
                    'color' => $border->color ?? 'auto',
                ],
            );
        }

        return $sides === [] ? [] : [$this->xml->createElement($paragraph, $name, [], ...$sides)];
    }

    /**
     * @param array<string, Length> $padding
     * @return list<Element> one element, or none without padding
     */
    private function createPadding(Element $paragraph, string $name, array $padding): array
    {
        $sides = [];

        foreach ($padding as $side => $length) {
            $sides[] = $this->createWidth($paragraph, $side, $length->value);
        }

        return $sides === [] ? [] : [$this->xml->createElement($paragraph, $name, [], ...$sides)];
    }
}
