<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Document;

use Dom\Element;
use Jaggx\DocxProcessor\Exception\InvalidTemplate;
use Jaggx\DocxProcessor\Internal\Package\Package;

/**
 * The part with the definitions of all styles.
 *
 * @internal
 */
final class Styles
{
    private const string RELATIONSHIP_TYPE
        = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles';

    private const string EMPTY_STYLES = '<w:styles xmlns:w="' . WordXml::WORD_NAMESPACE . '"/>';

    /** @var array<string, array<string, Element>> the styles by their ID, by type */
    private readonly array $styles;

    private function __construct(private readonly WordXml $xml)
    {
        $styles = [];

        foreach ($xml->elements('/w:styles/w:style') as $style) {
            $styles[WordXml::attribute($style, 'type')][WordXml::attribute($style, 'styleId')] = $style;
        }

        $this->styles = $styles;
    }

    /**
     * @throws InvalidTemplate if the styles part is broken
     */
    public static function open(Package $package): self
    {
        $name = $package->relatedPart(self::RELATIONSHIP_TYPE);

        return new self(WordXml::fromString($name === null ? self::EMPTY_STYLES : $package->read($name)));
    }

    /**
     * @return string|null the ID of the table style with this name or ID
     */
    public function tableStyle(string $nameOrId): ?string
    {
        return $this->find('table', $nameOrId);
    }

    /**
     * @return string|null the ID of the character style that Word gives to links
     */
    public function linkStyle(): ?string
    {
        return $this->find('character', 'Hyperlink');
    }

    /**
     * @param WordXml $xml the part that contains the paragraph
     * @return list<Element> the property of a paragraph, its styles and the defaults, the nearest first
     */
    public function paragraphProperties(WordXml $xml, Element $paragraph, string $name): array
    {
        $path = 'w:pPr/w:' . $name;
        $style = $xml->elements('w:pPr/w:pStyle', $paragraph)[0] ?? null;

        return [
            ...$xml->elements($path, $paragraph),
            ...$this->properties('paragraph', $style === null ? '' : WordXml::attribute($style, 'val'), $path),
        ];
    }

    /**
     * Finds a property in a style and in the styles and defaults that it is based on, the nearest first.
     *
     * @param 'paragraph'|'table' $type
     * @param string $id the ID of the style; the default style is used if there is no such style
     * @param string $path the path of the property in a style
     * @return list<Element>
     */
    public function properties(string $type, string $id, string $path): array
    {
        $styles = $this->styles[$type] ?? [];
        $style = $styles[$id] ?? array_find(
            $styles,
            static fn (Element $style): bool => in_array(WordXml::attribute($style, 'default'), ['1', 'true'], true),
        );
        $properties = [];

        while ($style !== null) {
            array_push($properties, ...$this->xml->elements($path, $style));
            // Broken styles can be based on each other.
            unset($styles[WordXml::attribute($style, 'styleId')]);
            $parent = $this->xml->elements('w:basedOn', $style)[0] ?? null;
            $style = $parent === null ? null : $styles[WordXml::attribute($parent, 'val')] ?? null;
        }

        return [...$properties, ...$this->xml->elements('/w:styles/w:docDefaults/w:pPrDefault/' . $path)];
    }

    /**
     * @param 'character'|'table' $type
     * @return string|null the ID of the style with this name or ID
     */
    private function find(string $type, string $nameOrId): ?string
    {
        $styles = $this->styles[$type] ?? [];
        $id = array_find_key($styles, function (Element $style) use ($nameOrId): bool {
            $name = $this->xml->elements('w:name', $style)[0] ?? null;

            return ($name === null ? '' : WordXml::attribute($name, 'val')) === $nameOrId;
        });

        return $id === null && !isset($styles[$nameOrId]) ? null : (string) ($id ?? $nameOrId);
    }
}
