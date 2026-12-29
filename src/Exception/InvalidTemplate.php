<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Exception;

use RuntimeException;

final class InvalidTemplate extends RuntimeException implements DocxProcessorException
{
}
