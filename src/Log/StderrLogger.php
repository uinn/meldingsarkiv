<?php

declare(strict_types=1);

namespace App\Log;

final class StderrLogger implements Logger
{
    public function info(string $message): void
    {
        fwrite(STDERR, "[INFO] {$message}\n");
    }

    public function warning(string $message): void
    {
        fwrite(STDERR, "[WARN] {$message}\n");
    }

    public function error(string $message): void
    {
        fwrite(STDERR, "[ERROR] {$message}\n");
    }
}
