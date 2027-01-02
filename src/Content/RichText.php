<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Content;

use Jaggx\DocxProcessor\Exception\InvalidArgument;
use Jaggx\DocxProcessor\Internal\Text\Link;
use Jaggx\DocxProcessor\Internal\Text\TextPiece;

/**
 * Text of which the pieces can have their own formatting, with breaks between them.
 */
final class RichText
{
    /**
     * @internal
     * @var non-empty-list<list<TextPiece>> the pieces of each paragraph
     */
    public private(set) array $paragraphs = [[]];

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
        return $this->addPiece(TextPiece::create($text, $bold, $italic, $underline, $color, $size));
    }

    /**
     * Adds a link to an address outside the document, with the same text and formatting options as add().
     *
     * It gets the "Hyperlink" style of the template, if there is one and the Placeholder has no character style.
     * Every scheme is accepted, so check addresses that come from users.
     *
     * @param string $url with its scheme, such as "https:" or "mailto:"
     * @param string|null $color six hex digits, with or without a leading "#"
     * @param int|float|null $size in points, from 1 to 1638 in steps of 0.5
     * @throws InvalidArgument if the address, colour or size is not possible
     */
    public function addLink(
        string $text,
        string $url,
        ?bool $bold = null,
        ?bool $italic = null,
        ?bool $underline = null,
        ?string $color = null,
        int|float|null $size = null,
    ): self {
        return $this->addPiece(
            TextPiece::create($text, $bold, $italic, $underline, $color, $size, Link::to($url)),
        );
    }

    /**
     * Continues on a new line of the same paragraph, like "\n" in the text.
     */
    public function addLineBreak(): self
    {
        return $this->addPiece(TextPiece::create("\n"));
    }

    /**
     * Starts a new paragraph, like Enter in Word, with the paragraph formatting of the Placeholder.
     *
     * In a list, that is a new item with its own bullet or number.
     */
    public function addParagraphBreak(): self
    {
        $this->paragraphs[] = [];

        return $this;
    }

    /**
     * Continues the same paragraph at the top of the next page.
     */
    public function addPageBreak(): self
    {
        return $this->addPiece(TextPiece::pageBreak());
    }

    private function addPiece(TextPiece $piece): self
    {
        $this->paragraphs[array_key_last($this->paragraphs)][] = $piece;

        return $this;
    }
}
