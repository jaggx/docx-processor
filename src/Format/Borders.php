<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Format;

/**
 * The borders of a table or cell. A side that is null keeps the border it would have had.
 */
final readonly class Borders
{
    private function __construct(
        /** @internal */
        public ?Border $top,
        /** @internal */
        public ?Border $right,
        /** @internal */
        public ?Border $bottom,
        /** @internal */
        public ?Border $left,
        /** @internal */
        public ?Border $insideHorizontal,
        /** @internal */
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
