<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Table;

/**
 * The horizontal alignment of the text in a cell, or of a table.
 */
enum Align
{
    case Left;
    case Center;
    case Right;
    case Justify;
}
