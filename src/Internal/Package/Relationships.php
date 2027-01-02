<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Package;

use Dom\Element;
use Jaggx\DocxProcessor\Exception\InvalidTemplate;

/**
 * The relationships of a part to other parts and to addresses outside the package.
 *
 * @internal
 */
final readonly class Relationships
{
    private const string EMPTY_RELATIONSHIPS
        = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>';

    /**
     * @param string $directory the directory of the part, which the targets are relative to
     */
    private function __construct(private PackageXml $xml, private string $directory)
    {
    }

    /**
     * @param string|null $xml null if the part has no relationships
     * @param string $directory the directory of the part, empty or with a slash at the end
     * @throws InvalidTemplate if the XML is malformed or has a DOCTYPE
     */
    public static function fromString(?string $xml, string $directory): self
    {
        return new self(PackageXml::fromString($xml ?? self::EMPTY_RELATIONSHIPS), $directory);
    }

    public function copy(): self
    {
        return self::fromString($this->toString(), $this->directory);
    }

    public function toString(): string
    {
        return $this->xml->toString();
    }

    /**
     * @return string|null the name of the part that the relationship with this ID points to
     */
    public function target(string $id): ?string
    {
        $relationship = $this->find('Id', $id)[0] ?? null;

        return $relationship === null ? null : $this->resolve($relationship);
    }

    /**
     * @return list<string> the names of the parts that the relationships of this type point to
     */
    public function targetsOfType(string $type): array
    {
        return array_map($this->resolve(...), $this->find('Type', $type));
    }

    /**
     * Adds a relationship, unless there is one with this ID.
     *
     * @param string $target relative to the directory of the part, or an address outside the package
     */
    public function add(string $id, string $type, string $target, bool $isExternal = false): void
    {
        if ($this->find('Id', $id) === []) {
            $this->xml->append('Relationship', [
                'Id' => $id,
                'Type' => $type,
                'Target' => $target,
                ...($isExternal ? ['TargetMode' => 'External'] : []),
            ]);
        }
    }

    /**
     * Adds a relationship in place of all others of its type.
     *
     * @param string $id the ID, which gets a number at the end if it is in use
     * @param string $target relative to the directory of the part
     */
    public function replace(string $id, string $type, string $target): void
    {
        foreach ($this->find('Type', $type) as $relationship) {
            $relationship->remove();
        }

        $unused = $id;

        for ($number = 2; $this->find('Id', $unused) !== []; $number++) {
            $unused = $id . $number;
        }

        $this->add($unused, $type, $target);
    }

    /**
     * @return list<Element>
     */
    private function find(string $attribute, string $value): array
    {
        return array_values(array_filter(
            $this->xml->elements(),
            static fn (Element $relationship): bool => $relationship->getAttribute($attribute) === $value,
        ));
    }

    private function resolve(Element $relationship): string
    {
        $target = (string) $relationship->getAttribute('Target');
        $path = str_starts_with($target, '/') ? $target : $this->directory . $target;
        $segments = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        return implode('/', $segments);
    }
}
