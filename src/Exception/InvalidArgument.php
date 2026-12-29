<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Exception;

use InvalidArgumentException;

final class InvalidArgument extends InvalidArgumentException implements DocxProcessorException
{
}
