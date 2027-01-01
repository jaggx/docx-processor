<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Content;

use Jaggx\DocxProcessor\Internal\Lists\HasItems;

/**
 * A list that numbers its items from 1.
 */
final class NumberedList
{
    use HasItems;
}
