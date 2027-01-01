<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Package;

use Dom\Element;
use Dom\XMLDocument;
use Jaggx\DocxProcessor\Exception\InvalidTemplate;
use LogicException;
use Throwable;

/**
 * A flat XML file that connects the parts of a package: the content types, or the relationships of a part.
 *
 * @internal
 */
final readonly class PackageXml
{
    private function __construct(private XMLDocument $document)
    {
    }

    /**
     * @throws InvalidTemplate if the XML is malformed or has a DOCTYPE
     */
    public static function fromString(string $xml): self
    {
        return new self(self::parse($xml));
    }

    /**
     * @throws InvalidTemplate if the XML is malformed or has a DOCTYPE
     */
    public static function parse(string $xml): XMLDocument
    {
        try {
            $document = XMLDocument::createFromString($xml, LIBXML_NOERROR | LIBXML_NOWARNING);
        } catch (Throwable $exception) {
            throw new InvalidTemplate('The template has a part that is not well-formed XML.', previous: $exception);
        }

        if ($document->doctype !== null) {
            throw new InvalidTemplate('The template has a part with a DOCTYPE, which is not allowed.');
        }

        return $document;
    }

    public function copy(): self
    {
        return self::fromString($this->toString());
    }

    public function toString(): string
    {
        return (string) $this->document->saveXml();
    }

    /**
     * @return list<Element>
     */
    public function elements(): array
    {
        $elements = [];

        foreach ($this->document->documentElement->childNodes ?? [] as $node) {
            if ($node instanceof Element) {
                $elements[] = $node;
            }
        }

        return $elements;
    }

    /**
     * @param array<string, string> $attributes
     */
    public function append(string $name, array $attributes): Element
    {
        $root = $this->document->documentElement ?? throw new LogicException('A parsed document has a root element.');

        $prefix = $root->prefix === null ? '' : $root->prefix . ':';
        $element = $this->document->createElementNS($root->namespaceURI, $prefix . $name);

        foreach ($attributes as $attribute => $value) {
            $element->setAttribute($attribute, $value);
        }

        $root->append($element);

        return $element;
    }
}
