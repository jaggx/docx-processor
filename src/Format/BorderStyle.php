<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Format;

enum BorderStyle
{
    case Single;
    case Double;
    case Dashed;
    case Dotted;
    case None;
}
