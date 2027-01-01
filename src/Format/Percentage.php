<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Format;

use Jaggx\DocxProcessor\Exception\InvalidArgument;

/**
 * A share of the available width, for the width of a table.
 */
final readonly class Percentage
{
    /**
     * @internal
     * @param int $value in fiftieths of a percent
     */
    private function __construct(public int $value)
    {
    }

    /**
     * @throws InvalidArgument if the percentage is not between 0 and 100
     */
    public static function create(int|float $percentage): self
    {
        // Written so that NAN fails too.
        if (!($percentage >= 0 && $percentage <= 100)) {
            throw new InvalidArgument('A percentage must be between 0 and 100.');
        }

        return new self((int) round($percentage * 50));
    }
}
