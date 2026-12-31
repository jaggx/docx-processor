<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal;

use Jaggx\DocxProcessor\Exception\InvalidArgument;

/**
 * @internal
 */
final class Color
{
    /**
     * @throws InvalidArgument if the colour is not possible
     */
    public static function hex(string $color): string
    {
        if (preg_match('/^#?([0-9a-f]{6})$/Di', $color, $match) !== 1) {
            throw new InvalidArgument("The colour \"$color\" is not six hex digits.");
        }

        return strtoupper($match[1]);
    }
}
