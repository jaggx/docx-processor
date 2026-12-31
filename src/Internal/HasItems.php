<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal;

use Jaggx\DocxProcessor\RichText;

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
     */
    public function addItem(string|RichText $text): self
    {
        $this->items[] = is_string($text) ? [new TextPiece($text)] : $text->pieces;

        return $this;
    }
}
