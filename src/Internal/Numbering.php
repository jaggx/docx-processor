<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal;

use Dom\Element;
use Dom\XMLDocument;
use Jaggx\DocxProcessor\Exception\InvalidTemplate;
use ZipArchive;

/**
 * The part with the definitions of all lists, which the body, headers and footers share.
 *
 * @internal
 */
final class Numbering
{
    private const string RELATIONSHIP_TYPE
        = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/numbering';

    private const string CONTENT_TYPE
        = 'application/vnd.openxmlformats-officedocument.wordprocessingml.numbering+xml';

    private const string EMPTY_RELATIONSHIPS
        = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>';

    private const string EMPTY_NUMBERING = '<w:numbering xmlns:w="' . WordXml::WORD_NAMESPACE . '"/>';

    private readonly Element $root;

    private bool $changed = false;

    /** The numId of the list that all bullet lists share. */
    private ?int $bulletList = null;

    /** The abstractNumId of the definition that all numbered lists share. */
    private ?int $numberedDefinition = null;

    /**
     * @param array<string, string> $registration the files that make a new part known, by their name in the zip
     */
    private function __construct(
        private readonly string $name,
        private readonly WordXml $xml,
        private readonly array $registration,
    ) {
        $this->root = $xml->elements('/w:numbering')[0]
            ?? throw new InvalidTemplate('The template has a numbering part without a numbering element.');
    }

    /**
     * @throws InvalidTemplate if the relationships or the numbering part are broken
     */
    public static function open(ZipArchive $zip, string $mainPart): self
    {
        $directory = dirname($mainPart) === '.' ? '' : dirname($mainPart) . '/';
        $relationshipsName = $directory . '_rels/' . basename($mainPart) . '.rels';
        $relationships = WordXml::parse($zip->getFromName($relationshipsName) ?: self::EMPTY_RELATIONSHIPS);
        $ids = [];

        foreach ($relationships->documentElement->childNodes ?? [] as $node) {
            if (!$node instanceof Element) {
                continue;
            }

            if ($node->getAttribute('Type') === self::RELATIONSHIP_TYPE) {
                $name = self::resolve($directory, (string) $node->getAttribute('Target'));

                return new self($name, WordXml::fromString((string) $zip->getFromName($name)), []);
            }

            $ids[] = $node->getAttribute('Id');
        }

        $file = self::unused('numbering%s.xml', static fn (string $file): bool
            => $zip->locateName($directory . $file, ZipArchive::FL_NOCASE) !== false);
        $contentTypes = WordXml::parse((string) $zip->getFromName('[Content_Types].xml'));

        self::append($relationships, 'Relationship', [
            'Id' => self::unused('rIdNumbering%s', static fn (string $id): bool => in_array($id, $ids, true)),
            'Type' => self::RELATIONSHIP_TYPE,
            'Target' => $file,
        ]);
        self::append($contentTypes, 'Override', [
            'PartName' => '/' . $directory . $file,
            'ContentType' => self::CONTENT_TYPE,
        ]);

        return new self($directory . $file, WordXml::fromString(self::EMPTY_NUMBERING), [
            $relationshipsName => (string) $relationships->saveXml(),
            '[Content_Types].xml' => (string) $contentTypes->saveXml(),
        ]);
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
     * @return array<string, string> the changed files by their name in the zip
     */
    public function changedFiles(): array
    {
        return $this->changed ? [$this->name => $this->xml->toString()] + $this->registration : [];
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
        $id = max(0, $this->highestId('num', 'numId')) + 1;
        $list = $this->element(
            'num',
            ['numId' => (string) $id],
            $this->element('abstractNumId', ['val' => (string) $definition]),
            ...$overrides,
        );
        $this->xml->insertInOrder($this->root, $list, ['numPicBullet', 'abstractNum', 'num']);
        $this->changed = true;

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

    /**
     * @param array<string, string> $attributes
     */
    private static function append(XMLDocument $document, string $name, array $attributes): void
    {
        $root = $document->documentElement;

        if ($root === null) {
            return;
        }

        $prefix = $root->prefix === null ? '' : $root->prefix . ':';
        $element = $document->createElementNS($root->namespaceURI, $prefix . $name);

        foreach ($attributes as $attribute => $value) {
            $element->setAttribute($attribute, $value);
        }

        $root->append($element);
    }

    /**
     * @param callable(string): bool $isUsed
     */
    private static function unused(string $format, callable $isUsed): string
    {
        for ($number = 1; $isUsed($name = sprintf($format, $number === 1 ? '' : $number)); $number++) {
            continue;
        }

        return $name;
    }

    /**
     * @return string the name in the zip of the target of a relationship
     */
    private static function resolve(string $directory, string $target): string
    {
        $segments = [];

        foreach (explode('/', str_starts_with($target, '/') ? $target : $directory . $target) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        return implode('/', $segments);
    }
}
