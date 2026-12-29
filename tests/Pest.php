<?php

declare(strict_types=1);

function temporaryDirectory(): string
{
    $directory = sys_get_temp_dir() . '/docx-processor-' . bin2hex(random_bytes(8));
    mkdir($directory);

    register_shutdown_function(static function () use ($directory): void {
        array_map(unlink(...), glob($directory . '/*.*') ?: []);
        rmdir($directory);
    });

    return $directory;
}
