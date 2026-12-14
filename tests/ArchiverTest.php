<?php

declare(strict_types=1);

namespace App\Tests;

use App\Archiver;
use App\Domain\InntektsmeldingPdf;
use App\Domain\NameResolver;
use App\Domain\PathResolver;
use App\Log\ImportLog;
use App\Log\Logger;
use App\Source\RawDoc;
use App\Source\Source;
use App\Storage\ArchiveWriter;
use App\Storage\StateStore;
use PHPUnit\Framework\TestCase;

// ---------------------------------------------------------------------------
// Test doubles
// ---------------------------------------------------------------------------

final class SpyLogger implements Logger
{
    /** @var list<string> */
    public array $warnings = [];
    /** @var list<string> */
    public array $errors   = [];

    public function info(string $message): void    {}
    public function warning(string $message): void { $this->warnings[] = $message; }
    public function error(string $message): void   { $this->errors[]   = $message; }
}

/**
 * A fake Source that emits a fixed list of RawDocs.
 * fetchNew() does NOT use $state at all, simulating a source that fetched fresh docs.
 *
 * @param list<RawDoc> $docs
 */
final class FakeSource implements Source
{
    /** @param list<RawDoc> $docs */
    public function __construct(
        private readonly string $id,
        private readonly array $docs,
        private readonly bool $throws = false,
    ) {}

    public function id(): string { return $this->id; }

    public function fetchNew(string $orgnr, StateStore $state, callable $onDoc, ?callable $onPage = null): void
    {
        if ($this->throws) {
            throw new \RuntimeException("FakeSource {$this->id} threw for org {$orgnr}");
        }
        if ($onPage !== null && $this->docs !== []) {
            $onPage(array_map(fn(RawDoc $d) => $d->fnr, $this->docs));
        }
        foreach ($this->docs as $doc) {
            $onDoc($doc);
        }
    }
}

/** A lookup that records what is prefetched and when, and names everyone it prefetched. */
final class PrefetchSpyLookup implements \App\Domain\NameLookup, \App\Domain\NamePrefetcher
{
    /** @var list<string> */
    public array $events = [];

    public function prefetch(iterable $fnrs): void
    {
        $this->events[] = 'prefetch ' . implode(',', is_array($fnrs) ? $fnrs : iterator_to_array($fnrs, false));
    }

    public function forFnr(string $fnr): ?\App\Domain\PersonName
    {
        $this->events[] = "forFnr {$fnr}";
        return \App\Domain\PersonName::of('Hansen', 'Ole');
    }
}

// ---------------------------------------------------------------------------
// ArchiverTest
// ---------------------------------------------------------------------------

final class ArchiverTest extends TestCase
{
    private string $tmpDir;
    private StateStore $state;
    private NameResolver $names;
    private PathResolver $paths;
    private ArchiveWriter $writer;
    private InntektsmeldingPdf $imPdf;
    private ImportLog $importLog;
    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/archiver_test_' . bin2hex(random_bytes(8));
        mkdir($this->tmpDir, 0755, true);

        $pdo = new \PDO('sqlite::memory:');
        $this->state = new StateStore($pdo);
        $this->state->init();

        $this->logger    = new SpyLogger();
        $this->names     = new NameResolver($this->state, null, $this->logger);
        $this->paths     = new PathResolver($this->tmpDir);
        $this->writer    = new ArchiveWriter($this->tmpDir);
        $this->imPdf     = new InntektsmeldingPdf(__DIR__ . '/../templates');
        $this->importLog = new ImportLog($this->tmpDir, fn() => time());
    }

    protected function tearDown(): void
    {
        // Clean up temp dir
        $this->rmrf($this->tmpDir);
    }

    private function rmrf(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }

    private function makeArchiver(array $sources): Archiver
    {
        return new Archiver(
            $sources,
            $this->state,
            $this->names,
            $this->paths,
            $this->writer,
            $this->imPdf,
            $this->importLog,
            $this->logger,
        );
    }

    // -------------------------------------------------------------------------
    // (a) sykepenger sykmelding → .json + .pdf; subsequent IM gets learned name
    // -------------------------------------------------------------------------

    public function testSykepengerSykmeldingAndImArchivedWithLearnedName(): void
    {
        $fnr = '12345678901';
        $sykmeldingDoc = new RawDoc(
            sourceId: 'sykepenger',
            docType: 'sykmelding',
            ytelse: 'sykepenger',
            id: 'sm-001',
            fnr: $fnr,
            json: [
                'sykmeldingId' => 'sm-001',
                'sykmeldt'     => ['fnr' => $fnr, 'navn' => 'Ola Hansen'],
                'sykmeldingPerioder' => [['fom' => '2024-01-10', 'tom' => '2024-01-20']],
            ],
            pdfBytes: '%PDF-fake-sykmelding',
            statusKey: null,
        );

        $imDoc = new RawDoc(
            sourceId: 'sykepenger',
            docType: 'inntektsmelding',
            ytelse: 'sykepenger',
            id: 'im-001',
            fnr: $fnr,
            json: ['innsendtTid' => '2024-01-15T12:00:00'],
            pdfBytes: null,
            statusKey: 'MOTTATT',
        );

        $source   = new FakeSource('sykepenger', [$sykmeldingDoc, $imDoc]);
        $archiver = $this->makeArchiver([$source]);
        $failures = $archiver->run(['999888777']);

        self::assertSame(0, $failures);

        // HR archives PDFs only: no .json anywhere
        $smDir = $this->tmpDir . '/NAV 2024/00 Sykmelding';
        self::assertDirectoryExists($smDir);
        self::assertCount(0, glob($smDir . '/*.json'), 'no .json');
        $smPdfs = glob($smDir . '/*.pdf');
        self::assertCount(1, $smPdfs, 'sykmelding .pdf must exist');

        // IM: should exist under "00 Sykepenger" with learned name in filename
        $imDir = $this->tmpDir . '/NAV 2024/00 Sykepenger';
        self::assertDirectoryExists($imDir);
        self::assertCount(0, glob($imDir . '/*.json'), 'no .json');
        $imFiles = glob($imDir . '/*.pdf');
        // Learned name 'Ola Hansen' → slug 'Ola_Hansen' should appear in filename
        self::assertStringContainsString('Hansen', basename($imFiles[0]));

        $imPdfs = glob($imDir . '/*.pdf');
        self::assertCount(1, $imPdfs, 'IM .pdf must exist (rendered)');
        self::assertStringStartsWith('%PDF-', file_get_contents($imPdfs[0]));
    }

    // -------------------------------------------------------------------------
    // (b) sykepenger IM (pdfBytes=null) → .json + rendered .pdf; ImportLog has line
    // -------------------------------------------------------------------------

    public function testSykepengerImWithNoPdfBytesGetsRenderedPdf(): void
    {
        $fnr   = '11111111111';
        $imDoc = new RawDoc(
            sourceId: 'sykepenger',
            docType: 'inntektsmelding',
            ytelse: 'sykepenger',
            id: 'im-002',
            fnr: $fnr,
            json: ['innsendtTid' => '2025-03-20T09:00:00'],
            pdfBytes: null,
            statusKey: 'MOTTATT',
        );

        $source   = new FakeSource('sykepenger', [$imDoc]);
        $archiver = $this->makeArchiver([$source]);
        $archiver->run(['123456789']);

        $imDir  = $this->tmpDir . '/NAV 2025/00 Sykepenger';
        $jsons  = glob($imDir . '/*.json');
        $pdfs   = glob($imDir . '/*.pdf');

        self::assertCount(0, $jsons, 'no .json');
        self::assertCount(1, $pdfs, 'rendered .pdf must exist');
        self::assertStringStartsWith('%PDF-', file_get_contents($pdfs[0]));

        // ImportLog line must exist for year 2025
        $logFile = $this->tmpDir . '/NAV 2025/00 Altinn API/Importlogg.txt';
        self::assertFileExists($logFile);
        self::assertStringContainsString('im-002', file_get_contents($logFile));
        self::assertStringContainsString('.pdf', file_get_contents($logFile), 'the log names the PDF');
        self::assertStringNotContainsString('.json', file_get_contents($logFile));
    }

    // -------------------------------------------------------------------------
    // (c) foreldrepenger IM → .json + rendered .pdf under "00 Foreldrepenger"
    // -------------------------------------------------------------------------

    public function testForeldrepengerImArchivedUnderCorrectCategory(): void
    {
        $fnr   = '22222222222';
        $imDoc = new RawDoc(
            sourceId: 'foreldrepenger',
            docType: 'inntektsmelding',
            ytelse: 'FORELDREPENGER',
            id: 'fp-001',
            fnr: $fnr,
            json: ['startdato' => '2025-06-01', 'innsendtTid' => '2025-06-01T10:00:00'],
            pdfBytes: null,
            statusKey: null,
        );

        $source   = new FakeSource('foreldrepenger', [$imDoc]);
        $archiver = $this->makeArchiver([$source]);
        $archiver->run(['123456789']);

        $fpDir = $this->tmpDir . '/NAV 2025/00 Foreldrepenger';
        self::assertDirectoryExists($fpDir);

        $jsons = glob($fpDir . '/*.json');
        $pdfs  = glob($fpDir . '/*.pdf');
        self::assertCount(0, $jsons, 'no .json');
        self::assertCount(1, $pdfs, 'rendered .pdf must exist');
        self::assertStringStartsWith('%PDF-', file_get_contents($pdfs[0]));
    }

    public function testLookedUpNameIsSurnameFirstInTheFileNameAndGivenNameFirstInThePdf(): void
    {
        if (trim((string) shell_exec('command -v pdftotext')) === '') {
            self::markTestSkipped('pdftotext not installed');
        }
        $this->names = new NameResolver($this->state, new PrefetchSpyLookup(), $this->logger);
        $imDoc = new RawDoc(
            sourceId: 'foreldrepenger',
            docType: 'inntektsmelding',
            ytelse: 'FORELDREPENGER',
            id: 'fp-002',
            fnr: '22222222222',
            json: ['startdato' => '2025-06-01', 'innsendtTid' => '2025-06-01T10:00:00'],
            pdfBytes: null,
            statusKey: null,
        );

        $this->makeArchiver([new FakeSource('foreldrepenger', [$imDoc])])->run(['123456789']);

        $pdfs = glob($this->tmpDir . '/NAV 2025/00 Foreldrepenger/*.pdf');
        self::assertCount(1, $pdfs);
        self::assertStringStartsWith('Hansen_Ole_', basename($pdfs[0]));
        // The layouts show the name in capitals, as NAV does.
        $text = mb_strtoupper((string) shell_exec('pdftotext ' . escapeshellarg($pdfs[0]) . ' -'));
        self::assertStringContainsString('OLE HANSEN', $text);
        self::assertStringNotContainsString('HANSEN OLE', $text);
    }

    // -------------------------------------------------------------------------
    // (d) idempotency: second run writes nothing new; statusKey change re-archives
    // -------------------------------------------------------------------------

    public function testIdempotencyAndStatusKeyRearchive(): void
    {
        $fnr   = '33333333333';
        $imDoc = new RawDoc(
            sourceId: 'sykepenger',
            docType: 'inntektsmelding',
            ytelse: 'sykepenger',
            id: 'im-idem',
            fnr: $fnr,
            json: ['innsendtTid' => '2024-05-10T08:00:00'],
            pdfBytes: '%PDF-original',
            statusKey: 'MOTTATT',
        );

        $source   = new FakeSource('sykepenger', [$imDoc]);
        $archiver = $this->makeArchiver([$source]);

        // First run
        $archiver->run(['123456789']);
        $dir   = $this->tmpDir . '/NAV 2024/00 Sykepenger';
        $files = glob($dir . '/*');
        $count = count($files);
        self::assertGreaterThan(0, $count, 'First run must produce files');

        // Capture mtimes
        $mtimes = [];
        foreach ($files as $f) {
            $mtimes[$f] = filemtime($f);
        }

        // Second run — same doc, same statusKey → no new files, no writes
        sleep(1); // ensure mtime would differ if re-written
        $archiver->run(['123456789']);
        $files2 = glob($dir . '/*');
        self::assertCount($count, $files2, 'No new files on second run');
        foreach ($files2 as $f) {
            if (isset($mtimes[$f])) {
                self::assertSame($mtimes[$f], filemtime($f), "File {$f} must not be re-written");
            }
        }

        // Status key change → should re-archive (overwrite with new content)
        $imDocGodkjent = new RawDoc(
            sourceId: 'sykepenger',
            docType: 'inntektsmelding',
            ytelse: 'sykepenger',
            id: 'im-idem',
            fnr: $fnr,
            json: ['innsendtTid' => '2024-05-10T08:00:00'],
            pdfBytes: '%PDF-godkjent',
            statusKey: 'GODKJENT',
        );
        $source2   = new FakeSource('sykepenger', [$imDocGodkjent]);
        $archiver2 = $this->makeArchiver([$source2]);
        $archiver2->run(['123456789']);

        // The GODKJENT doc has different pdfBytes, so the file content should have changed.
        // There must now be a new archived row for GODKJENT status in state.
        self::assertTrue(
            $this->state->seen('sykepenger', 'inntektsmelding', 'im-idem', 'GODKJENT'),
            'GODKJENT statusKey must be recorded',
        );
        // PDF file should now contain GODKJENT content (overwritten)
        $pdfFiles = glob($dir . '/*.pdf');
        self::assertCount(1, $pdfFiles);
        self::assertSame('%PDF-godkjent', file_get_contents($pdfFiles[0]), 'PDF must be re-archived on statusKey change');
    }

    // -------------------------------------------------------------------------
    // (e) unknown name (fnr not learned, no lookup) → placeholder filename
    // -------------------------------------------------------------------------

    public function testUnknownFnrUsesPlaceholderFilename(): void
    {
        $imDoc = new RawDoc(
            sourceId: 'sykepenger',
            docType: 'inntektsmelding',
            ytelse: 'sykepenger',
            id: 'im-unknown',
            fnr: '99999999999',
            json: ['innsendtTid' => '2024-07-01T00:00:00'],
            pdfBytes: '%PDF-unk',
            statusKey: 'MOTTATT',
        );

        $source   = new FakeSource('sykepenger', [$imDoc]);
        $archiver = $this->makeArchiver([$source]);
        $archiver->run(['123456789']);

        $dir   = $this->tmpDir . '/NAV 2024/00 Sykepenger';
        $jsons = glob($dir . '/*.pdf');
        self::assertCount(1, $jsons);
        $basename = basename($jsons[0]);
        // Must start with "Ukjent_" (placeholder) — not blank or leading underscore
        self::assertStringStartsWith('Ukjent_', $basename);
        self::assertNotSame('_', $basename[0]);

        // Warning must have been logged
        self::assertNotEmpty($this->logger->warnings, 'Warning expected for unknown fnr');
    }

    // -------------------------------------------------------------------------
    // (f) isolation: failure for org A does not prevent org B; run() returns count
    // -------------------------------------------------------------------------

    public function testSourceFailureIsolated(): void
    {
        $throwingSource = new FakeSource('bad-source', [], throws: true);

        // Two distinct docs (different ids) so dedup does not block the second org run
        $goodDocA = new RawDoc(
            sourceId: 'good-source',
            docType: 'inntektsmelding',
            ytelse: 'sykepenger',
            id: 'im-good-a',
            fnr: '44444444444',
            json: ['innsendtTid' => '2024-08-15T00:00:00'],
            pdfBytes: '%PDF-good-a',
            statusKey: 'MOTTATT',
        );
        $goodDocB = new RawDoc(
            sourceId: 'good-source',
            docType: 'inntektsmelding',
            ytelse: 'sykepenger',
            id: 'im-good-b',
            fnr: '55555555556',
            json: ['innsendtTid' => '2024-08-20T00:00:00'],
            pdfBytes: '%PDF-good-b',
            statusKey: 'MOTTATT',
        );
        // orgA gets docA, orgB gets docB — simulate per-org docs
        $goodSource = new class('good-source', $goodDocA, $goodDocB) implements Source {
            public function __construct(
                private readonly string $id,
                private readonly RawDoc $docA,
                private readonly RawDoc $docB,
            ) {}
            public function id(): string { return $this->id; }
            public function fetchNew(string $orgnr, StateStore $state, callable $onDoc, ?callable $onPage = null): void
            {
                $onDoc($orgnr === 'orgA' ? $this->docA : $this->docB);
            }
        };

        $archiver = $this->makeArchiver([$throwingSource, $goodSource]);
        $failures = $archiver->run(['orgA', 'orgB']);

        // throwingSource fails for both orgA and orgB → 2 failures
        self::assertSame(2, $failures, 'run() must return failure count = 2');

        // Good source must have archived one doc per org despite bad source failing
        $dir   = $this->tmpDir . '/NAV 2024/00 Sykepenger';
        $jsons = glob($dir . '/*.pdf');
        self::assertCount(2, $jsons, 'Good source must archive for both orgs');

        // Errors must be logged for the failures
        self::assertNotEmpty($this->logger->errors);
    }

    // -------------------------------------------------------------------------
    // (g) a document without a PDF (forespørsel) is not archived: nothing written, not recorded,
    // and a warning, since HR archives PDFs only.
    // -------------------------------------------------------------------------

    public function testDocumentWithoutPdfIsNotArchived(): void
    {
        $fnr = '55555555555';
        $doc = new RawDoc(
            sourceId: 'sykepenger',
            docType: 'forespoersel',
            ytelse: 'sykepenger',
            id: 'fp-req-001',
            fnr: $fnr,
            json: ['startdato' => '2024-09-01', 'opprettetTid' => '2024-09-01T10:00:00'],
            pdfBytes: null,
            statusKey: null,
        );

        $source   = new FakeSource('sykepenger', [$doc]);
        $archiver = $this->makeArchiver([$source]);
        $archiver->run(['123456789']);

        self::assertSame([], glob($this->tmpDir . '/*/*/*'), 'nothing written');
        self::assertFalse($this->state->seen('sykepenger', 'forespoersel', 'fp-req-001', null));
        self::assertNotEmpty(array_filter($this->logger->warnings, fn(string $w) => str_contains($w, 'no PDF')));
    }

    public function testPageIdsArePrefetchedBeforeTheDocumentsAreArchived(): void
    {
        $spy = new PrefetchSpyLookup();
        $this->names = new NameResolver($this->state, $spy, $this->logger);
        $doc = fn(string $id, string $fnr) => new RawDoc(
            sourceId: 'foreldrepenger', docType: 'inntektsmelding', ytelse: 'FORELDREPENGER', id: $id, fnr: $fnr,
            json: ['startdato' => '2026-05-01'], pdfBytes: '%PDF-x', statusKey: 'GODKJENT',
        );

        $this->makeArchiver([new FakeSource('foreldrepenger', [$doc('fr-1', '01010100001'), $doc('fr-2', '02020200002')])])
            ->run(['910000002']);

        $this->assertSame('prefetch 01010100001,02020200002', $spy->events[0]);
        $this->assertContains('forFnr 01010100001', $spy->events);
    }

    public function testAFailedNameLookupLeavesTheDocumentUnrecordedForTheNextRun(): void
    {
        $down = new class implements \App\Domain\NameLookup {
            public function forFnr(string $fnr): ?\App\Domain\PersonName { throw new \RuntimeException('name API failed (HTTP 503)'); }
        };
        $this->names = new NameResolver($this->state, $down, $this->logger);
        $doc = new RawDoc(
            sourceId: 'foreldrepenger', docType: 'inntektsmelding', ytelse: 'FORELDREPENGER', id: 'im-9', fnr: '09090900009',
            json: ['startdato' => '2026-05-01'], pdfBytes: '%PDF-x', statusKey: 'GODKJENT',
        );

        $failures = $this->makeArchiver([new FakeSource('foreldrepenger', [$doc])])->run(['910000002']);

        $this->assertSame(1, $failures);
        $this->assertFalse($this->state->seen('foreldrepenger', 'inntektsmelding', 'im-9', 'GODKJENT'), 'not filed under a placeholder');
    }

    public function testSoeknadWithoutPdfIsNotArchived(): void
    {
        $doc = new RawDoc(
            sourceId: 'sykepenger', docType: 'sykepengesoeknad', ytelse: 'sykepenger', id: 'sk-7', fnr: '07070700007',
            json: ['fom' => '2026-05-01', 'tom' => '2026-05-10'], pdfBytes: null, statusKey: null,
        );

        $this->makeArchiver([new FakeSource('sykepenger', [$doc])])->run(['910000001']);

        self::assertSame([], glob($this->tmpDir . '/*/*/*'));
        self::assertFalse($this->state->seen('sykepenger', 'sykepengesoeknad', 'sk-7', null));
        self::assertNotEmpty(array_filter($this->logger->warnings, fn(string $w) => str_contains($w, 'no PDF')));
    }

    // The overlap re-reads archived søknader every run; the source then passes no PDF. They must be
    // skipped quietly, not warned about.
    public function testAlreadyArchivedDocumentWithoutPdfBytesIsSkippedWithoutWarning(): void
    {
        $this->state->record('sykepenger', 'sykepengesoeknad', 'sk-8', null, '/x.pdf');
        $doc = new RawDoc(
            sourceId: 'sykepenger', docType: 'sykepengesoeknad', ytelse: 'sykepenger', id: 'sk-8', fnr: '08080800008',
            json: ['fom' => '2026-05-01', 'tom' => '2026-05-10'], pdfBytes: null, statusKey: null,
        );

        $this->makeArchiver([new FakeSource('sykepenger', [$doc])])->run(['910000001']);

        self::assertSame([], $this->logger->warnings);
    }

    // -------------------------------------------------------------------------
    // Short IDs: two documents whose names would clash never share a file
    // -------------------------------------------------------------------------

    private function clashingIm(string $id, string $statusKey): RawDoc
    {
        return new RawDoc(
            sourceId: 'im-hent',
            docType: 'inntektsmelding',
            ytelse: 'FORELDREPENGER',
            id: $id,
            fnr: '12345678901',
            json: ['startdato' => '2026-03-01'],
            pdfBytes: "%PDF-{$id}-{$statusKey}",
            statusKey: $statusKey,
        );
    }

    public function testASecondDocumentWithTheSameShortNameGetsTheFullId(): void
    {
        $first  = '3f2a9c1e-0000-4000-8000-000000000001';
        $second = '3f2a9c1e-0000-4000-8000-000000000002';
        $dir    = $this->tmpDir . '/NAV 2026/00 Foreldrepenger';

        $this->makeArchiver([new FakeSource('im-hent', [
            $this->clashingIm($first, 'A'),
            $this->clashingIm($second, 'A'),
        ])])->run(['910000001']);

        $base = $dir . '/' . $this->names->slugForFnr('12345678901') . '_Inntektsmelding_Foreldrepenger_260301_';
        $files = glob($dir . '/*.pdf');
        sort($files);
        self::assertSame(["{$base}{$second}.pdf", "{$base}3f2a9c1e.pdf"], $files);
        self::assertSame("%PDF-{$first}-A", file_get_contents("{$base}3f2a9c1e.pdf"));

        // A new version of either document goes to the file that document already has.
        $this->makeArchiver([new FakeSource('im-hent', [
            $this->clashingIm($second, 'B'),
            $this->clashingIm($first, 'B'),
        ])])->run(['910000001']);

        self::assertCount(2, glob($dir . '/*.pdf'));
        self::assertSame("%PDF-{$first}-B", file_get_contents("{$base}3f2a9c1e.pdf"));
        self::assertSame("%PDF-{$second}-B", file_get_contents("{$base}{$second}.pdf"));
    }
}
