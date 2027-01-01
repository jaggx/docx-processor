<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Exception\InvalidArgument;
use Jaggx\DocxProcessor\Format\Percentage;

it('rejects what is not possible', function (Closure $create): void {
    expect($create)->toThrow(InvalidArgument::class);
})->with([
    'above 100' => [fn () => Percentage::create(101)],
    'that is not a number' => [fn () => Percentage::create(NAN)],
]);
