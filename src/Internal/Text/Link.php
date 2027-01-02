<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Text;

use Jaggx\DocxProcessor\Exception\InvalidArgument;

/**
 * An address outside the document.
 *
 * @internal
 */
final readonly class Link
{
    /** A URI as in RFC 3986, with a scheme that is not the letter of a Windows drive. */
    private const string URI = <<<'REGEX'
        ~
        (?(DEFINE)
            (?<char> [a-z0-9\-._\~!$&'()*+,;=:] | %[0-9a-f]{2} )
            (?<path> (?: (?&char) | [@/] )* )
        )
        ^(?! https?:(?!//) )
        [a-z][a-z0-9+.\-]+: (?=.)
        (?:
            // (?: (?&char)*@ )? (?: \[[0-9a-f:.]+\] | (?: (?!:)(?&char) )+ ) (?: :[0-9]* )? (?: / (?&path) )?
            | (?<=^file:) /// (?&path)
            | (?!//) (?&path)
        )
        (?: \? (?: (?&path) | \? )* )?
        (?: \# (?: (?&path) | \? )* )?
        $~xiD
        REGEX;

    /** Follows from the address, so that the same address is stored once. */
    public string $id;

    private function __construct(public string $url)
    {
        $this->id = 'link-' . substr(hash('sha256', $url), 0, 32);
    }

    /**
     * @throws InvalidArgument if the address has no scheme or is not a valid URI
     */
    public static function to(string $url): self
    {
        $encoded = (string) preg_replace_callback(
            '/[ \x80-\xFF]/',
            static fn (array $match): string => rawurlencode($match[0]),
            $url,
        );

        if (preg_match(self::URI, $encoded) !== 1) {
            throw new InvalidArgument(
                "The address of a link must be a valid URL with a scheme, such as \"https:\", not \"$url\".",
            );
        }

        return new self($encoded);
    }
}
