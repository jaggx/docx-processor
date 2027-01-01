<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Lists;

use Jaggx\DocxProcessor\Content\RichText;
use Jaggx\DocxProcessor\Internal\Text\TextPiece;

/**
 * @internal
 */
trait HasItems
{
    /**
     * @internal
     * @var list<list<TextPiece>>
     */
    public private(set) array $items = [];

    private function __construct()
    {
    }

    public static function create(): self
    {
        return new self();
    }

    /**
     * Adds an item. In literal text, "\n" becomes a line break and "\t" a tab.
     *
     * A paragraph break in a RichText starts another item.
     */
    public function addItem(string|RichText $text): self
    {
        array_push($this->items, ...TextPiece::paragraphsFrom($text));

        return $this;
    }
}
