<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Package;

use Jaggx\DocxProcessor\Internal\Image\ImageFile;

/**
 * The new content of a part, with what it refers to.
 *
 * @internal
 */
final readonly class ChangedPart
{
    /**
     * @param array<string, ImageFile> $images the added images by relationship ID
     * @param array<string, string> $links the addresses of the added links by relationship ID
     */
    public function __construct(public string $xml, public array $images = [], public array $links = [])
    {
    }
}
