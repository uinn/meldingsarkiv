<?php

declare(strict_types=1);

namespace App\Tests\Source;

use App\Api\JsonHttp;
use App\Log\Logger;
use App\Source\ImHentSource;
use App\Source\RawDoc;
use App\Source\ReceivedFrom;
use App\Storage\StateStore;
use App\YtelseSource;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class ImHentSourceTest extends TestCase
{
    private const ORGNR    = '910000002';
    private const BASE_URL = 'https://fp.test';
    private const NOW_EPOCH = 1782000000;
    private const DAY       = 86400;
    private const IM_PATH   = '/v1/inntektsmelding/hent/inntektsmeldinger';
    private const FR_PATH   = '/v1/forespoersel/forespoersler';
    /** The machinery is tested on both document types; HR's default selection has its own test. */
    private const ALL_DOCTYPES = ['forespoersel', 'inntektsmelding'];

    private function makeState(): StateStore
    {
        $pdo   = new \PDO('sqlite::memory:');
        $store = new StateStore($pdo);
        $store->init();
        return $store;
    }

    private function makeCfg(): YtelseSource
    {
        return new YtelseSource(
            id: 'foreldrepenger',
            baseUrl: self::BASE_URL,
            altinnResource: 'urn:altinn:resource:nav_fp_im',
            kind: 'im-hent',
            ytelseTypes: ['FORELDREPENGER', 'SVANGERSKAPSPENGER'],
            enabled: true,
        );
    }

    private function makeHttp(array $responses, array &$history = []): JsonHttp
    {
        $mock  = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);
        return new JsonHttp($client, 'test-api-key', 1, fn(int $a) => null);
    }

    private function makeSource(array $responses, array &$history = [], int $overlap = 100, ?Logger $logger = null, ?ReceivedFrom $receivedFrom = null): ImHentSource
    {
        return new ImHentSource(
            $this->makeCfg(),
            $this->makeHttp($responses, $history),
            fn() => self::NOW_EPOCH,
            overlap: $overlap,
            logger: $logger, docTypes: self::ALL_DOCTYPES, receivedFrom: $receivedFrom);
    }

    private function spyLogger(): Logger
    {
        return new class implements Logger {
            public array $warnings = [];
            public function info(string $message): void {}
            public function warning(string $message): void { $this->warnings[] = $message; }
            public function error(string $message): void {}
        };
    }

    // Request order per run: for each ytelseType, forespoersler then inntektsmeldinger;
    // then refresh of open items. A first run sends no fraLoepenr and no date window.
    public function testFirstRunPostsPerYtelseTypeWithoutCursorOrDateWindow(): void
    {
        $history = [];
        $this->makeSource($this->emptyResponses(4), $history)
            ->fetchNew(self::ORGNR, $this->makeState(), fn(RawDoc $d) => null);

        $this->assertCount(4, $history);
        $this->assertSame([self::FR_PATH, self::IM_PATH, self::FR_PATH, self::IM_PATH], $this->paths($history));
        $bodies = array_map(fn($h) => $this->bodyOf($h), $history);
        $this->assertSame(['orgnr' => self::ORGNR, 'ytelseType' => 'FORELDREPENGER'], $bodies[0]);
        $this->assertSame(['orgnr' => self::ORGNR, 'ytelseType' => 'FORELDREPENGER'], $bodies[1]);
        $this->assertSame(['orgnr' => self::ORGNR, 'ytelseType' => 'SVANGERSKAPSPENGER'], $bodies[2]);
        $this->assertSame(['orgnr' => self::ORGNR, 'ytelseType' => 'SVANGERSKAPSPENGER'], $bodies[3]);
    }

    // NAV treats fraLoepenr as strictly-greater-than; the cursor is per (docType, ytelseType).
    public function testFraLoepenrIsCursorMinusOverlapPerDocTypeAndYtelseType(): void
    {
        $history = [];
        $state = $this->makeState();
        $state->setCursor(self::ORGNR, 'foreldrepenger:forespoersel:FORELDREPENGER', 500);
        $state->setCursor(self::ORGNR, 'foreldrepenger:inntektsmelding:FORELDREPENGER', 40);
        $state->setCursor(self::ORGNR, 'foreldrepenger:inntektsmelding:SVANGERSKAPSPENGER', 7);

        $this->makeSource($this->emptyResponses(4), $history, overlap: 100)
            ->fetchNew(self::ORGNR, $state, fn(RawDoc $d) => null);

        $this->assertSame(400, $this->bodyOf($history[0])['fraLoepenr']);
        $this->assertSame(0, $this->bodyOf($history[1])['fraLoepenr'], 'rewind clamped at 0');
        $this->assertArrayNotHasKey('fraLoepenr', $this->bodyOf($history[2]));
        $this->assertSame(0, $this->bodyOf($history[3])['fraLoepenr']);
    }

    public function testWithoutOverlapFraLoepenrIsTheCursorItself(): void
    {
        $history = [];
        $state = $this->makeState();
        $state->setCursor(self::ORGNR, 'foreldrepenger:forespoersel:FORELDREPENGER', 500);

        $this->makeSource($this->emptyResponses(4), $history, overlap: 0)
            ->fetchNew(self::ORGNR, $state, fn(RawDoc $d) => null);

        $this->assertSame(500, $this->bodyOf($history[0])['fraLoepenr']);
    }

    public function testCursorAdvancesToMaxLoepenrAndNeverMovesBackward(): void
    {
        $state = $this->makeState();
        $state->setCursor(self::ORGNR, 'foreldrepenger:forespoersel:FORELDREPENGER', 500);
        $responses = [
            $this->json([$this->fr('fr-450', 450)]),                       // FP forespoersler: only an old row
            $this->json([$this->im('im-3', 3, 'GODKJENT'), $this->im('im-9', 9, 'GODKJENT')]),
            $this->json([]),
            $this->json([]),
        ];

        $this->makeSource($responses)->fetchNew(self::ORGNR, $state, fn(RawDoc $d) => null);

        $this->assertSame(500, $state->cursor(self::ORGNR, 'foreldrepenger:forespoersel:FORELDREPENGER'));
        $this->assertSame(9, $state->cursor(self::ORGNR, 'foreldrepenger:inntektsmelding:FORELDREPENGER'));
        $this->assertNull($state->cursor(self::ORGNR, 'foreldrepenger:inntektsmelding:SVANGERSKAPSPENGER'));
    }

    // NAV caps lists at 1000. A full page sorted ascending is paged on from its last loepenr.
    public function testFullAscendingPageIsPagedFromLastLoepenr(): void
    {
        $history = [];
        $fullPage = array_map(fn(int $n) => $this->im("im-{$n}", $n, 'GODKJENT'), range(1, 1000));
        $responses = [
            $this->json([]),
            $this->json($fullPage),
            $this->json([$this->im('im-1001', 1001, 'GODKJENT')]),
            $this->json([]),
            $this->json([]),
        ];
        $state = $this->makeState();
        $docs = [];

        $this->makeSource($responses, $history)->fetchNew(self::ORGNR, $state, function (RawDoc $d) use (&$docs) {
            $docs[] = $d;
        });

        $this->assertSame(self::IM_PATH, $history[2]['request']->getUri()->getPath());
        $this->assertSame(1000, $this->bodyOf($history[2])['fraLoepenr']);
        $this->assertCount(1001, $docs);
        $this->assertSame(1001, $state->cursor(self::ORGNR, 'foreldrepenger:inntektsmelding:FORELDREPENGER'));
    }

    // k9 returns its IM list newest-first and cut at 1000 with no signal. Paging past such a page
    // would lose the older rows for good, so fail loudly and leave the cursor where it was.
    public function testFullPageNotSortedAscendingThrowsWithoutAdvancingCursor(): void
    {
        $descending = array_map(fn(int $n) => $this->im("im-{$n}", $n, 'GODKJENT'), range(1500, 501));
        $responses = [$this->json([]), $this->json($descending)];
        $state = $this->makeState();
        $state->setCursor(self::ORGNR, 'foreldrepenger:inntektsmelding:FORELDREPENGER', 100);
        $emitted = 0;

        try {
            $this->makeSource($responses, overlap: 0)->fetchNew(self::ORGNR, $state, function () use (&$emitted) {
                $emitted++;
            });
            $this->fail('expected exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('1000', $e->getMessage());
        }

        $this->assertSame(1000, $emitted, 'rows on the page are still archived');
        $this->assertSame(100, $state->cursor(self::ORGNR, 'foreldrepenger:inntektsmelding:FORELDREPENGER'));
    }

    public function testEmittedRawDocFields(): void
    {
        $forespoersel = $this->fr('fr-uuid-1', 1) + ['ytelseType' => 'FORELDREPENGER', 'startdato' => '2026-05-01'];
        $im = ['loepenr' => 2, 'inntektsmeldingId' => 'im-uuid-1', 'ytelse' => 'SVANGERSKAPSPENGER',
               'soekerFnr' => '02020200002', 'status' => 'GODKJENT'];
        $responses = [$this->json([$forespoersel]), $this->json([]), $this->json([]), $this->json([$im])];
        $docs = [];

        $this->makeSource($responses)->fetchNew(self::ORGNR, $this->makeState(), function (RawDoc $d) use (&$docs) {
            $docs[] = $d;
        });

        $this->assertCount(2, $docs);
        [$fr, $imDoc] = $docs;
        $this->assertSame('foreldrepenger', $fr->sourceId);
        $this->assertSame('forespoersel', $fr->docType);
        $this->assertSame('FORELDREPENGER', $fr->ytelse);
        $this->assertSame('fr-uuid-1', $fr->id);
        $this->assertSame('01010100001', $fr->fnr);
        $this->assertNull($fr->pdfBytes);
        $this->assertSame('AKTIV:2026-05-01', $fr->statusKey, 'NAV changes startdato in place, so it is part of the key');

        $this->assertSame('inntektsmelding', $imDoc->docType);
        $this->assertSame('SVANGERSKAPSPENGER', $imDoc->ytelse);
        $this->assertSame('im-uuid-1', $imDoc->id);
        $this->assertSame('02020200002', $imDoc->fnr);
        $this->assertNull($imDoc->pdfBytes);
        $this->assertSame('GODKJENT', $imDoc->statusKey, 'fp/k9 IM status is exposed since TFP-6982');
    }

    // --- open items: status changes in place, so open documents are re-fetched by id ---

    public function testOpenDocumentsAreTrackedAndFinalOnesAreNot(): void
    {
        $responses = [
            $this->json([$this->fr('fr-open', 1, 'AKTIV'), $this->fr('fr-done', 2, 'BESVART')]),
            $this->json([$this->im('im-open', 3, 'MOTTATT'), $this->im('im-done', 4, 'AVVIST')]),
            $this->json([]),
            $this->json([]),
        ];
        $state = $this->makeState();

        $this->makeSource($responses)->fetchNew(self::ORGNR, $state, fn(RawDoc $d) => null);

        $open = $state->openItems(self::ORGNR, 'foreldrepenger');
        $this->assertSame(
            [['forespoersel', 'fr-open'], ['inntektsmelding', 'im-open']],
            array_map(fn($o) => [$o['doctype'], $o['id']], $open),
        );
        $this->assertSame(self::NOW_EPOCH, $open[0]['first_seen']);
        $this->assertSame('FORELDREPENGER', $open[0]['ytelse_type']);
    }

    public function testOpenItemFromEarlierRunIsRefetchedByIdAndClearedWhenFinal(): void
    {
        $history = [];
        $state = $this->makeState();
        $state->markOpen(self::ORGNR, 'foreldrepenger', 'inntektsmelding', 'im-1', 'SVANGERSKAPSPENGER', self::NOW_EPOCH - self::DAY);
        $state->markOpen(self::ORGNR, 'foreldrepenger', 'forespoersel', 'fr-1', 'FORELDREPENGER', self::NOW_EPOCH - self::DAY);
        $responses = [
            ...$this->emptyResponses(4),
            // refresh order: first_seen, then doctype
            $this->json(['forespoerselId' => 'fr-1', 'loepenr' => 6, 'soekerFnr' => '01010100001', 'status' => 'BESVART', 'startdato' => '2026-05-01']),
            $this->json(['inntektsmeldingId' => 'im-1', 'loepenr' => 5, 'soekerFnr' => '01010100001', 'status' => 'GODKJENT']),
        ];
        $docs = [];

        $this->makeSource($responses, $history)->fetchNew(self::ORGNR, $state, function (RawDoc $d) use (&$docs) {
            $docs[] = $d;
        });

        $this->assertSame('GET', $history[4]['request']->getMethod());
        $this->assertSame('/v1/forespoersel/fr-1', $history[4]['request']->getUri()->getPath());
        $this->assertSame('/v1/inntektsmelding/hent/im-1', $history[5]['request']->getUri()->getPath());
        $this->assertSame(['BESVART:2026-05-01', 'GODKJENT'], array_map(fn(RawDoc $d) => $d->statusKey, $docs));
        $this->assertSame('SVANGERSKAPSPENGER', $docs[1]->ytelse, 'ytelse falls back to stored ytelseType');
        $this->assertSame([], $state->openItems(self::ORGNR, 'foreldrepenger'));
    }

    // Names are looked up 100 at a time (name API): each list page's IDs go to onPage before
    // any of its documents reach onDoc. Empty pages are not announced.
    public function testPageIdsReachOnPageBeforeTheirDocuments(): void
    {
        $responses = [
            $this->json([]),
            $this->json([
                ['inntektsmeldingId' => 'im-1', 'loepenr' => 1, 'soekerFnr' => '01010100001', 'status' => 'GODKJENT'],
                ['inntektsmeldingId' => 'im-2', 'loepenr' => 2, 'soekerFnr' => '02020200002', 'status' => 'GODKJENT'],
            ]),
            ...$this->emptyResponses(2),
        ];
        $events = [];

        $this->makeSource($responses)->fetchNew(
            self::ORGNR,
            $this->makeState(),
            function (RawDoc $d) use (&$events) { $events[] = "doc {$d->id}"; },
            function (array $fnrs) use (&$events) { $events[] = 'page ' . implode(',', $fnrs); },
        );

        $this->assertSame(['page 01010100001,02020200002', 'doc im-1', 'doc im-2'], $events);
    }

    // ARCHIVE_FROM: documents NAV received (IM) or created (forespørsel) before the date are not
    // announced, emitted or tracked as open; the cursor still moves past them.
    public function testDocumentsReceivedBeforeArchiveFromAreSkipped(): void
    {
        $responses = [
            $this->json([$this->fr('fr-old', 1) + ['opprettetTid' => '2025-10-01T08:00:00']]),
            $this->json([
                $this->im('im-old', 1, 'MOTTATT') + ['innsendtTid' => '2025-12-31T15:00:00'],
                ['inntektsmeldingId' => 'im-new', 'loepenr' => 2, 'soekerFnr' => '02020200002', 'status' => 'MOTTATT',
                    'innsendtTid' => '2026-01-05T09:00:00'],
            ]),
            ...$this->emptyResponses(2),
        ];
        $state = $this->makeState();
        $events = [];
        $logger = new class implements Logger {
            public array $infos = [];
            public function info(string $message): void { $this->infos[] = $message; }
            public function warning(string $message): void {}
            public function error(string $message): void {}
        };

        $this->makeSource($responses, logger: $logger, receivedFrom: new ReceivedFrom('2026-01-01'))->fetchNew(
            self::ORGNR,
            $state,
            function (RawDoc $d) use (&$events) { $events[] = "doc {$d->id}"; },
            function (array $fnrs) use (&$events) { $events[] = 'page ' . implode(',', $fnrs); },
        );

        $this->assertSame(['page 02020200002', 'doc im-new'], $events);
        $this->assertSame(['im-new'], array_column($state->openItems(self::ORGNR, 'foreldrepenger'), 'id'));
        $this->assertSame(1, $state->cursor(self::ORGNR, 'foreldrepenger:forespoersel:FORELDREPENGER'));
        $this->assertSame(2, $state->cursor(self::ORGNR, 'foreldrepenger:inntektsmelding:FORELDREPENGER'));
        $this->assertSame([
            'foreldrepenger forespoersel FORELDREPENGER org 910000002: 1 received before 2026-01-01 skipped (ARCHIVE_FROM)',
            'foreldrepenger inntektsmelding FORELDREPENGER org 910000002: 1 received before 2026-01-01 skipped (ARCHIVE_FROM)',
        ], $logger->infos);
    }

    // The overlap re-reads rows at or below the cursor every run. One received before ARCHIVE_FROM was
    // skipped (and logged) by the run that first saw it; logging it again would mail cron every night.
    public function testSkippedDocumentReReadByTheOverlapIsNotLoggedAgain(): void
    {
        $state = $this->makeState();
        $state->setCursor(self::ORGNR, 'foreldrepenger:inntektsmelding:FORELDREPENGER', 5);
        $responses = [
            $this->json([]),
            $this->json([
                $this->im('im-old', 3, 'MOTTATT') + ['innsendtTid' => '2025-12-31T15:00:00'],
                $this->im('im-old-new', 6, 'MOTTATT') + ['innsendtTid' => '2025-12-30T15:00:00'],
            ]),
            ...$this->emptyResponses(2),
        ];
        $logger = new class implements Logger {
            public array $infos = [];
            public function info(string $message): void { $this->infos[] = $message; }
            public function warning(string $message): void {}
            public function error(string $message): void {}
        };
        $events = [];

        $this->makeSource($responses, logger: $logger, receivedFrom: new ReceivedFrom('2026-01-01'))->fetchNew(
            self::ORGNR,
            $state,
            function (RawDoc $d) use (&$events) { $events[] = "doc {$d->id}"; },
        );

        $this->assertSame([], $events);
        $this->assertSame(6, $state->cursor(self::ORGNR, 'foreldrepenger:inntektsmelding:FORELDREPENGER'));
        $this->assertSame(
            ['foreldrepenger inntektsmelding FORELDREPENGER org 910000002: 1 received before 2026-01-01 skipped (ARCHIVE_FROM)'],
            $logger->infos,
            'only im-old-new (loepenr 6, above the cursor) is news; im-old (3) was logged by an earlier run',
        );
    }

    public function testSkippedDocumentsOnlyInTheOverlapLogNothing(): void
    {
        $state = $this->makeState();
        $state->setCursor(self::ORGNR, 'foreldrepenger:inntektsmelding:FORELDREPENGER', 5);
        $responses = [
            $this->json([]),
            $this->json([$this->im('im-old', 5, 'MOTTATT') + ['innsendtTid' => '2025-12-31T15:00:00']]),
            ...$this->emptyResponses(2),
        ];
        $logger = new class implements Logger {
            public array $infos = [];
            public function info(string $message): void { $this->infos[] = $message; }
            public function warning(string $message): void {}
            public function error(string $message): void {}
        };

        $this->makeSource($responses, logger: $logger, receivedFrom: new ReceivedFrom('2026-01-01'))
            ->fetchNew(self::ORGNR, $state, fn(RawDoc $d) => null);

        $this->assertSame([], $logger->infos);
    }

    public function testOnPageGetsOnlyIdsOfDocumentsNotYetArchived(): void
    {
        $state = $this->makeState();
        $state->record('foreldrepenger', 'inntektsmelding', 'im-1', 'GODKJENT', '/x.json');
        $responses = [
            $this->json([]),
            $this->json([
                ['inntektsmeldingId' => 'im-1', 'loepenr' => 1, 'soekerFnr' => '01010100001', 'status' => 'GODKJENT'],
                ['inntektsmeldingId' => 'im-2', 'loepenr' => 2, 'soekerFnr' => '02020200002', 'status' => 'GODKJENT'],
            ]),
            $this->json([]),
            $this->json([['inntektsmeldingId' => 'im-1', 'loepenr' => 3, 'soekerFnr' => '01010100001', 'status' => 'GODKJENT']]),
        ];
        $pages = [];

        $this->makeSource($responses)->fetchNew(
            self::ORGNR, $state, fn(RawDoc $d) => null,
            function (array $fnrs) use (&$pages) { $pages[] = $fnrs; },
        );

        $this->assertSame([['02020200002']], $pages, 'archived im-1 is not announced; an all-archived page is not announced');
    }

    // HR archives inntektsmeldinger only: by default no forespørsler are fetched.
    public function testByDefaultOnlyInntektsmeldingerAreFetched(): void
    {
        $history = [];
        $source = new ImHentSource($this->makeCfg(), $this->makeHttp($this->emptyResponses(2), $history), fn() => self::NOW_EPOCH);
        $source->fetchNew(self::ORGNR, $this->makeState(), fn(RawDoc $d) => null);

        $this->assertSame([self::IM_PATH, self::IM_PATH], array_map(fn($h) => $h['request']->getUri()->getPath(), $history));
    }

    // Forespørsler left open by earlier runs (before HR dropped them) are closed, not re-fetched.
    public function testOpenItemsOfADocTypeNoLongerFetchedAreClosedWithoutACall(): void
    {
        $history = [];
        $state = $this->makeState();
        $state->markOpen(self::ORGNR, 'foreldrepenger', 'forespoersel', 'fr-old', 'FORELDREPENGER', self::NOW_EPOCH - self::DAY);
        $source = new ImHentSource($this->makeCfg(), $this->makeHttp($this->emptyResponses(2), $history), fn() => self::NOW_EPOCH);

        $source->fetchNew(self::ORGNR, $state, fn(RawDoc $d) => null);

        $this->assertCount(2, $history, 'only the two IM list calls');
        $this->assertSame([], $state->openItems(self::ORGNR, 'foreldrepenger'));
    }

    // An open item NAV received before ARCHIVE_FROM (the date was moved later) is closed, not archived.
    public function testRefetchedOpenItemReceivedBeforeArchiveFromIsClosedNotEmitted(): void
    {
        $state = $this->makeState();
        $state->markOpen(self::ORGNR, 'foreldrepenger', 'inntektsmelding', 'im-1', 'FORELDREPENGER', self::NOW_EPOCH - self::DAY);
        $responses = [
            ...$this->emptyResponses(4),
            $this->json($this->im('im-1', 5, 'GODKJENT') + ['innsendtTid' => '2026-05-31T12:00:00']),
        ];
        $docs = [];

        $this->makeSource($responses, receivedFrom: new ReceivedFrom('2026-06-01'))
            ->fetchNew(self::ORGNR, $state, function (RawDoc $d) use (&$docs) { $docs[] = $d->id; });

        $this->assertSame([], $docs);
        $this->assertSame([], $state->openItems(self::ORGNR, 'foreldrepenger'));
    }

    public function testRefetchedItemStillOpenStaysOpen(): void
    {
        $state = $this->makeState();
        $state->markOpen(self::ORGNR, 'foreldrepenger', 'inntektsmelding', 'im-1', 'FORELDREPENGER', self::NOW_EPOCH - self::DAY);
        $responses = [
            ...$this->emptyResponses(4),
            $this->json(['inntektsmeldingId' => 'im-1', 'loepenr' => 5, 'status' => 'MOTTATT']),
        ];

        $this->makeSource($responses)->fetchNew(self::ORGNR, $state, fn(RawDoc $d) => null);

        $open = $state->openItems(self::ORGNR, 'foreldrepenger');
        $this->assertCount(1, $open);
        $this->assertSame(self::NOW_EPOCH - self::DAY, $open[0]['first_seen']);
    }

    public function testRefetchReturning404DropsTheOpenItem(): void
    {
        $state = $this->makeState();
        $state->markOpen(self::ORGNR, 'foreldrepenger', 'inntektsmelding', 'im-gone', 'FORELDREPENGER', self::NOW_EPOCH - self::DAY);
        $responses = [
            ...$this->emptyResponses(4),
            new Response(404, ['Content-Type' => 'application/json'], '{"error":"not found"}'),
        ];
        $docs = [];

        $this->makeSource($responses)->fetchNew(self::ORGNR, $state, function (RawDoc $d) use (&$docs) {
            $docs[] = $d;
        });

        $this->assertSame([], $docs);
        $this->assertSame([], $state->openItems(self::ORGNR, 'foreldrepenger'));
    }

    public function testOpenItemOlderThanRefreshWindowIsDroppedWithoutRequest(): void
    {
        $history = [];
        $state = $this->makeState();
        $state->markOpen(self::ORGNR, 'foreldrepenger', 'inntektsmelding', 'im-old', 'FORELDREPENGER', self::NOW_EPOCH - 91 * self::DAY);

        $this->makeSource($this->emptyResponses(4), $history)->fetchNew(self::ORGNR, $state, fn(RawDoc $d) => null);

        $this->assertCount(4, $history);
        $this->assertSame([], $state->openItems(self::ORGNR, 'foreldrepenger'));
    }

    public function testItemSeenInThisRunIsNotRefetchedAgain(): void
    {
        $history = [];
        $state = $this->makeState();
        $state->markOpen(self::ORGNR, 'foreldrepenger', 'inntektsmelding', 'im-1', 'FORELDREPENGER', self::NOW_EPOCH - self::DAY);
        $responses = [
            $this->json([]),
            $this->json([$this->im('im-1', 3, 'MOTTATT')]),
            $this->json([]),
            $this->json([]),
        ];

        $this->makeSource($responses, $history)->fetchNew(self::ORGNR, $state, fn(RawDoc $d) => null);

        $this->assertCount(4, $history);
    }

    // id() returns cfg->id
    // A failing drain (e.g. a truncated k9 page) must not stop the other ytelseTypes or the
    // refresh; the source still fails at the end so the run is reported as failed.
    public function testFailingDrainDoesNotStopOtherDrainsOrRefresh(): void
    {
        $history = [];
        $state = $this->makeState();
        $state->markOpen(self::ORGNR, 'foreldrepenger', 'inntektsmelding', 'im-open', 'FORELDREPENGER', self::NOW_EPOCH - self::DAY);
        $responses = [
            $this->json([]),                                                    // FP forespoersler
            new Response(400, ['Content-Type' => 'application/json'], '{}'),   // FP inntektsmeldinger fails
            $this->json([$this->fr('fr-1', 11)]),                               // SVP forespoersler
            $this->json([]),                                                    // SVP inntektsmeldinger
            $this->json(['inntektsmeldingId' => 'im-open', 'loepenr' => 3, 'status' => 'GODKJENT']),
        ];

        try {
            $this->makeSource($responses, $history)->fetchNew(self::ORGNR, $state, fn(RawDoc $d) => null);
            $this->fail('expected exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('inntektsmelding FORELDREPENGER', $e->getMessage());
        }

        $this->assertCount(5, $history, 'later drains and the refresh still ran');
        $this->assertSame(11, $state->cursor(self::ORGNR, 'foreldrepenger:forespoersel:SVANGERSKAPSPENGER'));
        $this->assertSame(['fr-1'], array_column($state->openItems(self::ORGNR, 'foreldrepenger'), 'id'), 'im-open refreshed to GODKJENT');
    }

    public function testTruncationErrorReportsCursorSavedEarlierInTheRun(): void
    {
        $ascending  = array_map(fn(int $n) => $this->im("im-{$n}", $n, 'GODKJENT'), range(1, 1000));
        $descending = array_map(fn(int $n) => $this->im("im-{$n}", $n, 'GODKJENT'), range(3000, 2001));
        $responses  = [$this->json([]), $this->json($ascending), $this->json($descending), ...$this->emptyResponses(2)];

        try {
            $this->makeSource($responses)->fetchNew(self::ORGNR, $this->makeState(), fn(RawDoc $d) => null);
            $this->fail('expected exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('cursor at 1000', $e->getMessage());
            $this->assertInstanceOf(\RuntimeException::class, $e->getPrevious(), 'first failure is chained');
        }
    }

    // A full page that does not get past fraLoepenr may hide more rows: fail, don't skip.
    public function testFullPageWithoutProgressThrows(): void
    {
        $fullPage = $this->json(array_map(fn(int $n) => $this->im("im-{$n}", $n, 'GODKJENT'), range(1, 1000)));
        $responses = [$this->json([]), $fullPage, $fullPage, ...$this->emptyResponses(2)];
        $state = $this->makeState();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('did not advance');
        $this->makeSource($responses)->fetchNew(self::ORGNR, $state, fn(RawDoc $d) => null);
    }

    // A long first backfill that fails half-way resumes from the last completed page.
    public function testCursorIsSavedAfterEachPage(): void
    {
        $fullPage = array_map(fn(int $n) => $this->im("im-{$n}", $n, 'GODKJENT'), range(1, 1000));
        $responses = [
            $this->json([]),
            $this->json($fullPage),
            new Response(400, ['Content-Type' => 'application/json'], '{}'),
            ...$this->emptyResponses(2),
        ];
        $state = $this->makeState();

        try {
            $this->makeSource($responses)->fetchNew(self::ORGNR, $state, fn(RawDoc $d) => null);
        } catch (\RuntimeException) {
        }

        $this->assertSame(1000, $state->cursor(self::ORGNR, 'foreldrepenger:inntektsmelding:FORELDREPENGER'));
    }

    public function testArchiveFailureLeavesCursorAndOpenItemsUntouched(): void
    {
        $responses = [$this->json([$this->fr('fr-1', 5)]), ...$this->emptyResponses(3)];
        $state = $this->makeState();

        try {
            $this->makeSource($responses)->fetchNew(self::ORGNR, $state, function (RawDoc $d): void {
                throw new \RuntimeException('SMB write failed');
            });
        } catch (\RuntimeException) {
        }

        $this->assertNull($state->cursor(self::ORGNR, 'foreldrepenger:forespoersel:FORELDREPENGER'));
        $this->assertSame([], $state->openItems(self::ORGNR, 'foreldrepenger'));
    }

    public function testDroppingAnOpenItemIsLogged(): void
    {
        $state = $this->makeState();
        $state->markOpen(self::ORGNR, 'foreldrepenger', 'inntektsmelding', 'im-old', 'FORELDREPENGER', self::NOW_EPOCH - 91 * self::DAY);
        $state->markOpen(self::ORGNR, 'foreldrepenger', 'forespoersel', 'fr-gone', 'FORELDREPENGER', self::NOW_EPOCH - self::DAY);
        $responses = [...$this->emptyResponses(4), new Response(404, [], '{}')];
        $logger = $this->spyLogger();

        $this->makeSource($responses, logger: $logger)->fetchNew(self::ORGNR, $state, fn(RawDoc $d) => null);

        $this->assertCount(2, $logger->warnings);
        $this->assertStringContainsString('im-old', implode("\n", $logger->warnings));
        $this->assertStringContainsString('fr-gone', implode("\n", $logger->warnings));
    }

    public function testItemWithoutLoepenrIsRejected(): void
    {
        $responses = [$this->json([['forespoerselId' => 'fr-1', 'status' => 'AKTIV']])];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('loepenr');
        $this->makeSource($responses)->fetchNew(self::ORGNR, $this->makeState(), fn(RawDoc $d) => null);
    }

    public function testIdReturnsCfgId(): void
    {
        $source = $this->makeSource([]);
        $this->assertSame('foreldrepenger', $source->id());
    }

    // ytelse falls back to ytelseType arg when item lacks the field
    public function testYtelesFallbackToArgWhenFieldMissing(): void
    {
        $forespoerselNoYtelse = [
            'loepenr'        => 1,
            'forespoerselId' => 'fp-uuid-2',
            // no ytelseType in item
            'soekerFnr'      => '03030300003',
            'status'         => 'NY',
        ];
        $imNoYtelse = [
            'loepenr'           => 2,
            'inntektsmeldingId' => 'im-uuid-2',
            // no ytelse in item
            'soekerFnr'         => '04040400004',
        ];

        $responses = [
            new Response(200, ['Content-Type' => 'application/json'], json_encode([$forespoerselNoYtelse])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([$imNoYtelse])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
        ];

        $source = $this->makeSource($responses);
        $state  = $this->makeState();

        $docs = [];
        $source->fetchNew(self::ORGNR, $state, function (RawDoc $d) use (&$docs): void {
            $docs[] = $d;
        });

        $this->assertSame('FORELDREPENGER', $docs[0]->ytelse, 'forespoersel ytelse falls back to ytelseType arg');
        $this->assertSame('FORELDREPENGER', $docs[1]->ytelse, 'IM ytelse falls back to ytelseType arg');
    }

    // soekerFnr missing → empty string fnr
    public function testFnrFallsBackToEmptyStringWhenMissing(): void
    {
        $item = [
            'loepenr'        => 1,
            'forespoerselId' => 'fp-uuid-3',
            'ytelseType'     => 'FORELDREPENGER',
            // no soekerFnr
            'status'         => 'NY',
        ];

        $responses = [
            new Response(200, ['Content-Type' => 'application/json'], json_encode([$item])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
        ];

        $source = $this->makeSource($responses);
        $state  = $this->makeState();

        $docs = [];
        $source->fetchNew(self::ORGNR, $state, function (RawDoc $d) use (&$docs): void {
            $docs[] = $d;
        });

        $this->assertSame('', $docs[0]->fnr);
    }

    // IMP-1: ytelse as array with 'kode' key → normalized to string 'FORELDREPENGER'
    public function testYtelseArrayWithKodeKeyNormalizedToString(): void
    {
        $imItemWithArrayYtelse = [
            'loepenr'           => 1,
            'inntektsmeldingId' => 'im-array-1',
            'ytelse'            => ['kode' => 'FORELDREPENGER'],
            'soekerFnr'         => '05050500005',
        ];

        $responses = [
            // FORELDREPENGER forespoersler → empty
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            // FORELDREPENGER inntektsmeldinger → 1 IM with array ytelse
            new Response(200, ['Content-Type' => 'application/json'], json_encode([$imItemWithArrayYtelse])),
            // SVANGERSKAPSPENGER forespoersler → empty
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            // SVANGERSKAPSPENGER inntektsmeldinger → empty
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
        ];

        $source = $this->makeSource($responses);
        $state  = $this->makeState();

        $docs = [];
        $source->fetchNew(self::ORGNR, $state, function (RawDoc $d) use (&$docs): void {
            $docs[] = $d;
        });

        $this->assertCount(1, $docs);
        $this->assertSame('FORELDREPENGER', $docs[0]->ytelse, 'ytelse array with kode key normalized to string');
    }

    // IMP-1: plain string ytelse still passes through unchanged
    public function testYtelseStringPassesThroughUnchanged(): void
    {
        $imItemWithStringYtelse = [
            'loepenr'           => 1,
            'inntektsmeldingId' => 'im-str-1',
            'ytelse'            => 'SVANGERSKAPSPENGER',
            'soekerFnr'         => '06060600006',
        ];

        $responses = [
            // FORELDREPENGER forespoersler → empty
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            // FORELDREPENGER inntektsmeldinger → empty
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            // SVANGERSKAPSPENGER forespoersler → empty
            new Response(200, ['Content-Type' => 'application/json'], json_encode([])),
            // SVANGERSKAPSPENGER inntektsmeldinger → 1 IM with plain string ytelse
            new Response(200, ['Content-Type' => 'application/json'], json_encode([$imItemWithStringYtelse])),
        ];

        $source = $this->makeSource($responses);
        $state  = $this->makeState();

        $docs = [];
        $source->fetchNew(self::ORGNR, $state, function (RawDoc $d) use (&$docs): void {
            $docs[] = $d;
        });

        $this->assertCount(1, $docs);
        $this->assertSame('SVANGERSKAPSPENGER', $docs[0]->ytelse, 'plain string ytelse passes through unchanged');
    }

    /** @return Response[] */
    private function emptyResponses(int $count): array
    {
        return array_fill(
            0,
            $count,
            new Response(200, ['Content-Type' => 'application/json'], '[]'),
        );
    }

    private function json(array $payload): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($payload));
    }

    private function fr(string $id, int $loepenr, string $status = 'AKTIV'): array
    {
        return ['loepenr' => $loepenr, 'forespoerselId' => $id, 'soekerFnr' => '01010100001', 'status' => $status];
    }

    private function im(string $id, int $loepenr, string $status): array
    {
        return ['loepenr' => $loepenr, 'inntektsmeldingId' => $id, 'soekerFnr' => '01010100001', 'status' => $status];
    }

    /** @return list<string> */
    private function paths(array $history): array
    {
        return array_map(fn($h) => $h['request']->getUri()->getPath(), $history);
    }

    private function bodyOf(array $historyEntry): array
    {
        return json_decode((string) $historyEntry['request']->getBody(), true);
    }
}
