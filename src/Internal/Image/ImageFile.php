<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Image;

use Jaggx\DocxProcessor\Exception\InvalidArgument;

/**
 * The content of an image, with what a document has to know about it.
 *
 * @internal
 */
final readonly class ImageFile
{
    /** The extension and content type by the type that PHP finds. */
    private const array FORMATS = [
        IMAGETYPE_PNG => ['png', 'image/png'],
        IMAGETYPE_JPEG => ['jpeg', 'image/jpeg'],
        IMAGETYPE_GIF => ['gif', 'image/gif'],
    ];

    /** Follows from the content, so that the same image is stored once. */
    public string $id;

    /**
     * @param int<1, max> $width in pixels, as stored
     * @param int<1, max> $height in pixels, as stored
     * @param int $rotation the quarter turns to the right that put the image upright, after the mirroring
     * @param bool $isMirrored whether left and right are swapped
     */
    private function __construct(
        public string $content,
        public string $extension,
        public string $contentType,
        public int $width,
        public int $height,
        public int $rotation,
        public bool $isMirrored,
    ) {
        $this->id = 'image-' . substr(hash('sha256', $content), 0, 32);
    }

    /**
     * @throws InvalidArgument if the content is not a PNG, JPEG or GIF image
     */
    public static function fromString(string $content): self
    {
        [$width, $height, $type] = @getimagesizefromstring($content) ?: [0, 0, 0];
        [$extension, $contentType] = self::FORMATS[$type] ?? [null, null];

        if ($extension === null || $contentType === null || $width < 1 || $height < 1) {
            throw new InvalidArgument('The image is not a valid PNG, JPEG or GIF file.');
        }

        [$rotation, $isMirrored] = match ($type === IMAGETYPE_JPEG ? JpegOrientation::read($content) : 1) {
            2 => [0, true],
            3 => [2, false],
            4 => [2, true],
            5 => [3, true],
            6 => [1, false],
            7 => [1, true],
            8 => [3, false],
            default => [0, false],
        };

        return new self($content, $extension, $contentType, $width, $height, $rotation, $isMirrored);
    }

    /**
     * Whether the width of the upright image is the height of the stored one.
     */
    public function isSideways(): bool
    {
        return $this->rotation % 2 === 1;
    }

    /**
     * @return array{int<1, max>, int<1, max>} the width and height of the upright image, in pixels
     */
    public function uprightSize(): array
    {
        return $this->isSideways() ? [$this->height, $this->width] : [$this->width, $this->height];
    }
}
