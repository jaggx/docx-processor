<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Format;

use Jaggx\DocxProcessor\Exception\InvalidArgument;
use Jaggx\DocxProcessor\Internal\Color;

final readonly class Border
{
    /**
     * @internal
     * @param int $width in eighths of a point
     */
    private function __construct(public BorderStyle $style, public int $width, public ?string $color)
    {
    }

    /**
     * @param int|float $width in points, from 0.25 to 12 in steps of 0.125
     * @param string|null $color six hex digits, with or without a leading "#", or null for the automatic colour
     * @throws InvalidArgument if the width or colour is not possible
     */
    public static function create(
        BorderStyle $style = BorderStyle::Single,
        int|float $width = 0.5,
        ?string $color = null,
    ): self {
        // Written so that NAN fails too.
        if (!($width >= 0.25 && $width <= 12) || floor($width * 8) !== (float) ($width * 8)) {
            $width = var_export($width, true);

            throw new InvalidArgument("The border width $width is not between 0.25 and 12 points in steps of 0.125.");
        }

        return new self($style, (int) ($width * 8), $color === null ? null : Color::hex($color));
    }
}
