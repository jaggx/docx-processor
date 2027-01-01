<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Package;

use Dom\Element;
use Jaggx\DocxProcessor\Exception\InvalidTemplate;

/**
 * The content types of the parts of a package, which follow from the name or the extension of a part.
 *
 * @internal
 */
final class ContentTypes
{
    /** An extension that says nothing about the content, so its parts need a type of their own. */
    private const string GENERIC_EXTENSION = 'xml';

    /** @var array<string, string> the content types by extension, in lower case */
    private array $defaults = [];

    /** @var array<string, Element> the elements for a single part, by its name in lower case */
    private array $overrides = [];

    private function __construct(private readonly PackageXml $xml)
    {
        foreach ($xml->elements() as $element) {
            if ($element->localName === 'Default') {
                $extension = strtolower((string) $element->getAttribute('Extension'));
                $this->defaults[$extension] = (string) $element->getAttribute('ContentType');
            } elseif ($element->localName === 'Override') {
                $this->overrides[strtolower(ltrim((string) $element->getAttribute('PartName'), '/'))] = $element;
            }
        }
    }

    /**
     * @throws InvalidTemplate if the XML is malformed or has a DOCTYPE
     */
    public static function fromString(string $xml): self
    {
        return new self(PackageXml::fromString($xml));
    }

    public function copy(): self
    {
        return self::fromString($this->toString());
    }

    public function toString(): string
    {
        return $this->xml->toString();
    }

    /**
     * @return string|null the content type of the part with this name
     */
    public function of(string $part): ?string
    {
        $override = $this->overrides[strtolower($part)] ?? null;

        return $override === null
            ? $this->defaults[self::extension($part)] ?? null
            : (string) $override->getAttribute('ContentType');
    }

    public function declare(string $part, string $contentType): void
    {
        if ($this->of($part) === $contentType) {
            return;
        }

        $key = strtolower($part);
        $extension = self::extension($part);

        if (isset($this->overrides[$key])) {
            $this->overrides[$key]->setAttribute('ContentType', $contentType);
        } elseif ($extension !== self::GENERIC_EXTENSION && !isset($this->defaults[$extension])) {
            $this->xml->append('Default', ['Extension' => $extension, 'ContentType' => $contentType]);
            $this->defaults[$extension] = $contentType;
        } else {
            $this->overrides[$key] = $this->xml->append(
                'Override',
                ['PartName' => '/' . $part, 'ContentType' => $contentType],
            );
        }
    }

    private static function extension(string $part): string
    {
        return strtolower(pathinfo($part, PATHINFO_EXTENSION));
    }
}
