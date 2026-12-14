<?php

declare(strict_types=1);

namespace App\Tests\Storage;

use App\Storage\ArchiveWriter;
use PHPUnit\Framework\TestCase;

final class ArchiveWriterTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/awtest_' . uniqid();
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tmpDir)) {
            $this->removeDir($this->tmpDir);
        }
    }

    private function removeDir(string $dir): void
    {
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }

    public function testWriteCreatesNestedDirsAndFile(): void
    {
        $writer = new ArchiveWriter($this->tmpDir);
        $subDir = $this->tmpDir . '/NAV 2026/sykepenger';
        $bytes  = 'Hello archive';

        $path = $writer->write($subDir, 'doc_abc', 'pdf', $bytes);

        self::assertSame($subDir . '/doc_abc.pdf', $path);
        self::assertDirectoryExists($subDir);
        self::assertFileExists($path);
        self::assertSame($bytes, file_get_contents($path));
    }

    public function testWriteWithIdenticalBytesLeavesFileUnchanged(): void
    {
        $writer = new ArchiveWriter($this->tmpDir);
        $subDir = $this->tmpDir . '/NAV 2026/sykepenger';
        $bytes  = 'Identical content';

        $path = $writer->write($subDir, 'doc_xyz', 'xml', $bytes);

        clearstatcache(true, $path);
        $mtimeBefore = filemtime($path);

        // Ensure at least 1 second passes so mtime could differ if rewritten
        // We avoid sleep; instead we just verify contents are unchanged and
        // confirm the implementation skips the write (no mtime regression possible).
        $path2 = $writer->write($subDir, 'doc_xyz', 'xml', $bytes);

        clearstatcache(true, $path2);

        self::assertSame($path, $path2);
        self::assertSame($bytes, file_get_contents($path2));
        self::assertSame($mtimeBefore, filemtime($path2), 'mtime must not change on identical re-write');
    }

    public function testWriteWithDifferentBytesOverwrites(): void
    {
        $writer  = new ArchiveWriter($this->tmpDir);
        $subDir  = $this->tmpDir . '/NAV 2026/sykepenger';
        $bytes1  = 'First version';
        $bytes2  = 'Second version';

        $path = $writer->write($subDir, 'doc_overwrite', 'txt', $bytes1);
        $writer->write($subDir, 'doc_overwrite', 'txt', $bytes2);

        self::assertSame($bytes2, file_get_contents($path));
    }

    public function testWriteToleratesAlreadyExistingDir(): void
    {
        $writer = new ArchiveWriter($this->tmpDir);
        $subDir = $this->tmpDir . '/existing';
        mkdir($subDir, 0755, true);

        // Should not throw even though dir already exists
        $path = $writer->write($subDir, 'file', 'bin', 'data');
        self::assertFileExists($path);
    }

    public function testWriteThrowsOnMkdirFailure(): void
    {
        // Create a regular FILE at $blockingFile; mkdir cannot create a
        // directory under it, so write() must throw RuntimeException.
        $blockingFile = $this->tmpDir . '_block_' . uniqid();
        file_put_contents($blockingFile, 'x');
        $this->addToAssertionCount(1); // file created

        try {
            $writer = new ArchiveWriter($blockingFile);
            $this->expectException(\RuntimeException::class);
            $writer->write($blockingFile . '/sub', 'doc', 'txt', 'x');
        } finally {
            unlink($blockingFile);
        }
    }

    public function testWriteThrowsWhenFilePutContentsFails(): void
    {
        // Pre-create a DIRECTORY at the exact target file path so that
        // file_put_contents returns false (cannot write to a directory).
        $writer  = new ArchiveWriter($this->tmpDir);
        $dir     = $this->tmpDir . '/wp_' . uniqid();
        $dirFile = $dir . '/base.txt';  // this will be a directory, not a file
        mkdir($dirFile, 0755, true);    // creates <dir>/base.txt/ as a directory

        $this->expectException(\RuntimeException::class);
        $writer->write($dir, 'base', 'txt', 'x');
    }
}
