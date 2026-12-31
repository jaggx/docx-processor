<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor;

use Jaggx\DocxProcessor\Exception\InvalidArgument;
use Jaggx\DocxProcessor\Internal\TableRow;

final class Table
{
    /**
     * @internal
     * @var list<TableRow>
     */
    public private(set) array $rows = [];

    /**
     * @internal
     * @param list<int|float> $columnWidths
     */
    private function __construct(
        public readonly ?string $style,
        public readonly array $columnWidths,
        public readonly Length|Percentage $width,
        public readonly ?Align $align,
        public readonly ?Borders $borders,
        public readonly ?Padding $padding,
    ) {
    }

    /**
     * Without a style, or with one that is not in the template, the table has thin borders.
     *
     * @param string|null $style the name or ID of a table style in the template
     * @param array<int|float> $columnWidths the proportions of the columns, such as [3, 1]; equal if left out
     * @param Length|Percentage|null $width the available width if left out
     * @param Align|null $align the place of a table that does not fill the width
     * @param Padding|null $padding the padding of every cell
     * @throws InvalidArgument if a width or the alignment is not possible
     */
    public static function create(
        ?string $style = null,
        array $columnWidths = [],
        Length|Percentage|null $width = null,
        ?Align $align = null,
        ?Borders $borders = null,
        ?Padding $padding = null,
    ): self {
        foreach ($columnWidths as $columnWidth) {
            // Written so that NAN fails too.
            if (!($columnWidth > 0 && $columnWidth < INF)) {
                throw new InvalidArgument('The proportion of a column must be above 0.');
            }
        }

        $width ??= Percentage::create(100);

        if ($width->value === 0) {
            throw new InvalidArgument('The width of a table must be above 0.');
        }

        if ($align === Align::Justify) {
            throw new InvalidArgument('A table cannot be justified.');
        }

        return new self($style, array_values($columnWidths), $width, $align, $borders, $padding);
    }

    /**
     * Adds a row. One with fewer columns than the widest row is filled with empty cells.
     *
     * @param array<string|RichText|Cell> $cells
     * @param bool $header repeats the row on every page, if it is at the top of the table
     * @param bool $splittable whether a page can end inside the row
     */
    public function addRow(array $cells, bool $header = false, bool $splittable = true): self
    {
        $cells = array_map(
            static fn (string|RichText|Cell $cell): Cell => $cell instanceof Cell ? $cell : Cell::create($cell),
            array_values($cells),
        );
        $this->rows[] = new TableRow($cells, $header, $splittable);

        return $this;
    }
}
