<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Table;

use Jaggx\DocxProcessor\Content\Cell;

/**
 * The part of a cell that is in one row.
 *
 * @internal
 */
final readonly class TableSlot
{
    /**
     * @param int $column the first column, from 0
     * @param 'restart'|'continue'|null $merge whether a cell that spans rows starts or continues here
     */
    public function __construct(public Cell $cell, public int $column, public ?string $merge)
    {
    }
}
