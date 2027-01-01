<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Image;

/**
 * The space for text, in twips.
 *
 * @internal
 */
final readonly class TextArea
{
    public int $width;

    public int $height;

    public function __construct(int $width, int $height)
    {
        // Extreme margins can leave no space at all.
        $this->width = max(1, $width);
        $this->height = max(1, $height);
    }
}
