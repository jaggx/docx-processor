<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Exception\InvalidArgument;
use Jaggx\DocxProcessor\Format\Length;

it('converts to twips', function (Length $length): void {
    expect($length->value)->toBe(1440);
})->with([
    'cm' => [fn () => Length::cm(2.54)],
    'mm' => [fn () => Length::mm(25.4)],
    'inches' => [fn () => Length::inches(1)],
    'points' => [fn () => Length::points(72)],
]);

it('names the limit in the unit of the caller', function (Closure $create, string $message): void {
    expect($create)->toThrow(InvalidArgument::class, $message);
})->with([
    'cm' => [fn () => Length::cm(60), 'A length must be between 0 and 55.88 cm, not 60.'],
    'mm' => [fn () => Length::mm(-0.5), 'A length must be between 0 and 558.8 mm, not -0.5.'],
    'inches' => [fn () => Length::inches(30), 'A length must be between 0 and 22 inches, not 30.'],
    'points' => [fn () => Length::points(1585), 'A length must be between 0 and 1584 points, not 1585.'],
]);

it('accepts the limit in every unit', function (Length $length): void {
    expect($length->value)->toBe(31680);
})->with([Length::cm(55.88), Length::mm(558.8), Length::inches(22), Length::points(1584)]);

it('rejects what is not possible', function (Closure $create): void {
    expect($create)->toThrow(InvalidArgument::class);
})->with([
    'negative' => [fn () => Length::cm(-1)],
    'above the limit' => [fn () => Length::inches(22.1)],
    'that is not a number' => [fn () => Length::cm(NAN)],
]);
