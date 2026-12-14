<?php

declare(strict_types=1);

namespace App\Domain\Pdf;

final class FieldAudit
{
    /**
     * Leaf paths in $json that are not in $known. List indexes are written `*`.
     * A null or empty value counts as known when any known path starts with its path.
     *
     * @param array<mixed> $json
     * @param list<string> $known
     * @return list<string>
     */
    public static function unknownPaths(array $json, array $known): array
    {
        $unknown = [];
        self::walk($json, '', $known, $unknown);

        return array_values(array_unique($unknown));
    }

    /** @param list<string> $known @param list<string> $unknown */
    private static function walk(array $node, string $path, array $known, array &$unknown): void
    {
        foreach ($node as $key => $value) {
            $p = $path . ($path === '' ? '' : '.') . (is_int($key) ? '*' : $key);
            if (is_array($value) && $value !== []) {
                self::walk($value, $p, $known, $unknown);
                continue;
            }
            if ($value === null || $value === []) {
                foreach ($known as $k) {
                    if ($k === $p || str_starts_with($k, $p . '.')) {
                        continue 2;
                    }
                }
            } elseif (in_array($p, $known, true)) {
                continue;
            }
            $unknown[] = $p;
        }
    }
}
