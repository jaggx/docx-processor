<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal;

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

    /** @var array<string, string>|null the names of the table styles by their ID, or null if not yet read */
    private ?array $tableStyles = null;

    public function __construct(private readonly Package $package)
    {
    }

    /**
     * @return string|null the ID of the table style with this name or ID
     * @throws InvalidTemplate if the styles part is broken
     */
    public function tableStyle(string $nameOrId): ?string
    {
        $this->tableStyles ??= $this->readTableStyles();
        $id = array_search($nameOrId, $this->tableStyles, true);

        if ($id !== false) {
            return (string) $id;
        }

        return isset($this->tableStyles[$nameOrId]) ? $nameOrId : null;
    }

    /**
     * @return array<string, string>
     */
    private function readTableStyles(): array
    {
        $part = $this->package->relatedPart(self::RELATIONSHIP_TYPE);

        if ($part === null) {
            return [];
        }

        $xml = WordXml::fromString($this->package->read($part));
        $styles = [];

        foreach ($xml->elements('/w:styles/w:style[@w:type="table"]') as $style) {
            $name = $xml->elements('w:name', $style)[0] ?? null;
            $styles[WordXml::attribute($style, 'styleId')] = $name === null ? '' : WordXml::attribute($name, 'val');
        }

        return $styles;
    }
}
