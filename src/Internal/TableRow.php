<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal;

use Jaggx\DocxProcessor\Cell;
use Jaggx\DocxProcessor\Length;

/**
 * @internal
 */
final readonly class TableRow
{
    /**
     * @param list<Cell> $cells
     */
    public function __construct(
        public array $cells,
        public bool $isHeader,
        public bool $isSplittable,
        public ?Length $height,
        public bool $hasExactHeight,
    ) {
    }
}
