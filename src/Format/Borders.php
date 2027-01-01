<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Format;

/**
 * The borders of a table or cell. A side that is null keeps the border it would have had.
 */
final readonly class Borders
{
    /**
     * @internal
     */
    private function __construct(
        public ?Border $top,
        public ?Border $right,
        public ?Border $bottom,
        public ?Border $left,
        public ?Border $insideHorizontal,
        public ?Border $insideVertical,
    ) {
    }

    /**
     * @param Border|null $insideHorizontal the lines between the rows of a table; a cell ignores it
     * @param Border|null $insideVertical the lines between the columns of a table; a cell ignores it
     */
    public static function create(
        ?Border $top = null,
        ?Border $right = null,
        ?Border $bottom = null,
        ?Border $left = null,
        ?Border $insideHorizontal = null,
        ?Border $insideVertical = null,
    ): self {
        return new self($top, $right, $bottom, $left, $insideHorizontal, $insideVertical);
    }

    public static function all(Border $border): self
    {
        return new self($border, $border, $border, $border, $border, $border);
    }

    public static function none(): self
    {
        return self::all(Border::create(BorderStyle::None));
    }
}
