<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Exception;

use RuntimeException;

final class CannotSaveDocument extends RuntimeException implements DocxProcessorException
{
}
