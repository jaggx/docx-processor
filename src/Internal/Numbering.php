<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal;

use Dom\Element;
use Jaggx\DocxProcessor\Exception\InvalidTemplate;

/**
 * The part with the definitions of all lists, which the body, headers and footers share.
 *
 * @internal
 */
final class Numbering
{
    private const string RELATIONSHIP_TYPE
        = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/numbering';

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
     * @param string|null $name the name of the part, or null if the template does not have one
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
        $restart = $this->element('lvlOverride', ['ilvl' => '0'], $this->element('startOverride', ['val' => '1']));

        return $this->addList($this->numberedDefinition, $restart);
    }

    /**
     * @return array<string, string> the content of the part by its name, or nothing if it has not changed
     */
    public function changedParts(): array
    {
        return $this->lastList === null || $this->name === null ? [] : [$this->name => $this->xml->toString()];
    }

    private function addDefinition(string $format, string $text): int
    {
        $id = $this->highestId('abstractNum', 'abstractNumId') + 1;
        $definition = $this->element(
            'abstractNum',
            ['abstractNumId' => (string) $id],
            $this->element('multiLevelType', ['val' => 'singleLevel']),
            $this->element(
                'lvl',
                ['ilvl' => '0'],
                $this->element('start', ['val' => '1']),
                $this->element('numFmt', ['val' => $format]),
                $this->element('lvlText', ['val' => $text]),
                $this->element('lvlJc', ['val' => 'left']),
                $this->element('pPr', [], $this->element('ind', ['left' => '720', 'hanging' => '360'])),
            ),
        );
        $this->xml->insertInOrder($this->root, $definition, ['numPicBullet', 'abstractNum']);

        return $id;
    }

    private function addList(int $definition, Element ...$overrides): int
    {
        // A numId of 0 means that a paragraph is not in a list.
        $id = 1 + ($this->lastList === null
            ? max(0, $this->highestId('num', 'numId'))
            : (int) $this->lastList->getAttributeNS(WordXml::WORD_NAMESPACE, 'numId'));
        $list = $this->element(
            'num',
            ['numId' => (string) $id],
            $this->element('abstractNumId', ['val' => (string) $definition]),
            ...$overrides,
        );

        if ($this->lastList === null) {
            $this->xml->insertInOrder($this->root, $list, ['numPicBullet', 'abstractNum', 'num']);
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
            static fn (Element $element): int
                => (int) $element->getAttributeNS(WordXml::WORD_NAMESPACE, $attribute),
            $this->xml->elements('w:' . $name, $this->root),
        );

        return max([-1, ...$ids]);
    }

    /**
     * @param array<string, string> $attributes
     */
    private function element(string $name, array $attributes, Element ...$children): Element
    {
        $element = $this->xml->createElement($this->root, $name, $attributes);
        $element->append(...$children);

        return $element;
    }
}
