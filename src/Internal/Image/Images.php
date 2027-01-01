<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Image;

use Closure;
use Dom\Element;
use Jaggx\DocxProcessor\Content\Image;
use Jaggx\DocxProcessor\Internal\Document\Styles;
use Jaggx\DocxProcessor\Internal\Document\WordXml;
use Jaggx\DocxProcessor\Internal\Text\TextPiece;

/**
 * Puts images in a part and keeps track of them.
 *
 * @internal
 */
final class Images
{
    private const string PICTURE_NAMESPACE = 'http://schemas.openxmlformats.org/drawingml/2006/picture';

    /** Drawings are measured in English Metric Units. */
    private const int EMU_PER_TWIP = 635;

    /** At 96 pixels per inch. */
    private const int EMU_PER_PIXEL = 9525;

    /** A quarter turn, in 60000ths of a degree. */
    private const int QUARTER_TURN = 5_400_000;

    private readonly ImageSpace $space;

    /** @var array<string, ImageFile> the images that were inserted, by relationship ID */
    private array $files = [];

    /**
     * @param Closure(Element): TextArea $textArea the space on the page at a paragraph
     */
    public function __construct(
        private readonly WordXml $xml,
        private readonly Styles $styles,
        Closure $textArea,
    ) {
        $this->space = new ImageSpace($xml, $styles, $textArea);
    }

    /**
     * @param Element $run the run in the paragraph to put the image in
     */
    public function insert(Element $paragraph, Element $run, Image $image): void
    {
        [$width, $height] = $this->size($paragraph, $image);
        $run->append($this->createDrawing($image, $width, $height));
        $this->files[$image->file->id] = $image->file;
        $this->allowHighLines($paragraph);
    }

    /**
     * @return array<string, ImageFile> the inserted images that are still in the part, by relationship ID
     */
    public function used(): array
    {
        $ids = [];

        foreach ($this->files === [] ? [] : $this->xml->elements('//a:blip[@r:embed]') as $element) {
            $ids[(string) $element->getAttributeNS(WordXml::RELATIONSHIP_NAMESPACE, 'embed')] = true;
        }

        return array_intersect_key($this->files, $ids);
    }

    /**
     * @return array{int, int} the width and height of the upright image, in EMU
     */
    private function size(Element $paragraph, Image $image): array
    {
        if ($image->width !== null && $image->height !== null) {
            return [$image->width->value * self::EMU_PER_TWIP, $image->height->value * self::EMU_PER_TWIP];
        }

        [$pixelWidth, $pixelHeight] = $image->file->uprightSize();
        $width = $pixelWidth * self::EMU_PER_PIXEL;
        $height = $pixelHeight * self::EMU_PER_PIXEL;
        $space = $this->space->at($paragraph);
        $scale = min(
            1,
            $space->width * self::EMU_PER_TWIP / $width,
            $space->height * self::EMU_PER_TWIP / $height,
        );

        return [max(1, (int) ($width * $scale)), max(1, (int) ($height * $scale))];
    }

    private function createDrawing(Image $image, int $width, int $height): Element
    {
        $file = $image->file;
        $id = $this->xml->highestDrawingId() + 1;
        $name = "Picture $id";
        // Word wants the size from before the rotation, and swaps the sides itself.
        [$width, $height] = $file->isSideways() ? [$height, $width] : [$width, $height];
        $size = ['cx' => $width, 'cy' => $height];
        $description = TextPiece::create($image->description)->text;

        $blip = $this->graphic('blip');
        $blip->setAttributeNS(WordXml::RELATIONSHIP_NAMESPACE, 'r:embed', $file->id);

        $picture = $this->picture(
            'pic',
            $this->picture(
                'nvPicPr',
                $this->xml->createForeignElement(
                    self::PICTURE_NAMESPACE,
                    'pic:cNvPr',
                    ['id' => $id, 'name' => $name],
                ),
                $this->picture('cNvPicPr'),
            ),
            $this->picture('blipFill', $blip, $this->graphic('stretch', [], $this->graphic('fillRect'))),
            $this->picture(
                'spPr',
                $this->graphic(
                    'xfrm',
                    [
                        ...($file->rotation === 0 ? [] : ['rot' => $file->rotation * self::QUARTER_TURN]),
                        ...($file->isMirrored ? ['flipH' => 1] : []),
                    ],
                    $this->graphic('off', ['x' => 0, 'y' => 0]),
                    $this->graphic('ext', $size),
                ),
                $this->graphic('prstGeom', ['prst' => 'rect'], $this->graphic('avLst')),
            ),
        );

        return $this->xml->createElement('drawing', [], $this->drawing(
            'inline',
            ['distT' => 0, 'distB' => 0, 'distL' => 0, 'distR' => 0],
            $this->drawing('extent', $size),
            $this->drawing('docPr', [
                'id' => $id,
                'name' => $name,
                ...($description === '' ? [] : ['descr' => $description]),
            ]),
            $this->drawing(
                'cNvGraphicFramePr',
                [],
                $this->graphic('graphicFrameLocks', ['noChangeAspect' => 1]),
            ),
            $this->graphic('graphic', [], $this->graphic(
                'graphicData',
                ['uri' => self::PICTURE_NAMESPACE],
                $picture,
            )),
        ));
    }

    /**
     * @param array<string, string|int> $attributes
     */
    private function drawing(string $name, array $attributes = [], Element ...$children): Element
    {
        return $this->xml->createForeignElement(WordXml::DRAWING_NAMESPACE, "wp:$name", $attributes, ...$children);
    }

    /**
     * @param array<string, string|int> $attributes
     */
    private function graphic(string $name, array $attributes = [], Element ...$children): Element
    {
        return $this->xml->createForeignElement(WordXml::GRAPHIC_NAMESPACE, "a:$name", $attributes, ...$children);
    }

    private function picture(string $name, Element ...$children): Element
    {
        return $this->xml->createForeignElement(self::PICTURE_NAMESPACE, "pic:$name", [], ...$children);
    }

    /**
     * Makes an exact line spacing a minimum, because Word cuts off what is higher than the line.
     */
    private function allowHighLines(Element $paragraph): void
    {
        $spacing = array_find(
            $this->styles->paragraphProperties($this->xml, $paragraph, 'spacing'),
            static fn (Element $spacing): bool => WordXml::attribute($spacing, 'line') !== '',
        );

        if ($spacing === null || WordXml::attribute($spacing, 'lineRule') !== 'exact') {
            return;
        }

        $own = $this->xml->elements('w:pPr/w:spacing', $paragraph)[0] ?? null;

        if ($own === null) {
            $own = $this->xml->createElement('spacing');
            $this->xml->insertInOrder($this->xml->properties($paragraph, 'pPr'), $own);
        }

        $this->xml->setAttribute($own, 'line', WordXml::attribute($spacing, 'line'));
        $this->xml->setAttribute($own, 'lineRule', 'atLeast');
    }
}
