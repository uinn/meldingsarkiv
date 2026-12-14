<?php

declare(strict_types=1);

namespace App\Storage;

/**
 * Copies of the state DB, one per run, in a private directory (docs/oppsett.md, avsnitt 10). The state DB is what keeps
 * the archive free of duplicates: without it the next run archives everything since ARCHIVE_FROM again.
 */
final class StateBackups
{
    private const PATTERN = 'state-*.sqlite3';

    public function __construct(private readonly string $dir) {}

    /** @return string path of the new copy (mode 0600) */
    public function create(StateStore $state, \DateTimeImmutable $now): string
    {
        if (!is_dir($this->dir) && !mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            throw new \RuntimeException("cannot create {$this->dir}");
        }
        chmod($this->dir, 0700);
        $path = $this->dir . '/state-' . $now->format('Ymd-His') . '.sqlite3';
        $old = umask(0077);
        try {
            $state->backupTo($path);
        } finally {
            umask($old);
        }
        chmod($path, 0600);

        return $path;
    }

    /** Removes all but the $keep newest copies (by name, which sorts by time). @return int removed */
    public function prune(int $keep): int
    {
        $files = glob($this->dir . '/' . self::PATTERN) ?: [];
        rsort($files);
        $removed = 0;
        foreach (array_slice($files, $keep) as $f) {
            if (unlink($f)) {
                $removed++;
            }
        }

        return $removed;
    }
}
