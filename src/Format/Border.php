<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Format;

use Jaggx\DocxProcessor\Exception\InvalidArgument;
use Jaggx\DocxProcessor\Internal\Color;

final readonly class Border
{
    /**
     * @param int $width in eighths of a point
     */
    private function __construct(
        /** @internal */
        public BorderStyle $style,
        /** @internal */
        public int $width,
        /** @internal */
        public ?string $color,
    ) {
    }

    /**
     * @param int|float $width in points, from 0.25 to 12 in steps of 0.125
     * @param string|null $color six hex digits, with or without a leading "#", or null for the automatic color
     * @throws InvalidArgument if the width or color is not possible
     */
    public static function create(
        BorderStyle $style = BorderStyle::Single,
        int|float $width = 0.5,
        ?string $color = null,
    ): self {
        // Written so that NAN fails too.
        if (!($width >= 0.25 && $width <= 12) || floor($width * 8) !== (float) ($width * 8)) {
            $width = var_export($width, true);

            throw new InvalidArgument(
                "A border width must be between 0.25 and 12 points in steps of 0.125, not $width.",
            );
        }

        return new self($style, (int) ($width * 8), $color === null ? null : Color::hex($color));
    }
}
