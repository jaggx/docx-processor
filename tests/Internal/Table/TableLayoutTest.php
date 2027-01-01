<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Content\Cell;
use Jaggx\DocxProcessor\Content\Table;
use Jaggx\DocxProcessor\Exception\InvalidArgument;

it('lays out spans', function (array $rows, string $expected): void {
    /** @var array<array<string|Cell>> $rows */
    expect(tableOutline(insertTable($rows, paragraph('${a}') . paragraph('y'))))->toBe($expected . "\ny\n");
})->with([
    'short rows' => [[['1'], ['2', '3', '4'], []], "1||\n2|3|4\n||"],
    'short row after a column span' => [
        fn () => [[Cell::create('1', columnSpan: 2)], ['2', '3', '4']],
        "(2)1|\n2|3|4",
    ],
    'row span at the start' => [
        fn () => [[Cell::create('1', rowSpan: 2), '2'], ['3'], ['4', '5']],
        "(restart)1|2\n(continue)|3\n4|5",
    ],
    'row span in the middle' => [
        fn () => [['1', Cell::create('2', rowSpan: 3), '3'], ['4', '5'], ['6']],
        "1|(restart)2|3\n4|(continue)|5\n6|(continue)|",
    ],
    'both spans' => [
        fn () => [[Cell::create('1', columnSpan: 2, rowSpan: 2), '2'], ['3']],
        "(2)(restart)1|2\n(2)(continue)|3",
    ],
    'neighbouring row spans' => [
        fn () => [[Cell::create('1', rowSpan: 2), Cell::create('2', rowSpan: 2)], [], ['3', '4']],
        "(restart)1|(restart)2\n(continue)|(continue)\n3|4",
    ],
    'span past the last row' => [
        fn () => [['1', '2'], [Cell::create('3', rowSpan: 9), '4']],
        "1|2\n3|4",
    ],
    'row span next to a wider row' => [
        fn () => [[Cell::create('1', rowSpan: 2)], ['2', '3']],
        "(restart)1||\n(continue)|2|3",
    ],
]);

it('rejects what is not possible', function (Closure $create): void {
    expect($create)->toThrow(InvalidArgument::class);
})->with([
    'too few column widths' => [
        fn () => insertTable(Table::create(columnWidths: [1])->addRow(['1', '2'])),
    ],
    'too many column widths' => [
        fn () => insertTable(Table::create(columnWidths: [1, 1, 1])->addRow(['1', '2'])),
    ],
    'overlapping spans' => [
        fn () => insertTable([['1', Cell::create('2', rowSpan: 2)], [Cell::create('3', columnSpan: 2)]]),
    ],
    'too many columns' => [fn () => insertTable([array_fill(0, 64, '1')])],
]);
