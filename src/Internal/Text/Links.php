<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Text;

use Dom\Element;
use Jaggx\DocxProcessor\Internal\Document\WordXml;

/**
 * Creates the links in a part and keeps track of them.
 *
 * @internal
 */
final class Links
{
    /** @var array<string, string> the addresses of the links that were created, by relationship ID */
    private array $urls = [];

    /**
     * @param string|null $styleId the ID of the character style for links, or null if there is none
     */
    public function __construct(private readonly WordXml $xml, private readonly ?string $styleId)
    {
    }

    /**
     * Creates a link around the run, in the style for links unless the run has another one.
     */
    public function create(Element $run, Link $link): Element
    {
        if ($this->styleId !== null && $this->xml->elements('w:rPr/w:rStyle', $run) === []) {
            $style = $this->xml->createElement('rStyle', ['val' => $this->styleId]);
            $this->xml->insertInOrder($this->xml->properties($run, 'rPr'), $style);
        }

        $element = $this->xml->createElement('hyperlink', [], $run);
        $element->setAttributeNS(WordXml::RELATIONSHIP_NAMESPACE, 'r:id', $link->id);
        $this->urls[$link->id] = $link->url;

        return $element;
    }

    /**
     * @return array<string, string> the addresses of the created links that are still in the part, by relationship ID
     */
    public function used(): array
    {
        $ids = [];

        foreach ($this->urls === [] ? [] : $this->xml->elements('//w:hyperlink[@r:id]') as $element) {
            $ids[(string) $element->getAttributeNS(WordXml::RELATIONSHIP_NAMESPACE, 'id')] = true;
        }

        return array_intersect_key($this->urls, $ids);
    }
}
