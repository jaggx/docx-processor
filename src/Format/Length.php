<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Format;

use Jaggx\DocxProcessor\Exception\InvalidArgument;

final readonly class Length
{
    private const int TWIPS_PER_INCH = 1440;

    /** The widest that Word allows. */
    private const int MAX_INCHES = 22;

    /**
     * @internal
     * @param int $value in twips
     */
    private function __construct(public int $value)
    {
    }

    /**
     * @throws InvalidArgument if the length is negative or more than 22 inches
     */
    public static function cm(int|float $length): self
    {
        return self::inches($length / 2.54);
    }

    /**
     * @throws InvalidArgument if the length is negative or more than 22 inches
     */
    public static function mm(int|float $length): self
    {
        return self::inches($length / 25.4);
    }

    /**
     * @throws InvalidArgument if the length is negative or more than 22 inches
     */
    public static function points(int|float $length): self
    {
        return self::inches($length / 72);
    }

    /**
     * @throws InvalidArgument if the length is negative or more than 22 inches
     */
    public static function inches(int|float $length): self
    {
        // Written so that NAN fails too.
        if (!($length >= 0 && $length <= self::MAX_INCHES)) {
            throw new InvalidArgument('A length must be between 0 and ' . self::MAX_INCHES . ' inches (55.88 cm).');
        }

        return new self((int) round($length * self::TWIPS_PER_INCH));
    }

    /**
     * @internal
     * @throws InvalidArgument if the result is more than 22 inches
     */
    public function times(float $factor): self
    {
        return self::inches($this->value / self::TWIPS_PER_INCH * $factor);
    }
}
