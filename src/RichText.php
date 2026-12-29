<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor;

use Jaggx\DocxProcessor\Exception\InvalidArgument;
use Jaggx\DocxProcessor\Internal\TextPiece;

/**
 * Text of which the pieces can have their own formatting.
 */
final class RichText
{
    /**
     * @internal
     * @var list<TextPiece>
     */
    public private(set) array $pieces = [];

    private function __construct()
    {
    }

    public static function create(): self
    {
        return new self();
    }

    /**
     * Adds a piece of literal text. "\n" becomes a line break and "\t" a tab.
     *
     * Formatting that is null follows the Placeholder, and false turns it off.
     *
     * @param string|null $color six hex digits, with or without a leading "#"
     * @param int|float|null $size in points, from 1 to 1638 in steps of 0.5
     * @throws InvalidArgument if the colour or size is not possible
     */
    public function add(
        string $text,
        ?bool $bold = null,
        ?bool $italic = null,
        ?bool $underline = null,
        ?string $color = null,
        int|float|null $size = null,
    ): self {
        $this->pieces[] = new TextPiece($text, $bold, $italic, $underline, $color, $size);

        return $this;
    }
}
