<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor;

use Jaggx\DocxProcessor\Exception\InvalidTemplate;

/**
 * An XML part of the document that can contain Placeholders: the main document, a header or a footer.
 *
 * @internal
 */
final class Part
{
    public private(set) bool $changed = false;

    private readonly Blocks $blocks;

    private function __construct(private readonly WordXml $xml)
    {
        $this->blocks = new Blocks($xml);
    }

    /**
     * @throws InvalidTemplate if the XML is malformed, has a DOCTYPE or is not Transitional WordprocessingML
     */
    public static function fromXml(string $xml): self
    {
        return new self(WordXml::fromString($xml));
    }

    public function toXml(): string
    {
        return $this->xml->toString();
    }

    /**
     * @param string $value valid XML characters only, with "\n" for a line break and "\t" for a tab
     */
    public function setText(string $name, string $value): void
    {
        $placeholder = '${' . $name . '}';
        $openings = null;

        foreach ($this->xml->paragraphs() as $paragraph) {
            $text = new ParagraphText($this->xml, $paragraph);

            // Finding the Blocks reads every paragraph, so it waits until one can be an opening marker.
            if ($text->isOnly($placeholder)) {
                $openings ??= $this->blocks->openings($name);

                if (in_array($paragraph, $openings, true)) {
                    continue;
                }
            }

            if ($text->replaceAll($placeholder, $value)) {
                $this->changed = true;
            }
        }
    }

    /**
     * @param int<0, max> $count
     */
    public function cloneBlock(string $name, int $count, bool $indexed): void
    {
        if ($this->blocks->clone($name, $count, $indexed)) {
            $this->changed = true;
        }
    }
}
