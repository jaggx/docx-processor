<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Content;

use Jaggx\DocxProcessor\Exception\InvalidArgument;
use Jaggx\DocxProcessor\Format\Align;
use Jaggx\DocxProcessor\Format\Borders;
use Jaggx\DocxProcessor\Format\Length;
use Jaggx\DocxProcessor\Format\Padding;
use Jaggx\DocxProcessor\Format\Percentage;
use Jaggx\DocxProcessor\Internal\Table\TableRow;

final class Table
{
    /**
     * @internal
     * @var list<TableRow>
     */
    public private(set) array $rows = [];

    /**
     * @param list<int|float> $columnWidths
     */
    private function __construct(
        /** @internal */
        public readonly ?string $style,
        /** @internal */
        public readonly array $columnWidths,
        /** @internal */
        public readonly Length|Percentage $width,
        /** @internal */
        public readonly ?Align $align,
        /** @internal */
        public readonly ?Borders $borders,
        /** @internal */
        public readonly ?Padding $padding,
    ) {
    }

    /**
     * Without a style, or with one that is not in the Template, the table has thin borders.
     *
     * @param string|null $style the name or ID of a table style in the Template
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
                $columnWidth = var_export($columnWidth, true);

                throw new InvalidArgument("The proportion of a column must be finite and above 0, not $columnWidth.");
            }
        }

        $width ??= Percentage::create(100);

        if ($width->value === 0) {
            throw new InvalidArgument('The width of a table must be above 0.');
        }

        if ($align === Align::Justify) {
            throw new InvalidArgument('The alignment of a table must be left, center or right.');
        }

        return new self($style, array_values($columnWidths), $width, $align, $borders, $padding);
    }

    /**
     * Adds a row. One with fewer columns than the widest row is filled with empty cells.
     *
     * @param array<string|RichText|Cell> $cells
     * @param bool $header repeats the row on every page, if it is at the top of the table
     * @param bool $splittable whether a page can end inside the row
     * @param Length|null $height the least height, or the height of the content if left out
     * @param bool $exactHeight cuts off what does not fit in the height
     * @throws InvalidArgument if the height is 0, or exact but left out
     */
    public function addRow(
        array $cells,
        bool $header = false,
        bool $splittable = true,
        ?Length $height = null,
        bool $exactHeight = false,
    ): self {
        if ($height?->value === 0) {
            throw new InvalidArgument('The height of a row must be above 0.');
        }

        if ($exactHeight && $height === null) {
            throw new InvalidArgument('A row with an exact height must have a height.');
        }

        $cells = array_map(
            static fn (string|RichText|Cell $cell): Cell => $cell instanceof Cell ? $cell : Cell::create($cell),
            array_values($cells),
        );
        $this->rows[] = new TableRow($cells, $header, $splittable, $height, $exactHeight);

        return $this;
    }
}
