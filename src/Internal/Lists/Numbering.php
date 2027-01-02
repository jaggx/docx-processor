<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Lists;

use Dom\Element;
use Jaggx\DocxProcessor\Exception\InvalidTemplate;
use Jaggx\DocxProcessor\Internal\Document\WordXml;
use Jaggx\DocxProcessor\Internal\Package\ChangedPart;
use Jaggx\DocxProcessor\Internal\Package\Package;

/**
 * The part with the definitions of all lists, which the body, headers and footers share.
 *
 * @internal
 */
final class Numbering
{
    private const string RELATIONSHIP_TYPE = Package::RELATIONSHIP_TYPE_PREFIX . 'numbering';

    private const string CONTENT_TYPE = Package::CONTENT_TYPE_PREFIX . 'numbering+xml';

    private const string EMPTY_NUMBERING = '<w:numbering xmlns:w="' . WordXml::WORD_NAMESPACE . '"/>';

    private readonly Element $root;

    /** The last list that was added, which has the highest numId. */
    private ?Element $lastList = null;

    /** The numId of the list that all bullet lists share. */
    private ?int $bulletList = null;

    /** The abstractNumId of the definition that all numbered lists share. */
    private ?int $numberedDefinition = null;

    /**
     * @param string|null $name the name of the part, or null if the Template does not have one
     */
    private function __construct(
        private readonly Package $package,
        private ?string $name,
        private readonly WordXml $xml,
    ) {
        $this->root = $xml->elements('/w:numbering')[0]
            ?? throw new InvalidTemplate('The template has a numbering part without a numbering element.');
    }

    /**
     * @throws InvalidTemplate if the numbering part is broken
     */
    public static function open(Package $package): self
    {
        $name = $package->relatedPart(self::RELATIONSHIP_TYPE);

        return new self(
            $package,
            $name,
            WordXml::fromString($name === null ? self::EMPTY_NUMBERING : $package->read($name)),
        );
    }

    /**
     * @return int the numId for a bullet list
     */
    public function bulletList(): int
    {
        return $this->bulletList ??= $this->addList($this->addDefinition('bullet', '•'));
    }

    /**
     * @return int a new numId for a numbered list that starts at 1
     */
    public function numberedList(): int
    {
        $this->numberedDefinition ??= $this->addDefinition('decimal', '%1.');
        $restart = $this->xml->createElement(
            'lvlOverride',
            ['ilvl' => '0'],
            $this->xml->createElement('startOverride', ['val' => '1']),
        );

        return $this->addList($this->numberedDefinition, $restart);
    }

    /**
     * @return array<string, ChangedPart> the part by its name, or nothing if it has not changed
     */
    public function changedParts(): array
    {
        return $this->lastList === null || $this->name === null
            ? []
            : [$this->name => new ChangedPart($this->xml->toString())];
    }

    private function addDefinition(string $format, string $text): int
    {
        $id = $this->highestId('abstractNum', 'abstractNumId') + 1;
        $definition = $this->xml->createElement(
            'abstractNum',
            ['abstractNumId' => (string) $id],
            $this->xml->createElement('multiLevelType', ['val' => 'singleLevel']),
            $this->xml->createElement(
                'lvl',
                ['ilvl' => '0'],
                $this->xml->createElement('start', ['val' => '1']),
                $this->xml->createElement('numFmt', ['val' => $format]),
                $this->xml->createElement('lvlText', ['val' => $text]),
                $this->xml->createElement('lvlJc', ['val' => 'left']),
                $this->xml->createElement(
                    'pPr',
                    [],
                    $this->xml->createElement('ind', ['left' => '720', 'hanging' => '360']),
                ),
            ),
        );
        $this->xml->insertInOrder($this->root, $definition);

        return $id;
    }

    private function addList(int $definition, Element ...$overrides): int
    {
        // A numId of 0 means that a paragraph is not in a list.
        $id = 1 + ($this->lastList === null
            ? max(0, $this->highestId('num', 'numId'))
            : (int) WordXml::attribute($this->lastList, 'numId'));
        $list = $this->xml->createElement(
            'num',
            ['numId' => (string) $id],
            $this->xml->createElement('abstractNumId', ['val' => (string) $definition]),
            ...$overrides,
        );

        if ($this->lastList === null) {
            $this->xml->insertInOrder($this->root, $list);
            $this->name ??= $this->package->addPart('numbering', self::CONTENT_TYPE, self::RELATIONSHIP_TYPE);
        } else {
            $this->lastList->after($list);
        }

        $this->lastList = $list;

        return $id;
    }

    private function highestId(string $name, string $attribute): int
    {
        $ids = array_map(
            static fn (Element $element): int => (int) WordXml::attribute($element, $attribute),
            $this->xml->elements('w:' . $name, $this->root),
        );

        return max([-1, ...$ids]);
    }
}
