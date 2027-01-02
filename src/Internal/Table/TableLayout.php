<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Table;

use Jaggx\DocxProcessor\Content\Cell;
use Jaggx\DocxProcessor\Content\Table;
use Jaggx\DocxProcessor\Exception\InvalidArgument;

/**
 * The rows of a table as a grid without gaps, and the widths of its columns.
 *
 * @internal
 */
final readonly class TableLayout
{
    /** The most that Word allows. */
    private const int MAX_COLUMNS = 63;

    /** @var list<list<TableSlot>> the slots of each row, from left to right */
    public array $rows;

    public int $columnCount;

    /** @var non-empty-list<int|float> the sum of the proportions before each column, and of all of them */
    private array $offsets;

    /**
     * @throws InvalidArgument if the cells overlap, there are too many columns or their number of widths is wrong
     */
    public function __construct(Table $table)
    {
        [$rows, $columnCount] = self::place($table->rows);

        if ($columnCount > self::MAX_COLUMNS) {
            throw new InvalidArgument('A table must have at most ' . self::MAX_COLUMNS . " columns, not $columnCount.");
        }

        $widths = $table->columnWidths;

        if ($columnCount > 0 && $widths !== [] && count($widths) !== $columnCount) {
            throw new InvalidArgument(
                "A table with $columnCount columns must have as many column widths, not " . count($widths) . '.',
            );
        }

        $this->rows = array_map(static fn (array $slots): array => self::fill($slots, $columnCount), $rows);
        $this->columnCount = $columnCount;
        $offsets = [0];

        foreach ($widths === [] ? array_fill(0, $columnCount, 1) : $widths as $width) {
            $offsets[] = $offsets[count($offsets) - 1] + $width;
        }

        $this->offsets = $offsets;
    }

    /**
     * @param int $total the width of the table, in any unit
     * @return int the width of the columns in the same unit, rounded so that all of them add up to the total
     */
    public function width(int $column, int $span, int $total): int
    {
        $sum = $this->offsets[count($this->offsets) - 1];
        $edge = fn (int $column): int => (int) round($total * (($this->offsets[$column] ?? $sum) / $sum));

        return $edge($column + $span) - $edge($column);
    }

    /**
     * @param list<TableRow> $rows
     * @return array{list<array<int, TableSlot>>, int} the slots of each row by their column, and the number of columns
     */
    private static function place(array $rows): array
    {
        $placed = array_fill(0, count($rows), []);
        $columnCount = 0;

        foreach ($rows as $index => $row) {
            $column = 0;

            foreach ($row->cells as $cell) {
                while (isset($placed[$index][$column])) {
                    $column += $placed[$index][$column]->cell->columnSpan;
                }

                $end = $column + $cell->columnSpan;

                $isCovered = static fn (TableSlot $slot): bool => $slot->column > $column && $slot->column < $end;

                if (array_any($placed[$index], $isCovered)) {
                    throw new InvalidArgument(
                        'A cell in row ' . ($index + 1) . ' overlaps a cell that spans rows from above.',
                    );
                }

                $last = min($index + $cell->rowSpan, count($rows)) - 1;

                for ($spanned = $index; $spanned <= $last; $spanned++) {
                    $merge = $last === $index ? null : ($spanned === $index ? 'restart' : 'continue');
                    $placed[$spanned][$column] = new TableSlot($cell, $column, $merge);
                }

                $columnCount = max($columnCount, $end);
                $column = $end;
            }
        }

        return [$placed, $columnCount];
    }

    /**
     * @param array<int, TableSlot> $slots
     * @return list<TableSlot> the slots with empty cells in the gaps
     */
    private static function fill(array $slots, int $columnCount): array
    {
        $filled = [];

        for ($column = 0; $column < $columnCount; $column += $slot->cell->columnSpan) {
            $slot = $slots[$column] ?? new TableSlot(Cell::create(), $column, null);
            $filled[] = $slot;
        }

        return $filled;
    }
}
