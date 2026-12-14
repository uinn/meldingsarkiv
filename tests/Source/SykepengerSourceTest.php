<?php

declare(strict_types=1);

namespace App\Tests\Source;

use App\Api\JsonHttp;
use App\Log\Logger;
use App\Source\RawDoc;
use App\Source\ReceivedFrom;
use App\Source\SykepengerSource;
use App\Storage\StateStore;
use App\YtelseSource;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class SykepengerSourceTest extends TestCase
{
    private const ORGNR = '910000001';
    private const BASE_URL = 'https://sp.test';
    /** The machinery is tested on every document type; HR's default selection has its own test. */
    private const ALL_DOCTYPES = ['sykmelding', 'sykepengesoeknad', 'forespoersel', 'inntektsmelding'];

    private function makeState(): StateStore
    {
        $pdo = new \PDO('sqlite::memory:');
        $store = new StateStore($pdo);
        $store->init();
        return $store;
    }

    private function makeCfg(): YtelseSource
    {
        return new YtelseSource(
            id: 'sykepenger',
            baseUrl: self::BASE_URL,
            altinnResource: 'urn:altinn:resource:nav_sykemelding',
            kind: 'sykepenger',
            ytelseTypes: [],
            enabled: true,
        );
    }

    private function makeHttp(array $responses, array &$history = []): JsonHttp
    {
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);
        return new JsonHttp($client, 'test-api-key', 1, fn(int $a) => null);
    }

    // ARCHIVE_FROM: documents NAV received before the date are in the old archive. They are not announced,
    // their PDFs are not fetched and they are not archived; the cursor still moves past them.
    public function testDocumentsReceivedBeforeArchiveFromAreSkipped(): void
    {
        $history = [];
        $json = fn($b) => new Response(200, ['Content-Type' => 'application/json'], json_encode($b));
        $responses = [
            $json([
                ['loepenr' => 1, 'soeknadId' => 'sk-old', 'fnr' => '01010100000', 'mottatTid' => '2025-12-31T23:59:00'],
                ['loepenr' => 2, 'soeknadId' => 'sk-new', 'fnr' => '02020200000', 'mottatTid' => '2026-01-01T00:01:00'],
            ]),
            new Response(200, ['Content-Type' => 'application/pdf'], '%PDF'),
            $json([]),
            $json([
                ['loepenr' => 1, 'id' => 'im-old', 'sykmeldtFnr' => '03030300000', 'status' => 'GODKJENT', 'innsendtTid' => '2025-11-01T10:00:00'],
                ['loepenr' => 2, 'id' => 'im-new', 'sykmeldtFnr' => '04040400000', 'status' => 'GODKJENT', 'innsendtTid' => '2026-02-01T10:00:00'],
            ]),
            $json([]),
        ];
        $state = $this->makeState();
        $events = [];
        $logger = new class implements Logger {
            public array $infos = [];
            public function info(string $message): void { $this->infos[] = $message; }
            public function warning(string $message): void {}
            public function error(string $message): void {}
        };

        (new SykepengerSource($this->makeCfg(), $this->makeHttp($responses, $history), logger: $logger,
            receivedFrom: new ReceivedFrom('2026-01-01')))->fetchNew(
            self::ORGNR,
            $state,
            function (RawDoc $d) use (&$events): void { $events[] = "doc {$d->id}"; },
            function (array $fnrs) use (&$events): void { $events[] = 'page ' . implode(',', $fnrs); },
        );

        $this->assertSame(['page 02020200000', 'doc sk-new', 'page 04040400000', 'doc im-new'], $events);
        $this->assertCount(5, $history, 'one PDF request, for sk-new only');
        $this->assertSame(2, $state->cursor(self::ORGNR, 'sykepenger:sykepengesoeknad'));
        $this->assertSame(2, $state->cursor(self::ORGNR, 'sykepenger:inntektsmelding'));
        $this->assertSame([
            'sykepenger sykepengesoeknad org 910000001: 1 received before 2026-01-01 skipped (ARCHIVE_FROM)',
            'sykepenger inntektsmelding org 910000001: 1 received before 2026-01-01 skipped (ARCHIVE_FROM)',
        ], $logger->infos);
    }

    // The overlap re-reads rows at or below the cursor every run. One received before ARCHIVE_FROM was
    // logged by the run that first saw it; logging it again would mail cron every night.
    public function testSkippedDocumentReReadByTheOverlapIsNotLoggedAgain(): void
    {
        $history = [];
        $json = fn($b) => new Response(200, ['Content-Type' => 'application/json'], json_encode($b));
        $responses = [
            $json([
                ['loepenr' => 5, 'soeknadId' => 'sk-old', 'fnr' => '01010100000', 'mottatTid' => '2025-12-31T23:59:00'],
                ['loepenr' => 6, 'soeknadId' => 'sk-old-new', 'fnr' => '02020200000', 'mottatTid' => '2025-12-30T10:00:00'],
            ]),
            $json([]),
            $json([['loepenr' => 4, 'id' => 'im-old', 'sykmeldtFnr' => '03030300000', 'status' => 'GODKJENT', 'innsendtTid' => '2025-11-01T10:00:00']]),
            $json([]),
        ];
        $state = $this->makeState();
        $state->setCursor(self::ORGNR, 'sykepenger:sykepengesoeknad', 5);
        $state->setCursor(self::ORGNR, 'sykepenger:inntektsmelding', 7);
        $logger = new class implements Logger {
            public array $infos = [];
            public function info(string $message): void { $this->infos[] = $message; }
            public function warning(string $message): void {}
            public function error(string $message): void {}
        };

        (new SykepengerSource($this->makeCfg(), $this->makeHttp($responses, $history), logger: $logger,
            receivedFrom: new ReceivedFrom('2026-01-01')))->fetchNew(self::ORGNR, $state, fn(RawDoc $d) => null);

        $this->assertSame(6, $state->cursor(self::ORGNR, 'sykepenger:sykepengesoeknad'));
        $this->assertSame(
            ['sykepenger sykepengesoeknad org 910000001: 1 received before 2026-01-01 skipped (ARCHIVE_FROM)'],
            $logger->infos,
            'only sk-old-new (6, above the cursor) is news; sk-old (5) and im-old (4) were logged by earlier runs',
        );
    }

    // A søknad whose PDF cannot be fetched fails the søknad drain only: inntektsmeldinger for the org are
    // still fetched, the søknad cursor stays (retried next run), and the run reports the failure.
    public function testAFailingSoeknadPdfDoesNotStopTheInntektsmeldinger(): void
    {
        $history = [];
        $json = fn($b) => new Response(200, ['Content-Type' => 'application/json'], json_encode($b));
        $responses = [
            $json([['loepenr' => 1, 'soeknadId' => 'sk-1', 'fnr' => '03030300000', 'status' => 'SENDT']]),
            new Response(404, [], 'not found'),
            $json([['loepenr' => 1, 'id' => 'im-1', 'sykmeldtFnr' => '03030300000', 'status' => 'GODKJENT', 'innsendtTid' => '2026-05-01T10:00:00']]),
            $json([]),
        ];
        $state = $this->makeState();
        $docs = [];

        try {
            (new SykepengerSource($this->makeCfg(), $this->makeHttp($responses, $history)))
                ->fetchNew(self::ORGNR, $state, function (RawDoc $d) use (&$docs) { $docs[] = $d->id; });
            $this->fail('expected the søknad failure to be reported');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('sykepengesoeknad', $e->getMessage());
        }

        $this->assertSame(['im-1'], $docs, 'inntektsmeldinger still archived');
        $this->assertNull($state->cursor(self::ORGNR, 'sykepenger:sykepengesoeknad'), 'søknad cursor not moved');
    }

    // HR archives søknader and inntektsmeldinger only: by default no sykmeldinger and no forespørsler
    // are fetched.
    public function testByDefaultOnlySoeknaderAndInntektsmeldingerAreFetched(): void
    {
        $history = [];
        $json = fn($b) => new Response(200, ['Content-Type' => 'application/json'], json_encode($b));
        (new SykepengerSource($this->makeCfg(), $this->makeHttp([$json([]), $json([])], $history)))
            ->fetchNew(self::ORGNR, $this->makeState(), fn(RawDoc $d) => null);

        $this->assertSame(
            ['/v1/sykepengesoeknader', '/v1/inntektsmeldinger'],
            array_map(fn($h) => $h['request']->getUri()->getPath(), $history),
        );
    }

    // (a) 2-page sykmelding drain: page1=[1,2], page2=[3], page3=[] → 3 docs, cursor=3
    public function testSykmeldingTwoPageDrainSetsCorrectCursor(): void
    {
        $page1 = [
            ['loepenr' => 1, 'sykmeldingId' => 'sm-1', 'sykmeldt' => ['fnr' => '01010100000'], 'status' => 'NY'],
            ['loepenr' => 2, 'sykmeldingId' => 'sm-2', 'sykmeldt' => ['fnr' => '02020200000'], 'status' => 'SENDT'],
        ];
        $page2 = [
            ['loepenr' => 3, 'sykmeldingId' => 'sm-3', 'sykmeldt' => ['fnr' => '03030300000'], 'status' => 'SENDT'],
        ];
        $page3 = [];

        $responses = [
            // sykmelding page1 (list)
            new Response(200, ['Content-Type' => 'application/json'], json_encode($page1)),
            // sykmelding PDF for sm-1
            new Response(200, ['Content-Type' => 'application/pdf'], '%PDF-sm-1'),
            // sykmelding PDF for sm-2
            new Response(200, ['Content-Type' => 'application/pdf'], '%PDF-sm-2'),
            // sykmelding page2 (list)
            new Response(200, ['Content-Type' => 'application/json'], json_encode($page2)),
            // sykmelding PDF for sm-3
            new Response(200, ['Content-Type' => 'application/pdf'], '%PDF-sm-3'),
            // sykmelding page3 (list) — empty → stop
            new Response(200, ['Content-Type' => 'application/json'], json_encode($page3)),
            // sykepengesoeknad page1 — empty
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            // forespoersel page1 — empty
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            // inntektsmelding page1 — empty
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
        ];

        $history = [];
        $http = $this->makeHttp($responses, $history);
        $state = $this->makeState();
        $source = new SykepengerSource($this->makeCfg(), $http, docTypes: self::ALL_DOCTYPES);

        $docs = [];
        $source->fetchNew(self::ORGNR, $state, function (RawDoc $d) use (&$docs): void {
            $docs[] = $d;
        });

        $this->assertCount(3, $docs);
        $this->assertSame(3, $state->cursor(self::ORGNR, 'sykepenger:sykmelding'));
    }

    // (b) sykmelding/soeknad have pdfBytes set; forespoersel/IM have null
    // Each list page's IDs go to onPage before its documents; empty pages are not announced.
    public function testPageIdsReachOnPageBeforeTheirDocuments(): void
    {
        $page1 = [
            ['loepenr' => 1, 'sykmeldingId' => 'sm-1', 'sykmeldt' => ['fnr' => '01010100000'], 'status' => 'SENDT'],
            ['loepenr' => 2, 'sykmeldingId' => 'sm-2', 'sykmeldt' => ['fnr' => '02020200000'], 'status' => 'SENDT'],
        ];
        $page2 = [['loepenr' => 1, 'soeknadId' => 'sk-1', 'fnr' => '03030300000', 'status' => 'SENDT']];
        $json = fn($b) => new Response(200, ['Content-Type' => 'application/json'], json_encode($b));
        $pdf  = fn() => new Response(200, ['Content-Type' => 'application/pdf'], '%PDF');
        $responses = [
            $json($page1), $pdf(), $pdf(), $json([]),      // sykmelding
            $json($page2), $pdf(), $json([]),              // søknad
            $json([]), $json([]),                          // forespørsel, inntektsmelding
        ];
        $events = [];

        (new SykepengerSource($this->makeCfg(), $this->makeHttp($responses), docTypes: self::ALL_DOCTYPES))->fetchNew(
            self::ORGNR,
            $this->makeState(),
            function (RawDoc $d) use (&$events): void { $events[] = "doc {$d->id}"; },
            function (array $fnrs) use (&$events): void { $events[] = 'page ' . implode(',', $fnrs); },
        );

        // Sykmelding pages are never announced: their names come from the documents themselves.
        $this->assertSame(['doc sm-1', 'doc sm-2', 'page 03030300000', 'doc sk-1'], $events);
    }

    // The overlap re-reads archived documents every run; only IDs of documents not archived yet
    // are announced, so a run with nothing new sends no IDs to the name API.
    public function testOnPageGetsOnlyIdsOfDocumentsNotYetArchived(): void
    {
        $state = $this->makeState();
        $state->record('sykepenger', 'sykepengesoeknad', 'sk-1', null, '/x.json');
        $page = [
            ['loepenr' => 1, 'soeknadId' => 'sk-1', 'fnr' => '03030300000', 'status' => 'SENDT'],
            ['loepenr' => 2, 'soeknadId' => 'sk-2', 'fnr' => '04040400000', 'status' => 'SENDT'],
        ];
        $json = fn($b) => new Response(200, ['Content-Type' => 'application/json'], json_encode($b));
        $responses = [
            $json([]),                                                                  // sykmelding
            $json($page), new Response(200, ['Content-Type' => 'application/pdf'], '%PDF'), $json([]), // søknad
            $json([]), $json([]),                                                       // forespørsel, IM
        ];
        $pages = [];

        (new SykepengerSource($this->makeCfg(), $this->makeHttp($responses), docTypes: self::ALL_DOCTYPES))->fetchNew(
            self::ORGNR, $state, fn(RawDoc $d) => null,
            function (array $fnrs) use (&$pages): void { $pages[] = $fnrs; },
        );

        $this->assertSame([['04040400000']], $pages);
    }

    public function testPdfBytesSetForSykmeldingAndSoeknadOnlyNullForOthers(): void
    {
        $sykmeldingItem = [
            'loepenr' => 1, 'sykmeldingId' => 'sm-1', 'sykmeldt' => ['fnr' => '01010100000'], 'status' => 'SENDT',
        ];
        $soeknadItem = [
            'loepenr' => 1, 'soeknadId' => 'sk-1', 'fnr' => '01010100000', 'status' => 'SENDT',
        ];
        $forespoerselItem = [
            'loepenr' => 1, 'navReferanseId' => 'fr-1', 'fnr' => '01010100000', 'status' => 'AKTIV',
        ];
        $imItem = [
            'loepenr' => 1, 'id' => 'im-1', 'sykmeldtFnr' => '01010100000',
            'status' => 'GODKJENT', 'innsendtTid' => '2026-01-02T10:00:00',
        ];

        $responses = [
            // sykmelding page1
            new Response(200, ['Content-Type' => 'application/json'], json_encode([$sykmeldingItem])),
            // sykmelding pdf
            new Response(200, ['Content-Type' => 'application/pdf'], '%PDF-sykmelding'),
            // sykmelding page2 empty
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            // soeknad page1
            new Response(200, ['Content-Type' => 'application/json'], json_encode([$soeknadItem])),
            // soeknad pdf
            new Response(200, ['Content-Type' => 'application/pdf'], '%PDF-soeknad'),
            // soeknad page2 empty
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            // forespoersel page1
            new Response(200, ['Content-Type' => 'application/json'], json_encode([$forespoerselItem])),
            // forespoersel page2 empty
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            // inntektsmelding page1
            new Response(200, ['Content-Type' => 'application/json'], json_encode([$imItem])),
            // inntektsmelding page2 empty
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
        ];

        $http = $this->makeHttp($responses);
        $state = $this->makeState();
        $source = new SykepengerSource($this->makeCfg(), $http, docTypes: self::ALL_DOCTYPES);

        $docs = [];
        $source->fetchNew(self::ORGNR, $state, function (RawDoc $d) use (&$docs): void {
            $docs[] = $d;
        });

        $this->assertCount(4, $docs);
        $sm = $docs[0];
        $sk = $docs[1];
        $fr = $docs[2];
        $im = $docs[3];

        $this->assertSame('%PDF-sykmelding', $sm->pdfBytes);
        $this->assertSame('%PDF-soeknad', $sk->pdfBytes);
        $this->assertNull($fr->pdfBytes);
        $this->assertNull($im->pdfBytes);
    }

    // (c) statusKey: IM = "GODKJENT:2026-01-02T...", forespoersel = "AKTIV", sykmelding/soeknad = null
    public function testStatusKeyPerDoctype(): void
    {
        $sykmeldingItem = [
            'loepenr' => 1, 'sykmeldingId' => 'sm-1', 'sykmeldt' => ['fnr' => '01010100000'], 'status' => 'SENDT',
        ];
        $soeknadItem = [
            'loepenr' => 1, 'soeknadId' => 'sk-1', 'fnr' => '01010100000', 'status' => 'SENDT',
        ];
        $forespoerselItem = [
            'loepenr' => 1, 'navReferanseId' => 'fr-1', 'fnr' => '01010100000', 'status' => 'AKTIV',
        ];
        $imItem = [
            'loepenr' => 1, 'id' => 'im-1', 'sykmeldtFnr' => '01010100000',
            'status' => 'GODKJENT', 'innsendtTid' => '2026-01-02T10:00:00',
        ];

        $responses = [
            new Response(200, ['Content-Type' => 'application/json'], json_encode([$sykmeldingItem])),
            new Response(200, ['Content-Type' => 'application/pdf'], '%PDF'),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([$soeknadItem])),
            new Response(200, ['Content-Type' => 'application/pdf'], '%PDF'),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([$forespoerselItem])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([$imItem])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
        ];

        $http = $this->makeHttp($responses);
        $state = $this->makeState();
        $source = new SykepengerSource($this->makeCfg(), $http, docTypes: self::ALL_DOCTYPES);

        $docs = [];
        $source->fetchNew(self::ORGNR, $state, function (RawDoc $d) use (&$docs): void {
            $docs[] = $d;
        });

        $this->assertCount(4, $docs);
        $this->assertNull($docs[0]->statusKey, 'sykmelding statusKey should be null');
        $this->assertNull($docs[1]->statusKey, 'soeknad statusKey should be null');
        $this->assertSame('AKTIV', $docs[2]->statusKey, 'forespoersel statusKey = status field');
        $this->assertSame('GODKJENT:2026-01-02T10:00:00', $docs[3]->statusKey, 'IM statusKey = status:innsendtTid');
    }

    // (d) fnr extracted from correct field per doctype
    public function testFnrExtractedFromCorrectFieldPerDoctype(): void
    {
        $sykmeldingItem = [
            'loepenr' => 1, 'sykmeldingId' => 'sm-1',
            'sykmeldt' => ['fnr' => '11111111111'], 'status' => 'SENDT',
        ];
        $soeknadItem = [
            'loepenr' => 1, 'soeknadId' => 'sk-1', 'fnr' => '22222222222', 'status' => 'SENDT',
        ];
        $forespoerselItem = [
            'loepenr' => 1, 'navReferanseId' => 'fr-1', 'fnr' => '33333333333', 'status' => 'AKTIV',
        ];
        $imItem = [
            'loepenr' => 1, 'id' => 'im-1', 'sykmeldtFnr' => '44444444444',
            'status' => 'GODKJENT', 'innsendtTid' => '2026-01-02T10:00:00',
        ];

        $responses = [
            new Response(200, ['Content-Type' => 'application/json'], json_encode([$sykmeldingItem])),
            new Response(200, ['Content-Type' => 'application/pdf'], '%PDF'),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([$soeknadItem])),
            new Response(200, ['Content-Type' => 'application/pdf'], '%PDF'),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([$forespoerselItem])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([$imItem])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
        ];

        $http = $this->makeHttp($responses);
        $state = $this->makeState();
        $source = new SykepengerSource($this->makeCfg(), $http, docTypes: self::ALL_DOCTYPES);

        $docs = [];
        $source->fetchNew(self::ORGNR, $state, function (RawDoc $d) use (&$docs): void {
            $docs[] = $d;
        });

        $this->assertSame('11111111111', $docs[0]->fnr, 'sykmelding fnr from sykmeldt.fnr');
        $this->assertSame('22222222222', $docs[1]->fnr, 'soeknad fnr from fnr');
        $this->assertSame('33333333333', $docs[2]->fnr, 'forespoersel fnr from fnr');
        $this->assertSame('44444444444', $docs[3]->fnr, 'IM fnr from sykmeldtFnr');
    }

    // (e) doctypes processed sykmelding-first (assert emission order)
    public function testEmissionOrderIsSykmeldingFirst(): void
    {
        $responses = [
            // sykmelding
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                ['loepenr' => 1, 'sykmeldingId' => 'sm-1', 'sykmeldt' => ['fnr' => '11111111111'], 'status' => 'SENDT'],
            ])),
            new Response(200, ['Content-Type' => 'application/pdf'], '%PDF'),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            // soeknad
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                ['loepenr' => 1, 'soeknadId' => 'sk-1', 'fnr' => '22222222222', 'status' => 'SENDT'],
            ])),
            new Response(200, ['Content-Type' => 'application/pdf'], '%PDF'),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            // forespoersel
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                ['loepenr' => 1, 'navReferanseId' => 'fr-1', 'fnr' => '33333333333', 'status' => 'AKTIV'],
            ])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            // inntektsmelding
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                ['loepenr' => 1, 'id' => 'im-1', 'sykmeldtFnr' => '44444444444', 'status' => 'GODKJENT', 'innsendtTid' => '2026-01-02T10:00:00'],
            ])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
        ];

        $http = $this->makeHttp($responses);
        $state = $this->makeState();
        $source = new SykepengerSource($this->makeCfg(), $http, docTypes: self::ALL_DOCTYPES);

        $types = [];
        $source->fetchNew(self::ORGNR, $state, function (RawDoc $d) use (&$types): void {
            $types[] = $d->docType;
        });

        $this->assertSame(
            ['sykmelding', 'sykepengesoeknad', 'forespoersel', 'inntektsmelding'],
            $types
        );
    }

    // (f) NAV treats fraLoepenr as strictly-greater-than, so with no overlap the first
    // request must send the stored cursor itself (sending cursor+1 skips loepenr cursor+1).
    public function testFraLoepenrIsCursorItselfNotCursorPlusOne(): void
    {
        $history = [];
        $responses = [
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                ['loepenr' => 6, 'sykmeldingId' => 'sm-6', 'sykmeldt' => ['fnr' => '01010100000'], 'status' => 'SENDT'],
            ])),
            new Response(200, ['Content-Type' => 'application/pdf'], '%PDF'),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            ...$this->emptyLists(3),
        ];

        $http = $this->makeHttp($responses, $history);
        $state = $this->makeState();
        $state->setCursor(self::ORGNR, 'sykepenger:sykmelding', 5);

        $source = new SykepengerSource($this->makeCfg(), $http, overlap: 0, docTypes: self::ALL_DOCTYPES);
        $source->fetchNew(self::ORGNR, $state, function (RawDoc $d): void {});

        $this->assertSame(5, $this->bodyOf($history[0])['fraLoepenr']);
        $this->assertSame(6, $state->cursor(self::ORGNR, 'sykepenger:sykmelding'));
    }

    // NAV assigns loepenr at insert, not commit, so rows can become visible out of order.
    // The first request of a run re-reads the last $overlap loepenr numbers.
    public function testFirstRequestRewindsByOverlap(): void
    {
        $history = [];
        $state = $this->makeState();
        $state->setCursor(self::ORGNR, 'sykepenger:sykmelding', 500);
        $state->setCursor(self::ORGNR, 'sykepenger:sykepengesoeknad', 30);

        $source = new SykepengerSource($this->makeCfg(), $this->makeHttp($this->emptyLists(4), $history), docTypes: self::ALL_DOCTYPES);
        $source->fetchNew(self::ORGNR, $state, function (RawDoc $d): void {});

        $this->assertSame(400, $this->bodyOf($history[0])['fraLoepenr'], 'default overlap is 100');
        $this->assertSame(0, $this->bodyOf($history[1])['fraLoepenr'], 'rewind is clamped at 0');
        $this->assertArrayNotHasKey('fraLoepenr', $this->bodyOf($history[2]), 'no cursor, no fraLoepenr');
    }

    public function testNextPageStartsFromLastLoepenrOfPreviousPage(): void
    {
        $history = [];
        $responses = [
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                ['loepenr' => 1, 'sykmeldingId' => 'sm-1', 'sykmeldt' => ['fnr' => '01010100000'], 'status' => 'SENDT'],
                ['loepenr' => 7, 'sykmeldingId' => 'sm-7', 'sykmeldt' => ['fnr' => '01010100000'], 'status' => 'SENDT'],
            ])),
            new Response(200, ['Content-Type' => 'application/pdf'], '%PDF'),
            new Response(200, ['Content-Type' => 'application/pdf'], '%PDF'),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            ...$this->emptyLists(3),
        ];

        $source = new SykepengerSource($this->makeCfg(), $this->makeHttp($responses, $history), docTypes: self::ALL_DOCTYPES);
        $source->fetchNew(self::ORGNR, $this->makeState(), function (RawDoc $d): void {});

        $this->assertSame('/v1/sykmeldinger', $history[3]['request']->getUri()->getPath());
        $this->assertSame(7, $this->bodyOf($history[3])['fraLoepenr']);
    }

    public function testCursorNeverMovesBackwardWhenOverlapReturnsOnlyOlderRows(): void
    {
        $responses = [
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                ['loepenr' => 450, 'sykmeldingId' => 'sm-450', 'sykmeldt' => ['fnr' => '01010100000'], 'status' => 'SENDT'],
            ])),
            new Response(200, ['Content-Type' => 'application/pdf'], '%PDF'),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            ...$this->emptyLists(3),
        ];
        $state = $this->makeState();
        $state->setCursor(self::ORGNR, 'sykepenger:sykmelding', 500);

        $source = new SykepengerSource($this->makeCfg(), $this->makeHttp($responses), docTypes: self::ALL_DOCTYPES);
        $source->fetchNew(self::ORGNR, $state, function (RawDoc $d): void {});

        $this->assertSame(500, $state->cursor(self::ORGNR, 'sykepenger:sykmelding'));
    }

    // The overlap re-reads documents we already archived; don't download their PDFs again.
    public function testDoesNotFetchPdfForAlreadyArchivedDocument(): void
    {
        $history = [];
        $responses = [
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                ['loepenr' => 450, 'sykmeldingId' => 'sm-450', 'sykmeldt' => ['fnr' => '01010100000'], 'status' => 'SENDT'],
            ])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            ...$this->emptyLists(3),
        ];
        $state = $this->makeState();
        $state->record('sykepenger', 'sykmelding', 'sm-450', null, '/archive/sm-450.json');

        $source = new SykepengerSource($this->makeCfg(), $this->makeHttp($responses, $history), docTypes: self::ALL_DOCTYPES);
        $docs = [];
        $source->fetchNew(self::ORGNR, $state, function (RawDoc $d) use (&$docs): void {
            $docs[] = $d;
        });

        $methods = array_map(fn($h) => $h['request']->getMethod(), $history);
        $this->assertNotContains('GET', $methods, 'no PDF download for an archived document');
        $this->assertCount(1, $docs);
        $this->assertNull($docs[0]->pdfBytes);
    }

    public function testNoProgressIsLoggedAsWarning(): void
    {
        $stuck = json_encode([['loepenr' => 5, 'sykmeldingId' => 'sm-5', 'sykmeldt' => ['fnr' => '05050500000']]]);
        $responses = [
            new Response(200, [], $stuck),
            new Response(200, [], '%PDF'),
            new Response(200, [], $stuck),
            new Response(200, [], '%PDF'),
            ...$this->emptyLists(3),
        ];
        $logger = new class implements Logger {
            public array $warnings = [];
            public function info(string $message): void {}
            public function warning(string $message): void { $this->warnings[] = $message; }
            public function error(string $message): void {}
        };

        $source = new SykepengerSource($this->makeCfg(), $this->makeHttp($responses), logger: $logger, docTypes: self::ALL_DOCTYPES);
        $source->fetchNew(self::ORGNR, $this->makeState(), function (RawDoc $d): void {});

        $this->assertCount(1, $logger->warnings);
        $this->assertStringContainsString('sykmelding', $logger->warnings[0]);
    }

    // A long first backfill that fails half-way resumes from the last completed page.
    public function testCursorIsSavedAfterEachPage(): void
    {
        $responses = [
            new Response(200, [], json_encode([['loepenr' => 7, 'sykmeldingId' => 'sm-7', 'sykmeldt' => ['fnr' => '01010100000']]])),
            new Response(200, [], '%PDF'),
            new Response(400, [], '{}'),
        ];
        $state = $this->makeState();

        try {
            (new SykepengerSource($this->makeCfg(), $this->makeHttp($responses), docTypes: self::ALL_DOCTYPES))
                ->fetchNew(self::ORGNR, $state, function (RawDoc $d): void {});
            $this->fail('expected exception');
        } catch (\RuntimeException $e) {
            // Failures are reported per document type, with the API error as the cause.
            $this->assertInstanceOf(\App\Api\ApiException::class, $e->getPrevious());
        }

        $this->assertSame(7, $state->cursor(self::ORGNR, 'sykepenger:sykmelding'));
    }

    /** @return list<Response> */
    private function emptyLists(int $n): array
    {
        return array_map(
            fn() => new Response(200, ['Content-Type' => 'application/json'], '[]'),
            range(1, $n),
        );
    }

    private function bodyOf(array $historyEntry): array
    {
        return json_decode((string) $historyEntry['request']->getBody(), true);
    }

    // Verify sourceId and ytelse are always "sykepenger"
    public function testSourceIdAndYtelseAreSykepenger(): void
    {
        $responses = [
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                ['loepenr' => 1, 'sykmeldingId' => 'sm-1', 'sykmeldt' => ['fnr' => '01010100000'], 'status' => 'SENDT'],
            ])),
            new Response(200, ['Content-Type' => 'application/pdf'], '%PDF'),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
        ];

        $http = $this->makeHttp($responses);
        $state = $this->makeState();
        $source = new SykepengerSource($this->makeCfg(), $http, docTypes: self::ALL_DOCTYPES);

        $doc = null;
        $source->fetchNew(self::ORGNR, $state, function (RawDoc $d) use (&$doc): void {
            $doc ??= $d;
        });

        $this->assertNotNull($doc);
        $this->assertSame('sykepenger', $doc->sourceId);
        $this->assertSame('sykepenger', $doc->ytelse);
    }

    public function testIdReturnsConfigId(): void
    {
        $http = $this->makeHttp([]);
        $source = new SykepengerSource($this->makeCfg(), $http, docTypes: self::ALL_DOCTYPES);
        $this->assertSame('sykepenger', $source->id());
    }

    // MIN-1: non-advancing page (same loepenrs returned twice) breaks the drain loop
    // A buggy server that keeps returning the same page would loop forever without the guard.
    // With the guard, fetchNew completes after detecting no progress and does NOT consume
    // a third response from the mock queue (which would throw "mock queue empty" / UnderflowException).
    public function testNoProgressGuardBreaksDrainLoopOnNonAdvancingPages(): void
    {
        $stuckPage = [
            ['loepenr' => 5, 'sykmeldingId' => 'sm-5', 'sykmeldt' => ['fnr' => '05050500000'], 'status' => 'SENDT'],
            ['loepenr' => 5, 'sykmeldingId' => 'sm-5b', 'sykmeldt' => ['fnr' => '05050500001'], 'status' => 'SENDT'],
        ];

        $responses = [
            // sykmelding page 1 — has items (loepenr max = 5)
            new Response(200, ['Content-Type' => 'application/json'], json_encode($stuckPage)),
            // sykmelding PDF for sm-5
            new Response(200, ['Content-Type' => 'application/pdf'], '%PDF-sm-5'),
            // sykmelding PDF for sm-5b
            new Response(200, ['Content-Type' => 'application/pdf'], '%PDF-sm-5b'),
            // sykmelding page 2 — same loepenrs again (server misbehaving, no progress)
            new Response(200, ['Content-Type' => 'application/json'], json_encode($stuckPage)),
            // PDFs for second (duplicate) page
            new Response(200, ['Content-Type' => 'application/pdf'], '%PDF-sm-5'),
            new Response(200, ['Content-Type' => 'application/pdf'], '%PDF-sm-5b'),
            // If the loop did NOT break here, it would consume a third list page and throw.
            // Remaining responses are for the other 3 doctypes (soeknad, forespoersel, IM).
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])), // soeknad
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])), // forespoersel
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])), // inntektsmelding
        ];

        $http = $this->makeHttp($responses);
        $state = $this->makeState();
        $source = new SykepengerSource($this->makeCfg(), $http, docTypes: self::ALL_DOCTYPES);

        $docs = [];
        // Must complete without throwing; with a buggy loop this would exhaust the mock queue
        $source->fetchNew(self::ORGNR, $state, function (RawDoc $d) use (&$docs): void {
            $docs[] = $d;
        });

        // 4 docs emitted: 2 from page 1 + 2 from the non-advancing page 2 before break
        $this->assertCount(4, $docs, 'both stuck pages emitted before guard breaks the loop');
        // Cursor saved at max loepenr seen (5)
        $this->assertSame(5, $state->cursor(self::ORGNR, 'sykepenger:sykmelding'));
    }

    /** @return array{0:list<RawDoc>,1:array,2:list<string>} */
    private function drainIm(string $typeInnsending, array $forespoersler, ?StateStore $state = null, bool $fail = false, array $imOverrides = []): array
    {
        $json = fn($b) => new Response(200, ['Content-Type' => 'application/json'], json_encode($b));
        $im = array_merge(['loepenr' => 9, 'id' => 'im-1', 'sykmeldtFnr' => '01010100000', 'status' => 'GODKJENT',
            'innsendtTid' => '2026-01-01T10:00:00', 'navReferanseId' => 'ref-1', 'typeInnsending' => $typeInnsending], $imOverrides);
        $responses = [$json([$im])];
        if ($forespoersler !== []) {
            $responses[] = $fail ? new Response(500, [], 'boom') : $json($forespoersler[0] === 'none' ? [] : $forespoersler);
        }
        $responses[] = $json([]);
        $history = [];
        $logger = new \App\Tests\Support\RecordingLogger();
        $state ??= $this->makeState();
        $source = new SykepengerSource($this->makeCfg(), $this->makeHttp($responses, $history), logger: $logger, docTypes: ['inntektsmelding']);
        $docs = [];
        try {
            $source->fetchNew(self::ORGNR, $state, function (RawDoc $d) use (&$docs): void { $docs[] = $d; });
        } catch (\Throwable $e) {
            $this->assertSame(null, $state->cursor(self::ORGNR, 'sykepenger:inntektsmelding'), 'cursor not advanced');
            throw $e;
        } finally {
            $this->history = $history;
        }
        return [$docs, $history, $logger->warnings];
    }

    private array $history = [];

    public function testForespurtInntektsmeldingGetsSykmeldingsperioderFromItsForespoersel(): void
    {
        [$docs, $history] = $this->drainIm('FORESPURT', [
            ['navReferanseId' => 'ref-2', 'sykmeldingsperioder' => [['fom' => '2026-02-01', 'tom' => '2026-02-05']]],
            ['navReferanseId' => 'ref-1', 'sykmeldingsperioder' => [['fom' => '2026-01-01', 'tom' => '2026-01-14']]],
        ]);
        $this->assertSame([['fom' => '2026-01-01', 'tom' => '2026-01-14']], $docs[0]->sykmeldingsperioder);
        $this->assertCount(3, $history);
        $this->assertSame(self::BASE_URL . '/v1/forespoersler', (string) $history[1]['request']->getUri());
        $this->assertSame(['orgnr' => self::ORGNR, 'navReferanseId' => 'ref-1'], $this->bodyOf($history[1]));
    }

    public function testSelvbestemtInntektsmeldingIsNotLookedUp(): void
    {
        [$docs, $history] = $this->drainIm('ARBEIDSGIVER_INITIERT', []);
        $this->assertNull($docs[0]->sykmeldingsperioder);
        $this->assertCount(2, $history);
    }

    public function testAlreadyArchivedInntektsmeldingIsNotLookedUp(): void
    {
        $state = $this->makeState();
        $state->record('sykepenger', 'inntektsmelding', 'im-1', 'GODKJENT:2026-01-01T10:00:00', '/archive/im-1.json');
        [$docs, $history] = $this->drainIm('FORESPURT', [], $state);
        $this->assertNull($docs[0]->sykmeldingsperioder);
        $this->assertCount(2, $history);
    }

    public function testMissingForespoerselGivesEmptyListAndWarning(): void
    {
        [$docs, , $warnings] = $this->drainIm('FORESPURT_EKSTERN', ['none']);
        $this->assertSame([], $docs[0]->sykmeldingsperioder);
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('im-1', $warnings[0]);
        $this->assertStringContainsString('no forespørsel found', $warnings[0]);
        $this->assertStringNotContainsString('01010100000', $warnings[0]);
    }

    public function testForespoerselFailurePropagates(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->drainIm('FORESPURT', [['navReferanseId' => 'x']], null, true);
    }

    /** @return iterable<string, array{mixed}> */
    public static function badNavReferanseIds(): iterable
    {
        yield 'null' => [null];
        yield 'empty' => [''];
        yield 'number' => [42];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badNavReferanseIds')]
    public function testForespurtWithoutNavReferanseIdIsNotLookedUp(mixed $ref): void
    {
        [$docs, $history, $warnings] = $this->drainIm('FORESPURT', [], null, false, ['navReferanseId' => $ref]);
        $this->assertCount(2, $history, 'NAV not asked for a forespørsel');
        $this->assertSame([], $docs[0]->sykmeldingsperioder);
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('im-1', $warnings[0]);
        $this->assertStringContainsString('navReferanseId missing', $warnings[0]);
        $this->assertStringNotContainsString('01010100000', $warnings[0]);
    }
}
