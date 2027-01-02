<?php

declare(strict_types=1);

namespace Jaggx\DocxProcessor\Internal\Package;

/**
 * A file that only the current user can read, and that exists as long as this object.
 *
 * @internal
 */
final readonly class TemporaryFile
{
    /**
     * @param resource $handle PHP removes the file when this is closed
     */
    private function __construct(private mixed $handle)
    {
    }

    /**
     * @return self|null null if the file cannot be written
     */
    public static function create(string $bytes = ''): ?self
    {
        $handle = @tmpfile();

        if ($handle === false || @fwrite($handle, $bytes) !== strlen($bytes) || !@fflush($handle)) {
            return null;
        }

        return new self($handle);
    }

    /**
     * @return self|null null if the file cannot be read or the copy cannot be written
     */
    public static function copyOf(string $path): ?self
    {
        $copy = self::create();

        return $copy !== null && @copy($path, $copy->path()) ? $copy : null;
    }

    public function path(): string
    {
        return stream_get_meta_data($this->handle)['uri'] ?? '';
    }
}
