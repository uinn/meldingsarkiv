<?php

namespace App\Tests\Storage;

use App\Storage\SeedImport;
use App\Storage\StateStore;
use PHPUnit\Framework\TestCase;

/**
 * Cutover from the old Altinn 2 script: NAV documents already in the old archive are recorded as archived
 * before the first run, so the archiver files only what the old script never got.
 */
final class SeedImportTest extends TestCase
{
    private function state(): StateStore
    {
        $s = new StateStore(new \PDO('sqlite::memory:'));
        $s->init();

        return $s;
    }

    private function tsv(string $content): string
    {
        $f = tempnam(sys_get_temp_dir(), 'seed');
        file_put_contents($f, $content);

        return $f;
    }

    public function testRecordsEachLineAsArchived(): void
    {
        $state = $this->state();
        $f = $this->tsv(
            "sykepenger\tsykepengesoeknad\tsk-1\t\t/arkiv/NAV 2025/00 Sykepenger/a.pdf\n"
            . "foreldrepenger\tinntektsmelding\tim-1\tGODKJENT\t/arkiv/NAV 2026/00 Foreldrepenger/b.pdf\n"
        );

        $this->assertSame(2, (new SeedImport($state))->import($f));
        unlink($f);

        $this->assertTrue($state->seen('sykepenger', 'sykepengesoeknad', 'sk-1', null), 'empty status_key is null');
        $this->assertTrue($state->seen('foreldrepenger', 'inntektsmelding', 'im-1', 'GODKJENT'));
    }

    public function testImportingTwiceIsHarmless(): void
    {
        $state = $this->state();
        $f = $this->tsv("sykepenger\tsykepengesoeknad\tsk-1\t\t/a.pdf\n");
        (new SeedImport($state))->import($f);
        $this->assertSame(1, (new SeedImport($state))->import($f));
        unlink($f);
        $this->assertTrue($state->seen('sykepenger', 'sykepengesoeknad', 'sk-1', null));
    }

    public function testBlankLinesAndCommentsAreSkipped(): void
    {
        $f = $this->tsv("# source_id\tdoctype\tid\tstatus_key\tfilepath\n\nsykepenger\tsykepengesoeknad\tsk-1\t\t/a.pdf\n");
        $this->assertSame(1, (new SeedImport($this->state()))->import($f));
        unlink($f);
    }

    public function testAMalformedLineStopsTheImportAndNamesTheLine(): void
    {
        $f = $this->tsv("sykepenger\tsykepengesoeknad\tsk-1\t\t/a.pdf\nsykepenger\tonly-three\tfields\n");
        try {
            (new SeedImport($this->state()))->import($f);
            $this->fail('expected an exception');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('line 2', $e->getMessage());
        } finally {
            unlink($f);
        }
    }
}
