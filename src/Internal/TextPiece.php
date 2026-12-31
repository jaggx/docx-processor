<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal;

use Jaggx\DocxProcessor\Exception\InvalidArgument;
use Jaggx\DocxProcessor\RichText;

/**
 * Text that is safe for XML, with the run properties that differ from those of the Placeholder.
 *
 * @internal
 */
final readonly class TextPiece
{
    /** Valid XML characters only, with "\n" for a line break and "\t" for a tab. */
    public string $text;

    /** @var array<string, string|null> the w:val of each run property, or null for none, by element name */
    public array $properties;

    /**
     * @throws InvalidArgument if the colour or size is not possible
     */
    public function __construct(
        string $text,
        ?bool $bold = null,
        ?bool $italic = null,
        ?bool $underline = null,
        ?string $color = null,
        int|float|null $size = null,
    ) {
        $this->text = self::clean($text);
        $properties = [];

        // Complex scripts, such as Arabic and Hebrew, have their own properties: those that end with "Cs".
        if ($bold !== null) {
            $properties['b'] = $properties['bCs'] = $bold ? null : '0';
        }

        if ($italic !== null) {
            $properties['i'] = $properties['iCs'] = $italic ? null : '0';
        }

        if ($color !== null) {
            $properties['color'] = self::hexColor($color);
        }

        if ($size !== null) {
            $properties['sz'] = $properties['szCs'] = self::halfPoints($size);
        }

        if ($underline !== null) {
            $properties['u'] = $underline ? 'single' : 'none';
        }

        $this->properties = $properties;
    }

    /**
     * @return list<self>
     */
    public static function listFrom(string|RichText $text): array
    {
        return is_string($text) ? [new self($text)] : $text->pieces;
    }

    private static function hexColor(string $color): string
    {
        if (preg_match('/^#?([0-9a-f]{6})$/Di', $color, $match) !== 1) {
            throw new InvalidArgument("The colour \"$color\" is not six hex digits.");
        }

        return strtoupper($match[1]);
    }

    private static function halfPoints(int|float $size): string
    {
        // Written so that NAN fails too.
        if (!($size >= 1 && $size <= 1638) || floor($size * 2) !== (float) ($size * 2)) {
            $size = var_export($size, true);

            throw new InvalidArgument("The size $size is not between 1 and 1638 points in steps of 0.5.");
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
