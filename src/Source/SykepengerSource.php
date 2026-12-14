<?php

declare(strict_types=1);

namespace App\Source;

use App\Api\JsonHttp;
use App\Log\Logger;
use App\Storage\StateStore;
use App\YtelseSource;

final class SykepengerSource implements Source
{
    /**
     * Doctype definitions, processed in this order. Only those in $docTypes are fetched (HR: søknader
     * and inntektsmeldinger; sykmeldinger and forespørsler are kept here but not fetched).
     *
     * Shape per entry:
     *   path      — POST path appended to baseUrl for list endpoint
     *   idField   — item key for the document id
     *   fnrField  — dot-notation path to the fnr value ("sykmeldt.fnr" or "fnr" etc.)
     *   pdfPath   — GET path template (null = no PDF); {id} replaced with document id
     *   statusKey — 'null' | 'status' | 'status:innsendtTid'
     *   received  — item key for NAV's receipt time, compared with ARCHIVE_FROM (null = never skipped)
     */
    private const DOCTYPES = [
        [
            'docType'   => 'sykmelding',
            'path'      => '/v1/sykmeldinger',
            'idField'   => 'sykmeldingId',
            'fnrPath'   => 'sykmeldt.fnr',
            'pdfPath'   => '/v1/sykmelding/{id}/pdf',
            'statusKey' => 'null',
            'received'  => null,
        ],
        [
            'docType'   => 'sykepengesoeknad',
            'path'      => '/v1/sykepengesoeknader',
            'idField'   => 'soeknadId',
            'fnrPath'   => 'fnr',
            'pdfPath'   => '/v1/sykepengesoeknad/{id}/pdf',
            'statusKey' => 'null',
            'received'  => 'mottatTid',
        ],
        [
            'docType'   => 'forespoersel',
            'path'      => '/v1/forespoersler',
            'idField'   => 'navReferanseId',
            'fnrPath'   => 'fnr',
            'pdfPath'   => null,
            'statusKey' => 'status',
            'received'  => null,
        ],
        [
            'docType'   => 'inntektsmelding',
            'path'      => '/v1/inntektsmeldinger',
            'idField'   => 'id',
            'fnrPath'   => 'sykmeldtFnr',
            'pdfPath'   => null,
            'statusKey' => 'status:innsendtTid',
            'received'  => 'innsendtTid',
        ],
    ];

    /** What HR archives from this API: søknader (NAV's PDF) and inntektsmeldinger (rendered PDF). */
    public const ARCHIVED_DOCTYPES = ['sykepengesoeknad', 'inntektsmelding'];

    /**
     * @param int          $overlap  How many loepenr numbers the first request of a run re-reads below the
     *                               stored cursor. NAV assigns loepenr at insert, not at commit, so a row can
     *                               become visible after rows with higher numbers. Re-read rows are deduped.
     * @param list<string> $docTypes which of DOCTYPES to fetch
     */
    public function __construct(
        private readonly YtelseSource $cfg,
        private readonly JsonHttp $http,
        private readonly int $overlap = 100,
        private readonly ?Logger $logger = null,
        private readonly array $docTypes = self::ARCHIVED_DOCTYPES,
        private readonly ?ReceivedFrom $receivedFrom = null,
    ) {}

    public function id(): string
    {
        return $this->cfg->id;
    }

    public function fetchNew(string $orgnr, StateStore $state, callable $onDoc, ?callable $onPage = null): void
    {
        // One failing document type (e.g. a søknad PDF NAV will not serve) must not stop the others.
        // Its cursor stays where it was, so it is retried next run; the failure is reported at the end.
        $failures = [];
        $first    = null;
        foreach (self::DOCTYPES as $def) {
            if (!in_array($def['docType'], $this->docTypes, true)) {
                continue;
            }
            try {
                $this->drainDoctype($orgnr, $state, $onDoc, $def, $onPage);
            } catch (\Throwable $e) {
                $failures[] = "{$def['docType']}: {$e->getMessage()}";
                $first ??= $e;
            }
        }
        if ($failures !== []) {
            throw new \RuntimeException("{$this->cfg->id}: " . implode('; ', $failures), 0, $first);
        }
    }

    /**
     * @param array{docType:string,path:string,idField:string,fnrPath:string,pdfPath:string|null,statusKey:string,received:string|null} $def
     * @param callable(RawDoc): void $onDoc
     */
    private function drainDoctype(string $orgnr, StateStore $state, callable $onDoc, array $def, ?callable $onPage = null): void
    {
        $cursorKey = "sykepenger:{$def['docType']}";
        $cursor    = $state->cursor($orgnr, $cursorKey);
        // NAV returns rows with loepenr strictly greater than fraLoepenr.
        $from      = $cursor === null ? null : max(0, $cursor - $this->overlap);
        $maxSeen   = $cursor;
        $skipped   = 0;

        while (true) {
            $body = ['orgnr' => $orgnr];
            if ($from !== null) {
                $body['fraLoepenr'] = $from;
            }

            $items = $this->http->postJson(
                $this->cfg->baseUrl . $def['path'],
                $orgnr,
                $body,
            );

            if (count($items) === 0) {
                break;
            }

            // The cursor moves past skipped rows (below): they stay in the old archive.
            $pageMax = max(array_map(fn(array $item) => (int) $item['loepenr'], $items));
            $before  = array_filter($items, fn(array $item) => $this->receivedFrom?->isBefore($item, $def['received']) ?? false);
            // Counted (and logged) once: rows at or below the stored cursor are overlap re-reads that an
            // earlier run already counted. Logged every night, they would make cron mail every night.
            foreach ($before as $item) {
                if ($cursor === null || (int) $item['loepenr'] > $cursor) {
                    $skipped++;
                }
            }
            $items   = array_diff_key($items, $before);

            // Sykmeldinger carry the name themselves, and the overlap re-reads archived documents every
            // run: announce only IDs of other documents that are not archived yet.
            if ($onPage !== null && $def['docType'] !== 'sykmelding') {
                $new = [];
                foreach ($items as $item) {
                    $key = $this->buildStatusKey($item, $def['statusKey']);
                    if (!$state->seen($this->cfg->id, $def['docType'], (string) $item[$def['idField']], $key)) {
                        $new[] = $this->extractFnr($item, $def['fnrPath']);
                    }
                }
                if ($new !== []) {
                    $onPage($new);
                }
            }

            foreach ($items as $item) {
                $docId     = (string) $item[$def['idField']];
                $statusKey = $this->buildStatusKey($item, $def['statusKey']);
                $seen      = $state->seen($this->cfg->id, $def['docType'], $docId, $statusKey);
                $pdfBytes  = $seen ? null : $this->fetchPdf($orgnr, $def['pdfPath'], $docId);
                $perioder  = $seen || $def['docType'] !== 'inntektsmelding' ? null : $this->sykmeldingsperioder($orgnr, $item);

                $onDoc(new RawDoc(
                    sourceId:  $this->cfg->id,
                    docType:   $def['docType'],
                    ytelse:    $this->cfg->id,
                    id:        $docId,
                    fnr:       $this->extractFnr($item, $def['fnrPath']),
                    json:      $item,
                    pdfBytes:  $pdfBytes,
                    statusKey: $statusKey,
                    sykmeldingsperioder: $perioder,
                ));
            }

            // No-progress guard: a non-empty page that does not advance past the requested
            // fraLoepenr means the server is misbehaving. Break rather than loop forever in an
            // unattended cron job.
            if ($from !== null && $pageMax <= $from) {
                $this->logger?->warning(
                    "sykepenger {$def['docType']} org {$orgnr}: page did not advance past fraLoepenr {$from}; stopped"
                );
                break;
            }

            // Save after each page, so a failure later in a long backfill resumes here.
            $maxSeen = max($maxSeen ?? $pageMax, $pageMax);
            $state->setCursor($orgnr, $cursorKey, $maxSeen);
            $from    = $pageMax;
        }

        if ($skipped > 0) {
            $this->logger?->info(
                "sykepenger {$def['docType']} org {$orgnr}: {$skipped} received before {$this->receivedFrom?->date} skipped (ARCHIVE_FROM)"
            );
        }
    }

    /**
     * Extract fnr using dot-notation path (e.g. "sykmeldt.fnr" or "fnr").
     */
    private function extractFnr(array $item, string $fnrPath): string
    {
        $parts = explode('.', $fnrPath);
        $value = $item;
        foreach ($parts as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return '';
            }
            $value = $value[$part];
        }
        return is_string($value) ? $value : '';
    }

    /**
     * Fetch PDF bytes if pdfPath is defined; otherwise null.
     */
    private function fetchPdf(string $orgnr, ?string $pdfPath, string $docId): ?string
    {
        if ($pdfPath === null) {
            return null;
        }

        $url = $this->cfg->baseUrl . str_replace('{id}', $docId, $pdfPath);
        return $this->http->getBytes($url, $orgnr);
    }

    /**
     * The sykmeldingsperioder of the forespørsel a forespurt inntektsmelding answers (the
     * inntektsmelding JSON lacks them). Null: not looked up (selvbestemt). Failures propagate.
     *
     * @return list<array{fom:string,tom:string}>|null
     */
    private function sykmeldingsperioder(string $orgnr, array $item): ?array
    {
        if (!in_array($item['typeInnsending'] ?? null, ['FORESPURT', 'FORESPURT_EKSTERN'], true)) {
            return null;
        }

        $ref = $item['navReferanseId'] ?? null;
        if (!is_string($ref) || $ref === '') {
            // Never ask NAV with a null/empty reference: a 4xx would block this underenhet every night.
            $this->logger?->warning("sykepenger inntektsmelding " . ($item['id'] ?? '?') . ": navReferanseId missing; PDF without sykmeldingsperioder");
            return [];
        }
        $items = $this->http->postJson(
            $this->cfg->baseUrl . '/v1/forespoersler',
            $orgnr,
            ['orgnr' => $orgnr, 'navReferanseId' => $ref],
        );
        foreach ($items as $forespoersel) {
            if (is_array($forespoersel) && ($forespoersel['navReferanseId'] ?? null) === $ref) {
                return is_array($forespoersel['sykmeldingsperioder'] ?? null) ? $forespoersel['sykmeldingsperioder'] : [];
            }
        }

        $this->logger?->warning("sykepenger inntektsmelding " . ($item['id'] ?? '?') . ": no forespørsel found; PDF without sykmeldingsperioder");
        return [];
    }

    /**
     * Build statusKey from item using the format descriptor.
     *
     * 'null'             → null
     * 'status'           → item['status']
     * 'status:innsendtTid' → item['status'] . ':' . item['innsendtTid']
     */
    private function buildStatusKey(array $item, string $format): ?string
    {
        if ($format === 'null') {
            return null;
        }

        $parts = explode(':', $format);
        $segments = [];
        foreach ($parts as $field) {
            $segments[] = (string) ($item[$field] ?? '');
        }
        return implode(':', $segments);
    }
}
