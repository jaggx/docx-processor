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

it('rejects what is not possible', function (Closure $create): void {
    expect($create)->toThrow(InvalidArgument::class);
})->with([
    'negative' => [fn () => Length::cm(-1)],
    'above the limit' => [fn () => Length::inches(22.1)],
    'that is not a number' => [fn () => Length::cm(NAN)],
]);
