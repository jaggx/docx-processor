<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Content;

use Jaggx\DocxProcessor\Exception\InvalidArgument;
use Jaggx\DocxProcessor\Format\Align;
use Jaggx\DocxProcessor\Format\Borders;
use Jaggx\DocxProcessor\Format\Padding;
use Jaggx\DocxProcessor\Format\VerticalAlign;
use Jaggx\DocxProcessor\Internal\Color;
use Jaggx\DocxProcessor\Internal\Text\TextPiece;

/**
 * A table cell. An option that is null follows the table and the Placeholder.
 */
final readonly class Cell
{
    /**
     * @param list<list<TextPiece>> $paragraphs
     */
    private function __construct(
        /** @internal */
        public array $paragraphs,
        /** @internal */
        public int $columnSpan,
        /** @internal */
        public int $rowSpan,
        /** @internal */
        public ?Align $align,
        /** @internal */
        public ?VerticalAlign $verticalAlign,
        /** @internal */
        public ?string $background,
        /** @internal */
        public ?Borders $borders,
        /** @internal */
        public ?Padding $padding,
    ) {
    }

    /**
     * In literal text, "\n" becomes a line break and "\t" a tab.
     *
     * @param string|RichText|array<string|RichText> $text an array has a paragraph in each item
     * @param int $rowSpan the rows below leave out the cell; what goes past the last row is cut off
     * @param string|null $background six hex digits, with or without a leading "#"
     * @throws InvalidArgument if a span is below 1 or the background is not possible
     */
    public static function create(
        string|RichText|array $text = '',
        int $columnSpan = 1,
        int $rowSpan = 1,
        ?Align $align = null,
        ?VerticalAlign $verticalAlign = null,
        ?string $background = null,
        ?Borders $borders = null,
        ?Padding $padding = null,
    ): self {
        if ($columnSpan < 1 || $rowSpan < 1) {
            throw new InvalidArgument('A cell must span at least one column and one row.');
        }

        return new self(
            array_merge(...array_map(TextPiece::paragraphsFrom(...), is_array($text) ? array_values($text) : [$text])),
            $columnSpan,
            $rowSpan,
            $align,
            $verticalAlign,
            $background === null ? null : Color::hex($background),
            $borders,
            $padding,
        );
    }
}
