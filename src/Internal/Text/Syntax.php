<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Text;

use Jaggx\DocxProcessor\Exception\InvalidArgument;

/**
 * How Placeholders and Block markers are written in the Template.
 *
 * @internal
 */
final readonly class Syntax
{
    /** For use in a regex with the u flag, like the other patterns. */
    private const string NAME_CHARACTERS = '\p{L}\p{N}_.\-';

    /** A name with an optional Clone index. */
    private const string NAME_PATTERN = '[' . self::NAME_CHARACTERS . ']+(?:#\p{N}+)*';

    /** Captures the name of a Placeholder. */
    public string $placeholderPattern;

    /** Matches a Placeholder or Block marker with only spaces around it, and captures the prefix and the name. */
    public string $loneNamePattern;

    /** Matches the delimiter that closes a Placeholder or Block marker. */
    public string $nameEndPattern;

    /** A character that is in every Placeholder and Block marker. */
    public string $character;

    /** A character that is in every closing marker, because of its prefix. */
    public string $closingBlockCharacter;

    /**
     * @throws InvalidArgument if names could not be told apart from the text around them
     */
    public function __construct(string $openingDelimiter, string $closingDelimiter, string $closingBlockPrefix)
    {
        self::checkDelimiter('opening delimiter', $openingDelimiter);
        self::checkDelimiter('closing delimiter', $closingDelimiter);
        self::checkText('closing block prefix', $closingBlockPrefix);

        $opening = preg_quote($openingDelimiter, '~');
        $closing = preg_quote($closingDelimiter, '~');
        $prefix = preg_quote($closingBlockPrefix, '~');
        $name = self::NAME_PATTERN;

        $this->placeholderPattern = "~$opening($name)$closing~u";
        $this->loneNamePattern = "~^ *$opening((?:$prefix)?)($name)$closing *$~Du";
        $this->nameEndPattern = "~$opening(?:$prefix)?$name\\K$closing~u";
        $this->character = self::lastVisibleCharacter($openingDelimiter);
        $this->closingBlockCharacter = self::lastVisibleCharacter($closingBlockPrefix);

        if (preg_match('~^[' . self::NAME_CHARACTERS . '#]+$~Du', $closingBlockPrefix) === 1) {
            throw new InvalidArgument(
                "The closing block prefix needs a character that cannot be in a name, unlike \"$closingBlockPrefix\".",
            );
        }

        if (preg_match($this->placeholderPattern, $openingDelimiter . $closingBlockPrefix . '1' . $closingDelimiter)) {
            throw new InvalidArgument(
                "The closing block prefix must not create a placeholder in the marker, unlike \"$closingBlockPrefix\".",
            );
        }
    }

    /**
     * @throws InvalidArgument if the delimiter is not possible
     */
    private static function checkDelimiter(string $argument, string $delimiter): void
    {
        self::checkText($argument, $delimiter);

        if (preg_match('~[' . self::NAME_CHARACTERS . '#]~u', $delimiter) === 1) {
            throw new InvalidArgument(
                "The $argument must not have a letter, digit, \"_\", \".\", \"-\" or \"#\", unlike \"$delimiter\".",
            );
        }
    }

    /**
     * @throws InvalidArgument if the text cannot be found in a document, or is only spaces
     */
    private static function checkText(string $argument, string $text): void
    {
        // Fails on text that is not UTF-8 too.
        if (preg_match('~^(?=.*\S)\P{Cc}+$~Du', $text) !== 1) {
            throw new InvalidArgument(
                "The $argument must be UTF-8 text without control characters, and not empty or only spaces.",
            );
        }
    }

    private static function lastVisibleCharacter(string $text): string
    {
        return (string) preg_replace('~^.*(\S)\s*$~Du', '$1', $text);
    }
}
