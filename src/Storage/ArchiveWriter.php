<?php

declare(strict_types=1);

namespace App\Storage;

final class ArchiveWriter
{
    public function __construct(private readonly string $root) {}

    /**
     * Write $bytes to $dir/$basename.$ext.
     *
     * Creates $dir (recursively) if it does not exist.
     * If the file already exists with byte-identical contents, the write is
     * skipped (preserving mtime) and the existing path is returned.
     * Otherwise the file is written/overwritten and the path is returned.
     */
    public function write(string $dir, string $basename, string $ext, string $bytes): string
    {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create directory: $dir");
        }

        $path = $this->pathFor($dir, $basename, $ext);

        if (is_file($path) && file_get_contents($path) === $bytes) {
            return $path;
        }

        if (@file_put_contents($path, $bytes) === false) {
            throw new \RuntimeException("Cannot write file: $path");
        }

        return $path;
    }

    public function pathFor(string $dir, string $basename, string $ext): string
    {
        return $dir . '/' . $basename . '.' . $ext;
    }

    public function getRoot(): string
    {
        return $this->root;
    }
}
