<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor;

use Jaggx\DocxProcessor\Exception\InvalidArgument;
use Jaggx\DocxProcessor\Internal\ImageFile;

/**
 * A PNG, JPEG or GIF image. The other side of an image with only a width or height follows its proportions.
 *
 * Without a size, the image has 96 pixels per inch, or less if it would not fit in the space for text.
 */
final readonly class Image
{
    /**
     * @internal
     * @param Length|null $width null if the height is null too
     * @param Length|null $height null if the width is null too
     */
    private function __construct(
        public ImageFile $file,
        public ?Length $width,
        public ?Length $height,
        public string $description,
    ) {
    }

    /**
     * Reads the image immediately, so the file is not needed afterwards.
     *
     * @param string $description the alternative text, for people who cannot see the image
     * @throws InvalidArgument if the file is not a readable image or the size is not possible
     */
    public static function fromFile(
        string $path,
        ?Length $width = null,
        ?Length $height = null,
        string $description = '',
    ): self {
        $content = is_file($path) ? @file_get_contents($path) : false;

        if ($content === false) {
            throw new InvalidArgument("The image \"$path\" does not exist or is not readable.");
        }

        return self::fromString($content, $width, $height, $description);
    }

    /**
     * @param string $content the bytes of an image file
     * @param string $description the alternative text, for people who cannot see the image
     * @throws InvalidArgument if the content is not an image or the size is not possible
     */
    public static function fromString(
        string $content,
        ?Length $width = null,
        ?Length $height = null,
        string $description = '',
    ): self {
        $file = ImageFile::fromString($content);

        if ($width?->isPercent === true || $height?->isPercent === true) {
            throw new InvalidArgument('The size of an image cannot be a percentage.');
        }

        [$pixelWidth, $pixelHeight] = $file->uprightSize();
        $scaledWidth = $width ?? $height?->times($pixelWidth / $pixelHeight);
        $scaledHeight = $height ?? $width?->times($pixelHeight / $pixelWidth);

        if ($scaledWidth?->value === 0 || $scaledHeight?->value === 0) {
            throw new InvalidArgument('The width and height of an image must be more than 0.');
        }

        return new self($file, $scaledWidth, $scaledHeight, $description);
    }

    /**
     * @param string $base64 the bytes of an image file in base64, or a data URI with them
     * @param string $description the alternative text, for people who cannot see the image
     * @throws InvalidArgument if the content is not an image in base64 or the size is not possible
     */
    public static function fromBase64(
        string $base64,
        ?Length $width = null,
        ?Length $height = null,
        string $description = '',
    ): self {
        $content = base64_decode((string) preg_replace('~^\s*data:[^,]*;base64,~i', '', $base64), true);

        if ($content === false) {
            throw new InvalidArgument('The image is not valid base64.');
        }

        return self::fromString($content, $width, $height, $description);
    }
}
