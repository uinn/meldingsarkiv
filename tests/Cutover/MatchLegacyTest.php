<?php

declare(strict_types=1);

namespace App\Tests\Cutover;

use App\Storage\SeedImport;
use App\Storage\StateStore;
use Dompdf\Dompdf;
use PHPUnit\Framework\TestCase;

/**
 * tools/cutover/match_legacy.py: which documents of a trial run are already in the old Altinn 2 archive
 * (docs/cutover.md). Synthetic data only; the old PDFs are generated here.
 */
final class MatchLegacyTest extends TestCase
{
    private const TOOL = __DIR__ . '/../../tools/cutover/match_legacy.py';
    private const FNR_A = '01019900001';
    private const FNR_B = '02029900002';
    private const FNR_C = '03039900003';

    private string $dir;

    protected function setUp(): void
    {
        foreach (['python3', 'pdftotext'] as $bin) {
            if (trim((string) shell_exec('command -v ' . $bin)) === '') {
                $this->markTestSkipped("{$bin} not installed");
            }
        }
        $this->dir = sys_get_temp_dir() . '/match-legacy-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/old', 0700, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir) && is_dir($this->dir)) {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    public function testSeedsOnlyDocumentsProvenToBeInTheOldArchive(): void
    {
        $this->fixture();

        [$code, $out] = $this->runTool('seed', $this->dir . '/trial.sqlite3', $this->dir . '/share-files.tsv',
            '/mnt/gammelt-arkiv', $this->dir . '/old', $this->dir . '/nav.json',
            $this->dir . '/seed.tsv', $this->dir . '/report.txt');

        $this->assertSame(0, $code, $out);
        $state = new StateStore(new \PDO('sqlite::memory:'));
        $state->init();
        $this->assertSame(4, (new SeedImport($state))->import($this->dir . '/seed.tsv'), 'seed.tsv loads with bin/seed-archived.php');

        // Same period, same name.
        $this->assertTrue($state->seen('sykepenger', 'sykepengesoeknad', 'sk-name', null));
        // Same period under an earlier name: the old PDF carries the national ID.
        $this->assertTrue($state->seen('sykepenger', 'sykepengesoeknad', 'sk-renamed', null));
        // Same period, another person.
        $this->assertFalse($state->seen('sykepenger', 'sykepengesoeknad', 'sk-other', null));
        // Not on the share.
        $this->assertFalse($state->seen('sykepenger', 'sykepengesoeknad', 'sk-new', null));
        // A correction with the same period: the old archive has one file, already taken by the original.
        $this->assertFalse($state->seen('sykepenger', 'sykepengesoeknad', 'sk-name-fix', null));
        // No national ID at NAV: never matched on one (an empty ID is in every PDF).
        $this->assertFalse($state->seen('sykepenger', 'sykepengesoeknad', 'sk-nofnr', null));
        // An exact name wins over an older document's loose (two-word) match.
        $this->assertTrue($state->seen('sykepenger', 'sykepengesoeknad', 'sk-exact', null));
        $this->assertFalse($state->seen('sykepenger', 'sykepengesoeknad', 'sk-loose', null));
        // Altinn stamp equals NAV's innsendtTid: the same submission.
        $this->assertTrue($state->seen('foreldrepenger', 'inntektsmelding', 'im-same', 'GODKJENT'));
        // Same person and case, another submission (other time): not the same document.
        $this->assertFalse($state->seen('sykepenger', 'inntektsmelding', 'im-other', 'GODKJENT:2026-03-02T09:00:00'));
        // Without a receipt time there is nothing to compare the stamp with.
        $this->assertFalse($state->seen('k9', 'inntektsmelding', 'im-notime', 'MOTTATT'));

        $seed = file_get_contents($this->dir . '/seed.tsv');
        $this->assertStringContainsString("sykepenger\tsykepengesoeknad\tsk-name\t\t/mnt/gammelt-arkiv/NAV 2026/00 Sykepenger/Nordmann_Ola_260105-260120_b1.pdf\n", $seed);
        $this->assertStringContainsString("foreldrepenger\tinntektsmelding\tim-same\tGODKJENT\t/mnt/gammelt-arkiv/NAV 2026/00 Foreldrepenger/Hansen_Kari_Inntektsmelding_Foreldrepenger_260201_b4.pdf\n", $seed);

        $report = file_get_contents($this->dir . '/report.txt');
        $this->assertStringContainsString("5\tsykepenger / sykepengesoeknad / not in old archive: will be archived", $report);
        $this->assertSame('600', substr(sprintf('%o', fileperms($this->dir . '/seed.tsv')), -3), 'old paths carry names');
        $this->assertStringContainsString("sykepenger\tsykepengesoeknad\tsk-other", $report);
        $this->assertStringNotContainsString('Nordmann', $out, 'no names on stdout');
    }

    // candidates: the old PDFs the seed step must read, i.e. the same-period søknader for every søknad
    // without its own file by name (another name, or a correction whose file the original took) and
    // every old inntektsmelding (matched on national ID, not name).
    public function testCandidatesListsTheOldPdfsToCopy(): void
    {
        $this->fixture();

        [$code, $out] = $this->runTool('candidates', $this->dir . '/trial.sqlite3', $this->dir . '/share-files.tsv', $this->dir . '/nav.json');

        $this->assertSame(0, $code, $out);
        $this->assertSame([
            'NAV 2026/00 Foreldrepenger/Hansen_Kari_Inntektsmelding_Foreldrepenger_260201_b4.pdf',
            'NAV 2026/00 Sykepenger/Berg_Per_Inntektsmelding_Sykepenger_260301_b5.pdf',
            'NAV 2026/00 Sykepenger/Lund_Kari_Lise_260401-260410_b6.pdf',
            'NAV 2026/00 Sykepenger/Nordmann_Ola_260105-260120_b1.pdf',
            'NAV 2026/00 Sykepenger/Olsen_Eva_260210-260220_b2.pdf',
            'NAV 2026/00 Sykepenger/Olsen_Eva_260301-260310_b3.pdf',
        ], explode("\n", trim($out)));
    }

    public function testMissingCopyOfACandidateStopsTheSeed(): void
    {
        $this->fixture();
        unlink($this->dir . '/old/NAV 2026/00 Sykepenger/Olsen_Eva_260210-260220_b2.pdf');

        [$code, $out] = $this->runTool('seed', $this->dir . '/trial.sqlite3', $this->dir . '/share-files.tsv',
            '/mnt/gammelt-arkiv', $this->dir . '/old', $this->dir . '/nav.json',
            $this->dir . '/seed.tsv', $this->dir . '/report.txt');

        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('candidates', $out);
        $this->assertFileDoesNotExist($this->dir . '/seed.tsv');
    }

    private function fixture(): void
    {
        $pdo = new \PDO('sqlite:' . $this->dir . '/trial.sqlite3');
        $trial = new StateStore($pdo);
        $trial->init();
        $a = '/arkiv/NAV 2026/00 Sykepenger/';
        $trial->record('sykepenger', 'sykepengesoeknad', 'sk-name', null, $a . 'Nordmann_Ola_260105-260120_sk-name.pdf');
        $trial->record('sykepenger', 'sykepengesoeknad', 'sk-name-fix', null, $a . 'Nordmann_Ola_260105-260120_sk-name-fix.pdf');
        $trial->record('sykepenger', 'sykepengesoeknad', 'sk-nofnr', null, $a . 'Moe_Jon_260301-260310_sk-nofnr.pdf');
        $trial->record('sykepenger', 'sykepengesoeknad', 'sk-loose', null, $a . 'Lund_Kari_Anne_260401-260410_sk-loose.pdf');
        $trial->record('sykepenger', 'sykepengesoeknad', 'sk-exact', null, $a . 'Lund_Kari_Lise_260401-260410_sk-exact.pdf');
        $trial->record('sykepenger', 'sykepengesoeknad', 'sk-renamed', null, $a . 'Lie_Eva_260210-260220_sk-renamed.pdf');
        $trial->record('sykepenger', 'sykepengesoeknad', 'sk-other', null, $a . 'Dahl_Nils_260301-260310_sk-other.pdf');
        $trial->record('sykepenger', 'sykepengesoeknad', 'sk-new', null, $a . 'Nordmann_Ola_260621-260630_sk-new.pdf');
        $trial->record('foreldrepenger', 'inntektsmelding', 'im-same', 'GODKJENT',
            '/arkiv/NAV 2026/00 Foreldrepenger/Hansen_Kari_Inntektsmelding_Foreldrepenger_260201_im-same.pdf');
        $trial->record('sykepenger', 'inntektsmelding', 'im-other', 'GODKJENT:2026-03-02T09:00:00',
            $a . 'Berg_Per_Inntektsmelding_Sykepenger_260302_im-other.pdf');
        $trial->record('k9', 'inntektsmelding', 'im-notime', 'MOTTATT',
            '/arkiv/NAV 2026/00 Annet/Hansen_Kari_Inntektsmelding_Pleiepenger_260201_im-notime.pdf');
        unset($trial, $pdo);

        // The old archive: søknad names carry yymmdd periods, IM PDFs Altinn's submission stamp.
        $old = [
            'NAV 2026/00 Sykepenger/Nordmann_Ola_260105-260120_b1.pdf' => 'Søknad ' . self::FNR_A,
            'NAV 2026/00 Sykepenger/Olsen_Eva_260210-260220_b2.pdf' => 'Søknad ' . self::FNR_B,
            'NAV 2026/00 Sykepenger/Olsen_Eva_260301-260310_b3.pdf' => 'Søknad ' . self::FNR_B,
            'NAV 2026/00 Sykepenger/Lund_Kari_Lise_260401-260410_b6.pdf' => 'Søknad ' . self::FNR_C,
            'NAV 2026/00 Foreldrepenger/Hansen_Kari_Inntektsmelding_Foreldrepenger_260201_b4.pdf'
                => 'Arbeidstakers fødselsnummer ' . self::FNR_A . '<br>01.02.2026 10:15:30 AR40000001',
            'NAV 2026/00 Sykepenger/Berg_Per_Inntektsmelding_Sykepenger_260301_b5.pdf'
                => 'Arbeidstakers fødselsnummer ' . self::FNR_C . '<br>15.01.2026 08:00:00 AR40000002',
        ];
        $listing = '';
        foreach ($old as $path => $text) {
            @mkdir(dirname($this->dir . '/old/' . $path), 0700, true);
            $pdf = new Dompdf();
            $pdf->loadHtml("<p>{$text}</p>");
            $pdf->render();
            file_put_contents($this->dir . '/old/' . $path, $pdf->output());
            $listing .= "2026-03-01\t1000\t{$path}\n";
        }
        file_put_contents($this->dir . '/share-files.tsv', "NAV 2026/\n" . $listing);

        // NAV's lists (tools/cutover/dump-nav.php): one row per document.
        file_put_contents($this->dir . '/nav.json', json_encode([
            ['source' => 'sykepenger', 'doctype' => 'sykepengesoeknad', 'id' => 'sk-name', 'fnr' => self::FNR_A, 'received' => '2026-01-21T10:00:00'],
            ['source' => 'sykepenger', 'doctype' => 'sykepengesoeknad', 'id' => 'sk-name-fix', 'fnr' => self::FNR_A, 'received' => '2026-01-22T10:00:00'],
            ['source' => 'sykepenger', 'doctype' => 'sykepengesoeknad', 'id' => 'sk-nofnr', 'fnr' => '', 'received' => '2026-03-11T11:00:00'],
            ['source' => 'sykepenger', 'doctype' => 'sykepengesoeknad', 'id' => 'sk-loose', 'fnr' => self::FNR_B, 'received' => '2026-04-11T09:00:00'],
            ['source' => 'sykepenger', 'doctype' => 'sykepengesoeknad', 'id' => 'sk-exact', 'fnr' => self::FNR_C, 'received' => '2026-04-11T10:00:00'],
            ['source' => 'sykepenger', 'doctype' => 'sykepengesoeknad', 'id' => 'sk-renamed', 'fnr' => self::FNR_B, 'received' => '2026-02-21T10:00:00'],
            ['source' => 'sykepenger', 'doctype' => 'sykepengesoeknad', 'id' => 'sk-other', 'fnr' => self::FNR_A, 'received' => '2026-03-11T10:00:00'],
            ['source' => 'sykepenger', 'doctype' => 'sykepengesoeknad', 'id' => 'sk-new', 'fnr' => self::FNR_A, 'received' => '2026-07-01T10:00:00'],
            ['source' => 'foreldrepenger', 'doctype' => 'inntektsmelding', 'id' => 'im-same', 'fnr' => self::FNR_A, 'received' => '2026-02-01T10:15:31.42'],
            ['source' => 'sykepenger', 'doctype' => 'inntektsmelding', 'id' => 'im-other', 'fnr' => self::FNR_C, 'received' => '2026-03-02T09:00:00'],
            ['source' => 'k9', 'doctype' => 'inntektsmelding', 'id' => 'im-notime', 'fnr' => self::FNR_A, 'received' => ''],
        ]));
    }

    /** @return array{int, string} exit code, stdout + stderr */
    private function runTool(string ...$args): array
    {
        $cmd = 'python3 -I ' . escapeshellarg(self::TOOL) . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
        exec($cmd, $lines, $code);

        return [$code, implode("\n", $lines)];
    }
}
