<?php

declare(strict_types=1);

namespace App\Tests;

use PHPUnit\Framework\TestCase;

final class RenderSamplesTest extends TestCase
{
    private const SCRIPT = __DIR__ . '/../bin/render-samples.php';

    public function testEveryFixtureRendersToAPdf(): void
    {
        $dir = sys_get_temp_dir() . '/render-samples-' . bin2hex(random_bytes(4));
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(self::SCRIPT) . ' ' . escapeshellarg($dir) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));

        $fixtures = glob(__DIR__ . '/fixtures/im/*.json');
        $this->assertCount(7, $fixtures);
        foreach ($fixtures as $f) {
            $pdf = $dir . '/' . basename($f, '.json') . '.pdf';
            $this->assertFileExists($pdf);
            $this->assertStringStartsWith('%PDF-', (string) file_get_contents($pdf));
        }
        array_map('unlink', glob($dir . '/*') ?: []);
        rmdir($dir);
    }

    public function testNoOutdirIsUsageError(): void
    {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(self::SCRIPT) . ' 2>&1', $out, $code);
        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('Usage', implode("\n", $out));
    }
}
