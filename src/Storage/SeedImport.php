<?php

declare(strict_types=1);

namespace App\Storage;

/**
 * Records documents as already archived, from a tab-separated file:
 * source_id, doctype, id, status_key (empty = none), filepath. Used once at cutover from the old
 * Altinn 2 script, so the first run files only what the old archive lacks (docs/cutover.md).
 * Lines starting with # and blank lines are skipped. Idempotent.
 */
final class SeedImport
{
    public function __construct(private readonly StateStore $state) {}

    /** @return int number of documents recorded */
    public function import(string $path): int
    {
        $lines = file($path, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            throw new \InvalidArgumentException("cannot read {$path}");
        }
        $rows = [];
        foreach ($lines as $i => $line) {
            if (trim($line) === '' || str_starts_with($line, '#')) {
                continue;
            }
            $f = explode("\t", $line);
            if (count($f) !== 5 || in_array('', [$f[0], $f[1], $f[2], $f[4]], true)) {
                throw new \InvalidArgumentException('line ' . ($i + 1) . ': expected source_id, doctype, id, status_key, filepath');
            }
            $rows[] = $f;
        }
        foreach ($rows as [$sourceId, $docType, $id, $statusKey, $filepath]) {
            $this->state->record($sourceId, $docType, $id, $statusKey === '' ? null : $statusKey, $filepath);
        }

        return count($rows);
    }
}
