<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor;

use Jaggx\DocxProcessor\Exception\InvalidArgument;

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

    /**
     * @throws InvalidArgument if a length is a percentage
     */
    public static function create(
        ?Length $top = null,
        ?Length $right = null,
        ?Length $bottom = null,
        ?Length $left = null,
    ): self {
        foreach ([$top, $right, $bottom, $left] as $length) {
            if ($length !== null && $length->isPercent) {
                throw new InvalidArgument('Padding cannot be a percentage.');
            }
        }

        return new self($top, $right, $bottom, $left);
    }

    /**
     * @throws InvalidArgument if the length is a percentage
     */
    public static function all(Length $length): self
    {
        return self::create($length, $length, $length, $length);
    }
}
