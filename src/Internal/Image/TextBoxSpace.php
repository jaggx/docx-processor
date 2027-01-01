<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Image;

use Dom\Element;
use Jaggx\DocxProcessor\Internal\Document\WordXml;

/**
 * Finds the space for text in a text box.
 *
 * Word stores a text box as a DrawingML shape, with a copy in the older VML for programs that do not know the first.
 *
 * @internal
 */
final readonly class TextBoxSpace
{
    private const int EMU_PER_TWIP = 635;

    /** The padding in Word if the text box does not set it, in twips. */
    private const array DEFAULT_PADDING = ['l' => 144, 't' => 72, 'r' => 144, 'b' => 72];

    private const array TWIPS_PER_UNIT = [
        'pt' => 20,
        'pc' => 240,
        'in' => 1440,
        'cm' => 1440 / 2.54,
        'mm' => 1440 / 25.4,
        'px' => 15,
        '' => 15,
    ];

    /** The size of the coordinates in a VML group that does not set it. */
    private const string DEFAULT_COORDINATES = '1000,1000';

    public function __construct(private WordXml $xml)
    {
    }

    /**
     * @param Element $content the w:txbxContent
     * @param TextArea $page the space on the page, for what the text box does not limit
     */
    public function in(Element $content, TextArea $page): TextArea
    {
        $shape = $this->xml->elements('parent::wps:txbx/parent::wps:wsp', $content)[0] ?? null;
        $oldTextBox = $this->xml->elements('parent::v:textbox', $content)[0] ?? null;

        [$width, $height] = match (true) {
            $shape !== null => $this->sizeOfShape($shape),
            $oldTextBox !== null => $this->sizeOfOldTextBox($oldTextBox),
            default => [null, null],
        };

        return new TextArea($width ?? $page->width, $height ?? $page->height);
    }

    /**
     * @return array{int|null, int|null} the width and height inside the padding, or null for what follows the text
     */
    private function sizeOfShape(Element $shape): array
    {
        $size = $this->xml->elements('wps:spPr/a:xfrm/a:ext', $shape)[0] ?? null;
        $properties = $this->xml->elements('wps:bodyPr', $shape)[0] ?? null;
        $padding = [];

        foreach (self::DEFAULT_PADDING as $side => $default) {
            $value = $properties?->getAttribute($side . 'Ins') ?? '';
            $padding[$side] = is_numeric($value) ? (int) ($value / self::EMU_PER_TWIP) : $default;
        }

        $groups = $this->xml->elements('ancestor::*/wpg:grpSpPr/a:xfrm', $shape);
        $length = function (string $side) use ($size, $groups): float {
            $length = (float) $size?->getAttribute($side) / self::EMU_PER_TWIP;

            foreach ($groups as $group) {
                $outer = (float) ($this->xml->elements('a:ext', $group)[0] ?? null)?->getAttribute($side);
                $inner = (float) ($this->xml->elements('a:chExt', $group)[0] ?? null)?->getAttribute($side);
                $length *= $outer > 0 && $inner > 0 ? $outer / $inner : 1;
            }

            return $length;
        };

        return self::inside(
            $length('cx'),
            $length('cy'),
            $padding,
            $properties?->getAttribute('wrap') === 'none',
            $this->xml->elements('wps:bodyPr/a:spAutoFit', $shape) !== [],
        );
    }

    /**
     * @return array{int|null, int|null} the width and height inside the padding, or null for what follows the text
     */
    private function sizeOfOldTextBox(Element $textBox): array
    {
        $shape = $textBox->parentElement;

        if ($shape === null) {
            return [null, null];
        }

        $insets = explode(',', $textBox->getAttribute('inset') ?? '');
        $padding = [];

        foreach (array_keys(self::DEFAULT_PADDING) as $index => $side) {
            $padding[$side] = (int) (self::twips($insets[$index] ?? '') ?? self::DEFAULT_PADDING[$side]);
        }

        return self::inside(
            $this->oldLength($shape, 'width'),
            $this->oldLength($shape, 'height'),
            $padding,
            self::style($shape, 'mso-wrap-style') === 'none',
            self::style($textBox, 'mso-fit-shape-to-text') === 't',
        );
    }

    /**
     * @param 'width'|'height' $side
     */
    private function oldLength(Element $shape, string $side): float
    {
        $value = self::style($shape, $side);
        $group = $this->xml->elements('parent::v:group', $shape)[0] ?? null;

        if ($group === null || !is_numeric($value)) {
            return self::twips($value) ?? 0;
        }

        $coordinates = explode(',', $group->getAttribute('coordsize') ?? self::DEFAULT_COORDINATES);
        $whole = (float) ($coordinates[$side === 'width' ? 0 : 1] ?? 0);

        return $whole > 0 ? $value / $whole * $this->oldLength($group, $side) : 0;
    }

    /**
     * @param array<string, int> $padding in twips, by side
     * @return array{int|null, int|null}
     */
    private static function inside(
        float $width,
        float $height,
        array $padding,
        bool $widthFollowsText,
        bool $heightFollowsText,
    ): array {
        return [
            $width > 0 && !$widthFollowsText ? (int) round($width) - $padding['l'] - $padding['r'] : null,
            $height > 0 && !$heightFollowsText ? (int) round($height) - $padding['t'] - $padding['b'] : null,
        ];
    }

    private static function style(Element $element, string $name): string
    {
        $pattern = '~(?:^|;)\s*' . $name . '\s*:\s*([^;]*?)\s*(?:;|$)~';

        return preg_match($pattern, $element->getAttribute('style') ?? '', $match) === 1 ? $match[1] : '';
    }

    /**
     * @return float|null null if it is not a length
     */
    private static function twips(string $length): ?float
    {
        $units = implode('|', array_keys(self::TWIPS_PER_UNIT));

        return preg_match("~^\s*(-?[\d.]+)($units)\s*$~", $length, $match) === 1
            ? (float) $match[1] * self::TWIPS_PER_UNIT[$match[2]]
            : null;
    }
}
