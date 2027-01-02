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
     * @param int $value in twips
     */
    private function __construct(
        /** @internal */
        public int $value,
    ) {
    }

    /**
     * @throws InvalidArgument if the length is negative or more than 22 inches
     */
    public static function cm(int|float $length): self
    {
        return self::from($length, 2.54, 'cm');
    }

    /**
     * @throws InvalidArgument if the length is negative or more than 22 inches
     */
    public static function mm(int|float $length): self
    {
        return self::from($length, 25.4, 'mm');
    }

    /**
     * @throws InvalidArgument if the length is negative or more than 22 inches
     */
    public static function points(int|float $length): self
    {
        return self::from($length, 72, 'points');
    }

    /**
     * @throws InvalidArgument if the length is negative or more than 22 inches
     */
    public static function inches(int|float $length): self
    {
        return self::from($length, 1, 'inches');
    }

    /**
     * @internal
     * @throws InvalidArgument if the result is more than 22 inches
     */
    public function times(float $factor): self
    {
        return self::inches($this->value / self::TWIPS_PER_INCH * $factor);
    }

    /**
     * @param string $unit what an error calls the unit
     * @throws InvalidArgument if the length is negative or more than 22 inches
     */
    private static function from(int|float $length, int|float $unitsPerInch, string $unit): self
    {
        $inches = $length / $unitsPerInch;

        // Written so that NAN fails too.
        if (!($inches >= 0 && $inches <= self::MAX_INCHES)) {
            $limit = round(self::MAX_INCHES * $unitsPerInch, 2);
            $length = var_export($length, true);

            throw new InvalidArgument("A length must be between 0 and $limit $unit, not $length.");
        }

        return new self((int) round($inches * self::TWIPS_PER_INCH));
    }
}
