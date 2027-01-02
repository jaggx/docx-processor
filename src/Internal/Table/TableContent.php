<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Table;

use Closure;
use Dom\Element;
use Jaggx\DocxProcessor\Content\Table;
use Jaggx\DocxProcessor\Exception\InvalidArgument;
use Jaggx\DocxProcessor\Format\Align;
use Jaggx\DocxProcessor\Format\Border;
use Jaggx\DocxProcessor\Format\Borders;
use Jaggx\DocxProcessor\Format\BorderStyle;
use Jaggx\DocxProcessor\Format\Length;
use Jaggx\DocxProcessor\Format\Padding;
use Jaggx\DocxProcessor\Format\Percentage;
use Jaggx\DocxProcessor\Format\VerticalAlign;
use Jaggx\DocxProcessor\Internal\Document\InsertedContent;
use Jaggx\DocxProcessor\Internal\Document\Styles;
use Jaggx\DocxProcessor\Internal\Document\WordXml;
use Jaggx\DocxProcessor\Internal\Text\Runs;
use Jaggx\DocxProcessor\Internal\Text\TextPiece;

/**
 * @internal
 */
final class TableContent implements InsertedContent
{
    /** The width of the grid of a table with a relative width, in twips: about the text width of an A4 page. */
    private const int NOMINAL_WIDTH = 9000;

    /** The width of a table in fiftieths of a percent, for the relative widths of its cells. */
    private const int FULL_WIDTH = 5000;

    private readonly bool $hasRelativeWidth;

    /**
     * @param TableLayout $layout the layout of $table
     * @param string|null $styleId the ID of the table style, or null for the default look
     */
    private function __construct(
        private readonly WordXml $xml,
        private readonly Runs $runs,
        private readonly Table $table,
        private readonly TableLayout $layout,
        private readonly ?string $styleId,
    ) {
        $this->hasRelativeWidth = $table->width instanceof Percentage;
    }

    /**
     * @return (Closure(WordXml, Runs): self)|null null for a table without cells
     * @throws InvalidArgument if cells overlap, or the number of columns is above 63 or not that of the column widths
     */
    public static function factory(Table $table, Styles $styles): ?Closure
    {
        $layout = new TableLayout($table);

        if ($layout->columnCount === 0) {
            return null;
        }

        $styleId = $table->style === null ? null : $styles->tableStyle($table->style);

        return static fn (WordXml $xml, Runs $runs): self => new self(
            $xml,
            $runs,
            $table,
            $layout,
            $styleId,
        );
    }

    public function create(Element $paragraph, Element $place): array
    {
        $isHeader = $this->table->rows[0]->isHeader;
        $element = $this->xml->createElement(
            'tbl',
            [],
            $this->createTableProperties($isHeader),
            $this->createGrid(),
        );

        foreach ($this->layout->rows as $index => $slots) {
            $row = $this->table->rows[$index];
            $isHeader = $isHeader && $row->isHeader;
            $element->append($this->xml->createElement(
                'tr',
                [],
                ...$this->createRowProperties($row, $isHeader),
                ...array_map(
                    fn (TableSlot $slot): Element => $this->createCell($paragraph, $place, $slot),
                    $slots,
                ),
            ));
        }

        return [$element];
    }

    private function createTableProperties(bool $hasHeader): Element
    {
        $properties = $this->xml->createElement('tblPr');

        if ($this->styleId !== null) {
            $properties->append($this->xml->createElement('tblStyle', ['val' => $this->styleId]));
        }

        $properties->append($this->createWidth('tblW', $this->table->width->value, $this->hasRelativeWidth));

        if ($this->table->align !== null) {
            $properties->append($this->createAlignment($this->table->align));
        }

        $borders = self::borders($this->table->borders, $this->styleId === null ? Border::create() : null);
        $padding = self::padding($this->table->padding, $this->styleId === null ? Length::points(5.4) : null);

        $properties->append(
            ...$this->createBorders('tblBorders', $borders),
            ...[$this->xml->createElement('tblLayout', ['type' => 'fixed'])],
            ...$this->createPadding('tblCellMar', $padding),
            ...[$this->xml->createElement('tblLook', [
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

    private function createGrid(): Element
    {
        $grid = $this->xml->createElement('tblGrid');
        $total = $this->hasRelativeWidth ? self::NOMINAL_WIDTH : $this->table->width->value;

        for ($column = 0; $column < $this->layout->columnCount; $column++) {
            $width = (string) $this->layout->width($column, 1, $total);
            $grid->append($this->xml->createElement('gridCol', ['w' => $width]));
        }

        return $grid;
    }

    /**
     * @return list<Element>
     */
    private function createRowProperties(TableRow $row, bool $isHeader): array
    {
        $properties = [];

        if (!$row->isSplittable) {
            $properties[] = $this->xml->createElement('cantSplit');
        }

        if ($row->height !== null) {
            $properties[] = $this->xml->createElement('trHeight', [
                'val' => (string) $row->height->value,
                'hRule' => $row->hasExactHeight ? 'exact' : 'atLeast',
            ]);
        }

        if ($isHeader) {
            $properties[] = $this->xml->createElement('tblHeader');
        }

        return $properties === [] ? [] : [$this->xml->createElement('trPr', [], ...$properties)];
    }

    private function createCell(Element $paragraph, Element $place, TableSlot $slot): Element
    {
        $cell = $slot->cell;
        $paragraphs = $slot->merge === 'continue' || $cell->paragraphs === [] ? [[]] : $cell->paragraphs;

        return $this->xml->createElement(
            'tc',
            [],
            $this->createCellProperties($slot),
            ...array_map(
                fn (array $pieces): Element => $this->createParagraph($paragraph, $place, $pieces, $cell->align),
                $paragraphs,
            ),
        );
    }

    private function createCellProperties(TableSlot $slot): Element
    {
        $cell = $slot->cell;
        $total = $this->hasRelativeWidth ? self::FULL_WIDTH : $this->table->width->value;
        $width = $this->layout->width($slot->column, $cell->columnSpan, $total);
        $properties = $this->xml->createElement(
            'tcPr',
            [],
            $this->createWidth('tcW', $width, $this->hasRelativeWidth),
        );

        if ($cell->columnSpan > 1) {
            $span = (string) $cell->columnSpan;
            $properties->append($this->xml->createElement('gridSpan', ['val' => $span]));
        }

        if ($slot->merge !== null) {
            $properties->append($this->xml->createElement('vMerge', ['val' => $slot->merge]));
        }

        $borders = self::borders($cell->borders);
        unset($borders['insideH'], $borders['insideV']);
        $properties->append(...$this->createBorders('tcBorders', $borders));

        if ($cell->background !== null) {
            $properties->append($this->xml->createElement(
                'shd',
                ['val' => 'clear', 'color' => 'auto', 'fill' => $cell->background],
            ));
        }

        $properties->append(...$this->createPadding('tcMar', self::padding($cell->padding)));

        if ($cell->verticalAlign !== null) {
            $properties->append($this->xml->createElement('vAlign', ['val' => match ($cell->verticalAlign) {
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
        $new = $this->xml->createElement('p');

        foreach ($this->xml->elements('w:pPr/w:pStyle', $paragraph) as $style) {
            $this->xml->insertInOrder($this->xml->properties($new, 'pPr'), $style->cloneNode(true));
        }

        if ($align !== null) {
            $this->xml->insertInOrder($this->xml->properties($new, 'pPr'), $this->createAlignment($align));
        }

        $this->runs->fill($new, $place, $pieces);

        return $new;
    }

    private function createWidth(string $name, int $width, bool $isPercent = false): Element
    {
        return $this->xml->createElement($name, ['w' => (string) $width, 'type' => $isPercent ? 'pct' : 'dxa']);
    }

    private function createAlignment(Align $align): Element
    {
        return $this->xml->createElement('jc', ['val' => match ($align) {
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
    private function createBorders(string $name, array $borders): array
    {
        $sides = [];

        foreach ($borders as $side => $border) {
            $sides[] = $this->xml->createElement(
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

        return $sides === [] ? [] : [$this->xml->createElement($name, [], ...$sides)];
    }

    /**
     * @param array<string, Length> $padding
     * @return list<Element> one element, or none without padding
     */
    private function createPadding(string $name, array $padding): array
    {
        $sides = [];

        foreach ($padding as $side => $length) {
            $sides[] = $this->createWidth($side, $length->value);
        }

        return $sides === [] ? [] : [$this->xml->createElement($name, [], ...$sides)];
    }
}
