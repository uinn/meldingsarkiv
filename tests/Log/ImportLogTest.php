<?php

declare(strict_types=1);

namespace App\Tests\Log;

use App\Log\ImportLog;
use PHPUnit\Framework\TestCase;

final class ImportLogTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/imtest_' . uniqid();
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

    private function fixedNow(): callable
    {
        // 2026-06-21 09:30:00 Europe/Oslo (UTC+2 in summer) → UTC 07:30:00
        return fn() => strtotime('2026-06-21 07:30:00 UTC');
    }

    public function testAppendedCreatesFileWithTimestampedLine(): void
    {
        $log  = new ImportLog($this->tmpDir, $this->fixedNow());
        $line = 'Archived sykepenger/inntektsmelding 911031981/abc123 as /p/doc.pdf';

        $log->appended(2026, $line);

        $logFile = $this->tmpDir . '/NAV 2026/00 Altinn API/Importlogg.txt';
        self::assertFileExists($logFile);

        $contents = file_get_contents($logFile);
        // Timestamp in Europe/Oslo (UTC+2 summer) should be 09:30:00
        self::assertStringContainsString('2026-06-21 09:30:00', $contents);
        self::assertStringContainsString('- ' . $line, $contents);
        self::assertStringEndsWith("\n", $contents);
    }

    public function testAppendedAppendsSecondLine(): void
    {
        $log   = new ImportLog($this->tmpDir, $this->fixedNow());
        $line1 = 'Archived sykepenger/inntektsmelding 911031981/id1 as /p/doc1.pdf';
        $line2 = 'Archived sykepenger/inntektsmelding 911031981/id2 as /p/doc2.pdf';

        $log->appended(2026, $line1);
        $log->appended(2026, $line2);

        $logFile  = $this->tmpDir . '/NAV 2026/00 Altinn API/Importlogg.txt';
        $lines    = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        self::assertCount(2, $lines);
        self::assertStringContainsString($line1, $lines[0]);
        self::assertStringContainsString($line2, $lines[1]);
    }

    public function testAppendedCreatesNestedDirs(): void
    {
        $log = new ImportLog($this->tmpDir, $this->fixedNow());
        $log->appended(2025, 'some log line');

        $dir = $this->tmpDir . '/NAV 2025/00 Altinn API';
        self::assertDirectoryExists($dir);
    }

    public function testAppendedThrowsOnMkdirFailure(): void
    {
        // Use a regular FILE as the root so that building
        // "<root>/NAV 2026/00 Altinn API" is impossible — mkdir must fail.
        $blockingFile = sys_get_temp_dir() . '/ilblock_' . uniqid();
        file_put_contents($blockingFile, 'x');

        try {
            $log = new ImportLog($blockingFile, $this->fixedNow());
            $this->expectException(\RuntimeException::class);
            $log->appended(2026, 'should throw');
        } finally {
            unlink($blockingFile);
        }
    }
}
