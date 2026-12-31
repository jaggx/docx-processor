<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal;

use Dom\Element;
use Jaggx\DocxProcessor\Exception\InvalidTemplate;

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

    private ?WordXml $xml = null;

    /** @var array<string, array<string, Element>> the styles by their ID, by type */
    private array $styles = [];

    public function __construct(private readonly Package $package)
    {
    }

    /**
     * @return string|null the ID of the table style with this name or ID
     * @throws InvalidTemplate if the styles part is broken
     */
    public function tableStyle(string $nameOrId): ?string
    {
        $xml = $this->read();
        $styles = $this->styles['table'] ?? [];
        $id = array_find_key($styles, static function (Element $style) use ($xml, $nameOrId): bool {
            $name = $xml->elements('w:name', $style)[0] ?? null;

            return ($name === null ? '' : WordXml::attribute($name, 'val')) === $nameOrId;
        });

        return $id === null && !isset($styles[$nameOrId]) ? null : (string) ($id ?? $nameOrId);
    }

    /**
     * Finds a property in a style and in the styles and defaults that it is based on, the nearest first.
     *
     * @param 'paragraph'|'table' $type
     * @param string $id the ID of the style; the default style is used if there is no such style
     * @param string $path the path of the property in a style
     * @return list<Element>
     * @throws InvalidTemplate if the styles part is broken
     */
    public function properties(string $type, string $id, string $path): array
    {
        $xml = $this->read();
        $styles = $this->styles[$type] ?? [];
        $style = $styles[$id] ?? array_find(
            $styles,
            static fn (Element $style): bool => in_array(WordXml::attribute($style, 'default'), ['1', 'true'], true),
        );
        $properties = [];

        while ($style !== null) {
            array_push($properties, ...$xml->elements($path, $style));
            // Broken styles can be based on each other.
            unset($styles[WordXml::attribute($style, 'styleId')]);
            $parent = $xml->elements('w:basedOn', $style)[0] ?? null;
            $style = $parent === null ? null : $styles[WordXml::attribute($parent, 'val')] ?? null;
        }

        return [...$properties, ...$xml->elements('/w:styles/w:docDefaults/w:pPrDefault/' . $path)];
    }

    private function read(): WordXml
    {
        if ($this->xml === null) {
            $part = $this->package->relatedPart(self::RELATIONSHIP_TYPE);
            $this->xml = WordXml::fromString($part === null ? self::EMPTY_STYLES : $this->package->read($part));

            foreach ($this->xml->elements('/w:styles/w:style') as $style) {
                $id = WordXml::attribute($style, 'styleId');
                $this->styles[WordXml::attribute($style, 'type')][$id] = $style;
            }
        }

        return $this->xml;
    }
}
