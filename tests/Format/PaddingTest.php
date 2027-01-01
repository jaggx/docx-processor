<?php

declare(strict_types=1);

use Jaggx\DocxProcessor\Format\Length;
use Jaggx\DocxProcessor\Format\Padding;

it('sets every side at once', function (): void {
    $length = Length::mm(2);

    expect(Padding::all($length))->toEqual(Padding::create($length, $length, $length, $length));
});
