<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Exception\InvalidArgument;
use Jaggx\DocxProcessor\Format\Border;

it('rejects what is not possible', function (Closure $create): void {
    expect($create)->toThrow(InvalidArgument::class);
})->with([
    'width' => [fn () => Border::create(width: 13)],
    'width in between' => [fn () => Border::create(width: 0.3)],
    'colour' => [fn () => Border::create(color: 'red')],
]);
