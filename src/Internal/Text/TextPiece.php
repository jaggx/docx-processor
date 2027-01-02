<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Text;

use Jaggx\DocxProcessor\Content\RichText;
use Jaggx\DocxProcessor\Exception\InvalidArgument;
use Jaggx\DocxProcessor\Internal\Color;

/**
 * Text that is safe for XML, with the run properties that differ from those of the Placeholder.
 *
 * @internal
 */
final readonly class TextPiece
{
    /**
     * @param string $text valid XML characters, with "\n" for a line break, "\t" for a tab and "\f" for a page break
     * @param array<string, string|null> $properties the w:val of each run property, or null for none, by element name
     */
    private function __construct(
        public string $text,
        public array $properties = [],
        public ?Link $link = null,
    ) {
    }

    /**
     * @throws InvalidArgument if the color or size is not possible
     */
    public static function create(
        string $text,
        ?bool $bold = null,
        ?bool $italic = null,
        ?bool $underline = null,
        ?string $color = null,
        int|float|null $size = null,
        ?Link $link = null,
    ): self {
        $properties = [];

        // Complex scripts, such as Arabic and Hebrew, have their own properties: those that end with "Cs".
        if ($bold !== null) {
            $properties['b'] = $properties['bCs'] = $bold ? null : '0';
        }

        if ($italic !== null) {
            $properties['i'] = $properties['iCs'] = $italic ? null : '0';
        }

        if ($color !== null) {
            $properties['color'] = Color::hex($color);
        }

        if ($size !== null) {
            $properties['sz'] = $properties['szCs'] = self::halfPoints($size);
        }

        if ($underline !== null) {
            $properties['u'] = $underline ? 'single' : 'none';
        }

        return new self(self::clean($text), $properties, $link);
    }

    public static function pageBreak(): self
    {
        return new self("\f");
    }

    /**
     * @return non-empty-list<list<self>> the pieces of each paragraph
     */
    public static function paragraphsFrom(string|RichText $text): array
    {
        return is_string($text) ? [[self::create($text)]] : $text->paragraphs;
    }

    private static function halfPoints(int|float $size): string
    {
        // Written so that NAN fails too.
        if (!($size >= 1 && $size <= 1638) || floor($size * 2) !== (float) ($size * 2)) {
            $size = var_export($size, true);

            throw new InvalidArgument("A size must be between 1 and 1638 points in steps of 0.5, not $size.");
        }

        return (string) (int) ($size * 2);
    }

    /**
     * Makes the text safe for XML: normal line ends, valid UTF-8 and no characters that XML forbids.
     */
    private static function clean(string $text): string
    {
        // PHP can only replace invalid UTF-8 as part of escaping, unless mbstring is installed.
        $text = htmlspecialchars_decode(
            htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE | ENT_XML1, 'UTF-8'),
            ENT_NOQUOTES | ENT_XML1,
        );
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        return (string) preg_replace('/[^\t\n\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text);
    }
}
