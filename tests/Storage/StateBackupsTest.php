<?php

declare(strict_types=1);

namespace App\Tests\Storage;

use App\Storage\StateBackups;
use App\Storage\StateStore;
use PHPUnit\Framework\TestCase;

/** Nightly copies of the state DB: one per run, private, the newest 14 kept. */
final class StateBackupsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/state-backups-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function store(): StateStore
    {
        $s = new StateStore(new \PDO('sqlite::memory:'));
        $s->init();

        return $s;
    }

    public function testCreateWritesATimestampedPrivateCopy(): void
    {
        $path = (new StateBackups($this->dir))->create($this->store(), new \DateTimeImmutable('2026-11-08 01:00:07'));

        $this->assertSame($this->dir . '/state-20261108-010007.sqlite3', $path);
        $this->assertFileExists($path);
        $this->assertSame('600', substr(sprintf('%o', fileperms($path)), -3));
        $this->assertSame('700', substr(sprintf('%o', fileperms($this->dir)), -3));
    }

    public function testPruneKeepsTheNewestAndLeavesOtherFilesAlone(): void
    {
        mkdir($this->dir);
        foreach (range(1, 16) as $d) {
            touch(sprintf('%s/state-202611%02d-010000.sqlite3', $this->dir, $d));
        }
        touch($this->dir . '/notes.txt');

        $removed = (new StateBackups($this->dir))->prune(14);

        $this->assertSame(2, $removed);
        $this->assertFileDoesNotExist($this->dir . '/state-20261101-010000.sqlite3');
        $this->assertFileDoesNotExist($this->dir . '/state-20261102-010000.sqlite3');
        $this->assertFileExists($this->dir . '/state-20261103-010000.sqlite3');
        $this->assertFileExists($this->dir . '/notes.txt');
    }
}
