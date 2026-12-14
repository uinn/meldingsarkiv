<?php

declare(strict_types=1);

namespace App\Log;

final class ImportLog
{
    private readonly \Closure $now;

    public function __construct(
        private readonly string $root,
        ?callable $now = null,
    ) {
        $this->now = \Closure::fromCallable($now ?? 'time');
    }

    /**
     * Append a timestamped line to the import log for the given year.
     *
     * Target: <root>/NAV <year>/00 Altinn API/Importlogg.txt
     * Format: "Y-m-d H:i:s - <line>\n"  (timestamp in Europe/Oslo)
     */
    public function appended(int $year, string $line): void
    {
        $dir = $this->root . '/NAV ' . $year . '/00 Altinn API';

        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create directory: $dir");
        }

        $file      = $dir . '/Importlogg.txt';
        $timestamp = (new \DateTimeImmutable('@' . ($this->now)()))
            ->setTimezone(new \DateTimeZone('Europe/Oslo'))
            ->format('Y-m-d H:i:s');

        if (@file_put_contents($file, $timestamp . ' - ' . $line . "\n", FILE_APPEND) === false) {
            throw new \RuntimeException("Cannot write file: $file");
        }
    }
}
