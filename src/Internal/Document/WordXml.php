<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Document;

use Dom\Element;
use Dom\Node;
use Dom\XMLDocument;
use Dom\XPath;
use Jaggx\DocxProcessor\Exception\InvalidTemplate;
use LogicException;
use Throwable;

/**
 * Queries know the prefixes w, w14, wp, wps, wpg, a, v and r, whatever prefixes the document itself uses.
 *
 * @internal
 */
final class WordXml
{
    public const string WORD_NAMESPACE = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    public const string WORD_2010_NAMESPACE = 'http://schemas.microsoft.com/office/word/2010/wordml';

    public const string DRAWING_NAMESPACE = 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing';

    public const string SHAPE_NAMESPACE = 'http://schemas.microsoft.com/office/word/2010/wordprocessingShape';

    public const string GROUP_NAMESPACE = 'http://schemas.microsoft.com/office/word/2010/wordprocessingGroup';

    public const string OLD_SHAPE_NAMESPACE = 'urn:schemas-microsoft-com:vml';

    public const string GRAPHIC_NAMESPACE = 'http://schemas.openxmlformats.org/drawingml/2006/main';

    public const string RELATIONSHIP_NAMESPACE
        = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** The elements that make up the text of a container. The others are properties and range markup. */
    private const array BLOCK_LEVEL = ['p', 'tbl', 'sdt', 'customXml', 'altChunk'];

    /** The children of an element, in the order the schema requires. */
    private const array CHILD_ORDER = [
        'pPr' => [
            'pStyle', 'keepNext', 'keepLines', 'pageBreakBefore', 'framePr', 'widowControl', 'numPr',
            'suppressLineNumbers', 'pBdr', 'shd', 'tabs', 'suppressAutoHyphens', 'kinsoku', 'wordWrap',
            'overflowPunct', 'topLinePunct', 'autoSpaceDE', 'autoSpaceDN', 'bidi', 'adjustRightInd', 'snapToGrid',
            'spacing', 'ind', 'contextualSpacing', 'mirrorIndents', 'suppressOverlap', 'jc', 'textDirection',
            'textAlignment', 'textboxTightWrap', 'outlineLvl', 'divId', 'cnfStyle', 'rPr', 'sectPr', 'pPrChange',
        ],
        'rPr' => [
            'rStyle', 'rFonts', 'b', 'bCs', 'i', 'iCs', 'caps', 'smallCaps', 'strike', 'dstrike', 'outline', 'shadow',
            'emboss', 'imprint', 'noProof', 'snapToGrid', 'vanish', 'webHidden', 'color', 'spacing', 'w', 'kern',
            'position', 'sz', 'szCs', 'highlight', 'u', 'effect', 'bdr', 'shd', 'fitText', 'vertAlign', 'rtl', 'cs',
            'em', 'lang', 'eastAsianLayout', 'specVanish', 'oMath', 'rPrChange',
        ],
        'numbering' => ['numPicBullet', 'abstractNum', 'num', 'numIdMacAtCleanup'],
    ];

    private readonly XPath $xpath;

    /** The prefix of the root element, which new elements get too. */
    private readonly ?string $prefix;

    private function __construct(private readonly XMLDocument $document)
    {
        $this->prefix = $document->documentElement?->prefix;
        $this->xpath = new XPath($document);
        $this->xpath->registerNamespace('w', self::WORD_NAMESPACE);
        $this->xpath->registerNamespace('w14', self::WORD_2010_NAMESPACE);
        $this->xpath->registerNamespace('wp', self::DRAWING_NAMESPACE);
        $this->xpath->registerNamespace('wps', self::SHAPE_NAMESPACE);
        $this->xpath->registerNamespace('wpg', self::GROUP_NAMESPACE);
        $this->xpath->registerNamespace('v', self::OLD_SHAPE_NAMESPACE);
        $this->xpath->registerNamespace('a', self::GRAPHIC_NAMESPACE);
        $this->xpath->registerNamespace('r', self::RELATIONSHIP_NAMESPACE);
    }

    /**
     * @throws InvalidTemplate if the XML is malformed, has a DOCTYPE or is not Transitional WordprocessingML
     */
    public static function fromString(string $xml): self
    {
        $document = self::parse($xml);

        // Strict documents have the same content type and differ only in their namespace.
        if ($document->documentElement?->namespaceURI !== self::WORD_NAMESPACE) {
            throw new InvalidTemplate('The template has a part that is not Transitional WordprocessingML.');
        }

        return new self($document);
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

    public function toString(): string
    {
        return (string) $this->document->saveXml();
    }

    /**
     * @param array<string, string> $attributes the values by name, without a prefix
     */
    public function createElement(string $name, array $attributes = [], Element ...$children): Element
    {
        $prefix = $this->prefix === null ? '' : $this->prefix . ':';
        $element = $this->document->createElementNS(self::WORD_NAMESPACE, $prefix . $name);

        foreach ($attributes as $attribute => $value) {
            $this->setAttribute($element, $attribute, $value);
        }

        $element->append(...$children);

        return $element;
    }

    /**
     * Creates an element of another vocabulary than WordprocessingML.
     *
     * @param string $name the name with its prefix
     * @param array<string, string|int> $attributes the values by name
     */
    public function createForeignElement(
        string $namespace,
        string $name,
        array $attributes = [],
        Element ...$children,
    ): Element {
        $element = $this->document->createElementNS($namespace, $name);

        foreach ($attributes as $attribute => $value) {
            $element->setAttribute($attribute, (string) $value);
        }

        $element->append(...$children);

        return $element;
    }

    public function setAttribute(Element $element, string $name, string $value): void
    {
        $element->setAttributeNS(self::WORD_NAMESPACE, ($this->prefix ?? 'w') . ':' . $name, $value);
    }

    public static function attribute(Element $element, string $name): string
    {
        return (string) $element->getAttributeNS(self::WORD_NAMESPACE, $name);
    }

    /**
     * Finds the element with the properties of a paragraph or run, or creates it.
     *
     * @param 'pPr'|'rPr' $name
     */
    public function properties(Element $parent, string $name): Element
    {
        $properties = $this->elements('w:' . $name, $parent)[0] ?? null;

        if ($properties === null) {
            $properties = $this->createElement($name);
            $parent->prepend($properties);
        }

        return $properties;
    }

    /**
     * Inserts a child at the place that the schema requires, after any others with the same name.
     */
    public function insertInOrder(Element $parent, Node $child): void
    {
        $order = self::CHILD_ORDER[$parent->localName] ?? [];
        $position = $child instanceof Element ? array_search($child->localName, $order, true) : false;

        if ($position === false) {
            throw new LogicException("The place of $child->nodeName in $parent->nodeName is not known.");
        }

        $earlier = array_slice($order, 0, $position + 1);
        $next = $parent->firstElementChild;

        while ($next !== null && in_array($next->localName, $earlier, true)) {
            $next = $next->nextElementSibling;
        }

        $parent->insertBefore($child, $next);
    }

    public function highestDrawingId(): int
    {
        return max([0, ...array_map(
            static fn (Element $element): int => (int) $element->getAttribute('id'),
            $this->elements('//wp:docPr'),
        )]);
    }

    /**
     * Removes a paragraph without text, or only its bullet or number if the document needs a paragraph there.
     *
     * @return bool whether the paragraph is no longer in the document
     */
    public function removeEmptyParagraph(Element $paragraph): bool
    {
        if ($this->needsParagraph($paragraph)) {
            // An empty list item would still show its bullet or number.
            $this->remove('w:pPr/w:numPr', $paragraph);

            return false;
        }

        $paragraph->remove();

        return true;
    }

    /**
     * Whether the document needs a paragraph in this place, even without content.
     */
    private function needsParagraph(Element $paragraph): bool
    {
        $previous = self::neighbour($paragraph, true);
        $next = self::neighbour($paragraph, false);

        // Word merges tables that touch, and a cell must end with a paragraph.
        return (($previous === null || $previous->localName === 'tbl')
            && ($next === null || ($previous !== null && $next->localName === 'tbl')))
            || $this->elements('w:pPr/w:sectPr', $paragraph) !== [];
    }

    /**
     * @return list<Element> the paragraphs, also in text boxes, that can contain a name
     */
    public function paragraphs(string $condition = '', ?Element $context = null): array
    {
        // The condition only skips paragraphs that cannot match, which is much faster than reading their runs.
        $path = 'descendant-or-self::w:p[contains(., "{")]' . $condition;

        return $this->elements($path, $context ?? $this->document->documentElement);
    }

    /**
     * @param string $condition a predicate for the elements in the runs
     * @return list<Element> the content of the runs, without tracked deletions and the text boxes in the paragraph
     */
    public function runContent(Element $paragraph, string $condition = ''): array
    {
        $textBoxes = count($this->elements('ancestor::w:txbxContent', $paragraph));
        $runs = './/w:r[not(ancestor::w:del or ancestor::w:moveFrom)]'
            . "[count(ancestor::w:txbxContent) = $textBoxes]";

        return $this->elements($runs . '/*' . $condition, $paragraph);
    }

    /**
     * @return list<Element>
     */
    public function elements(string $expression, ?Element $context = null): array
    {
        $elements = [];

        foreach ($this->xpath->query($expression, $context) as $node) {
            if ($node instanceof Element) {
                $elements[] = $node;
            }
        }

        return $elements;
    }

    /**
     * @return list<Element> the elements, which are no longer in the document
     */
    public function remove(string $expression, ?Element $context = null): array
    {
        $elements = $this->elements($expression, $context);

        foreach ($elements as $element) {
            $element->remove();
        }

        return $elements;
    }

    /**
     * @return Element|null the nearest paragraph, table or the like before or after the paragraph
     */
    private static function neighbour(Element $paragraph, bool $isBefore): ?Element
    {
        $element = $paragraph;

        do {
            $element = $isBefore ? $element->previousElementSibling : $element->nextElementSibling;
        } while ($element !== null && !in_array($element->localName, self::BLOCK_LEVEL, true));

        return $element;
    }
}
