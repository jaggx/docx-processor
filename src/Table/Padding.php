<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Table;

use Jaggx\DocxProcessor\Length;

/**
 * The space between the borders and the text of a cell. A side that is null keeps the padding it would have had.
 */
final readonly class Padding
{
    /**
     * @internal
     */
    private function __construct(
        public ?Length $top,
        public ?Length $right,
        public ?Length $bottom,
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
