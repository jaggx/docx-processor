<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Format;

/**
 * The space between the borders and the text of a cell. A side that is null keeps the padding it would have had.
 */
final readonly class Padding
{
    private function __construct(
        /** @internal */
        public ?Length $top,
        /** @internal */
        public ?Length $right,
        /** @internal */
        public ?Length $bottom,
        /** @internal */
        public ?Length $left,
    ) {
    }

    public static function create(
        ?Length $top = null,
        ?Length $right = null,
        ?Length $bottom = null,
        ?Length $left = null,
    ): self {
        return new self($top, $right, $bottom, $left);
    }

    public static function all(Length $length): self
    {
        return self::create($length, $length, $length, $length);
    }
}
