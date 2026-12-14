<?php

declare(strict_types=1);

namespace App\Source;

use App\Api\ApiException;
use App\Api\JsonHttp;
use App\Log\Logger;
use App\Storage\StateStore;
use App\YtelseSource;

/**
 * Source for NAV's fp/k9 "im-hent" inntektsmelding APIs.
 *
 * Drains inntektsmeldinger (and, if asked, forespørsler) per ytelseType with a fraLoepenr cursor, then
 * re-fetches documents whose status can still change. No PDF. Serves both foreldrepenger (fp)
 * and pleiepenger/k9 because their endpoint shapes are identical — differences live in
 * YtelseSource config.
 */
final class ImHentSource implements Source
{
    /** NAV returns at most this many rows per list call, without saying when it cut the list. */
    public const PAGE_LIMIT = 1000;

    /**
     * Per docType: list path, single-GET path, id field, ytelse field, the fields that make up
     * the statusKey (NAV changes them in place, without a new loepenr), the status that means
     * NAV may still change the document, and the receipt time compared with ARCHIVE_FROM.
     */
    private const DOCTYPES = [
        'forespoersel' => [
            'listPath'    => '/v1/forespoersel/forespoersler',
            'getPath'     => '/v1/forespoersel/{id}',
            'idField'     => 'forespoerselId',
            'ytelseField' => 'ytelseType',
            'keyFields'   => ['status', 'startdato'],
            'openStatus'  => 'AKTIV',
            'received'    => 'opprettetTid',
        ],
        'inntektsmelding' => [
            'listPath'    => '/v1/inntektsmelding/hent/inntektsmeldinger',
            'getPath'     => '/v1/inntektsmelding/hent/{id}',
            'idField'     => 'inntektsmeldingId',
            'ytelseField' => 'ytelse',
            'keyFields'   => ['status'],
            'openStatus'  => 'MOTTATT',
            'received'    => 'innsendtTid',
        ],
    ];

    /** What HR archives from these APIs: inntektsmeldinger (rendered PDF). Forespørsler have no PDF. */
    public const ARCHIVED_DOCTYPES = ['inntektsmelding'];

    private readonly \Closure $now;

    /**
     * @param int $overlap     How many loepenr numbers the first request re-reads below the stored
     *                         cursor. NAV assigns loepenr at insert, not at commit, so a row can
     *                         become visible after rows with higher numbers.
     * @param int $refreshDays How long an open document is re-fetched by id before giving up.
     * @param list<string> $docTypes which of DOCTYPES to fetch
     */
    public function __construct(
        private readonly YtelseSource $cfg,
        private readonly JsonHttp $http,
        callable $now,
        private readonly int $overlap = 100,
        private readonly int $refreshDays = 90,
        private readonly ?Logger $logger = null,
        private readonly array $docTypes = self::ARCHIVED_DOCTYPES,
        private readonly ?ReceivedFrom $receivedFrom = null,
    ) {
        $this->now = \Closure::fromCallable($now);
    }

    public function id(): string
    {
        return $this->cfg->id;
    }

    public function fetchNew(string $orgnr, StateStore $state, callable $onDoc, ?callable $onPage = null): void
    {
        $now      = ($this->now)();
        $seen     = [];
        $failures = [];
        $first    = null;

        // One failing drain (e.g. a truncated k9 page) must not stop the others or the refresh.
        foreach ($this->cfg->ytelseTypes as $yt) {
            foreach (array_intersect(array_keys(self::DOCTYPES), $this->docTypes) as $docType) {
                try {
                    $this->drain($orgnr, $state, $onDoc, $docType, $yt, $now, $seen, $onPage);
                } catch (\Throwable $e) {
                    $failures[] = "{$docType} {$yt}: {$e->getMessage()}";
                    $first ??= $e;
                }
            }
        }

        try {
            $this->refreshOpen($orgnr, $state, $onDoc, $now, $seen);
        } catch (\Throwable $e) {
            $failures[] = "refresh: {$e->getMessage()}";
            $first ??= $e;
        }

        if ($failures !== []) {
            throw new \RuntimeException("{$this->cfg->id}: " . implode('; ', $failures), 0, $first);
        }
    }

    /**
     * @param callable(RawDoc): void $onDoc
     * @param array<string, true>    $seen  docType:id of documents emitted this run
     */
    private function drain(
        string $orgnr,
        StateStore $state,
        callable $onDoc,
        string $docType,
        string $ytelseType,
        int $now,
        array &$seen,
        ?callable $onPage = null,
    ): void {
        $cursorKey = "{$this->cfg->id}:{$docType}:{$ytelseType}";
        $cursor    = $state->cursor($orgnr, $cursorKey);
        // NAV returns rows with loepenr strictly greater than fraLoepenr.
        $from      = $cursor === null ? null : max(0, $cursor - $this->overlap);
        $maxSeen   = $cursor;
        $skipped   = 0;

        while (true) {
            $body = ['orgnr' => $orgnr, 'ytelseType' => $ytelseType];
            if ($from !== null) {
                $body['fraLoepenr'] = $from;
            }

            $items = $this->http->postJson(
                $this->cfg->baseUrl . self::DOCTYPES[$docType]['listPath'],
                $orgnr,
                $body,
            );

            // Received before ARCHIVE_FROM: in the old archive. Not announced or emitted, but paged past.
            $kept = array_filter(
                $items,
                fn(array $item) => !($this->receivedFrom?->isBefore($item, self::DOCTYPES[$docType]['received']) ?? false),
            );
            // Counted (and logged) once: rows at or below the stored cursor are overlap re-reads that an
            // earlier run already counted. Logged every night, they would make cron mail every night.
            foreach (array_diff_key($items, $kept) as $item) {
                if ($cursor === null || (int) ($item['loepenr'] ?? 0) > $cursor) {
                    $skipped++;
                }
            }

            if ($onPage !== null) {
                // Only documents not archived yet: the overlap re-reads archived ones every run.
                $new = [];
                foreach ($kept as $item) {
                    $id = (string) ($item[self::DOCTYPES[$docType]['idField']] ?? '');
                    if (!$state->seen($this->cfg->id, $docType, $id, $this->statusKey($docType, $item))) {
                        $new[] = (string) ($item['soekerFnr'] ?? '');
                    }
                }
                if ($new !== []) {
                    $onPage($new);
                }
            }

            $loepenrs = [];
            foreach ($items as $item) {
                if (!isset($item['loepenr'])) {
                    throw new \RuntimeException("{$this->cfg->id} {$docType}: item without loepenr");
                }
                $loepenrs[] = (int) $item['loepenr'];
            }
            foreach ($kept as $item) {
                $this->emit($orgnr, $state, $onDoc, $docType, $item, $ytelseType, $now, $seen);
            }

            if (count($items) < self::PAGE_LIMIT) {
                if ($loepenrs !== []) {
                    $maxSeen = max($maxSeen ?? max($loepenrs), max($loepenrs));
                }
                break;
            }

            // A full page may have been cut. Paging on is only safe when the page is sorted
            // ascending by loepenr; otherwise (k9 sorts IM newest-first) the missing rows are
            // below the page and fraLoepenr cannot reach them. Do not move the cursor past this page.
            $sorted = $loepenrs;
            sort($sorted);
            if ($sorted !== $loepenrs) {
                throw new \RuntimeException(sprintf(
                    '%s %s %s: full page of %d not sorted ascending by loepenr; cannot page safely, cursor at %s',
                    $this->cfg->id,
                    $docType,
                    $ytelseType,
                    self::PAGE_LIMIT,
                    $maxSeen ?? 'none',
                ));
            }

            $last = end($loepenrs);
            if ($from !== null && $last <= $from) {
                throw new \RuntimeException(sprintf(
                    '%s %s %s: full page did not advance past fraLoepenr %d; more rows may be hidden',
                    $this->cfg->id,
                    $docType,
                    $ytelseType,
                    $from,
                ));
            }

            // Save after each full page, so a failure later in a long backfill resumes here.
            $maxSeen = max($maxSeen ?? $last, $last);
            $state->setCursor($orgnr, $cursorKey, $maxSeen);
            $from = $last;
        }

        if ($maxSeen !== null) {
            $state->setCursor($orgnr, $cursorKey, $maxSeen);
        }

        if ($skipped > 0) {
            $this->logger?->info(sprintf(
                '%s %s %s org %s: %d received before %s skipped (ARCHIVE_FROM)',
                $this->cfg->id,
                $docType,
                $ytelseType,
                $orgnr,
                $skipped,
                $this->receivedFrom?->date,
            ));
        }
    }

    /**
     * Re-fetch documents still open from earlier runs, so the archive gets their final status.
     *
     * @param callable(RawDoc): void $onDoc
     * @param array<string, true>    $seen
     */
    private function refreshOpen(string $orgnr, StateStore $state, callable $onDoc, int $now, array &$seen): void
    {
        foreach ($state->openItems($orgnr, $this->cfg->id) as $open) {
            ['doctype' => $docType, 'id' => $id] = $open;

            // Left open by a run that still fetched this document type: close it, do not re-fetch.
            if (!in_array($docType, $this->docTypes, true)) {
                $state->clearOpen($this->cfg->id, $docType, $id);
                continue;
            }

            if (isset($seen["{$docType}:{$id}"])) {
                continue;
            }
            if ($open['first_seen'] < $now - $this->refreshDays * 86400) {
                $this->logger?->warning(
                    "{$this->cfg->id} {$docType} {$id} still open after {$this->refreshDays} days; no longer refreshed"
                );
                $state->clearOpen($this->cfg->id, $docType, $id);
                continue;
            }

            try {
                $item = $this->http->getJson(
                    $this->cfg->baseUrl . str_replace('{id}', rawurlencode($id), self::DOCTYPES[$docType]['getPath']),
                    $orgnr,
                );
            } catch (ApiException $e) {
                if ($e->statusCode === 404) {
                    $this->logger?->warning("{$this->cfg->id} {$docType} {$id} no longer found at NAV (404); no longer refreshed");
                    $state->clearOpen($this->cfg->id, $docType, $id);
                    continue;
                }
                throw $e;
            }

            // Received before ARCHIVE_FROM (the date was moved later): in the old archive.
            if ($this->receivedFrom?->isBefore($item, self::DOCTYPES[$docType]['received'])) {
                $this->logger?->info("{$this->cfg->id} {$docType} {$id} received before {$this->receivedFrom->date}; closed (ARCHIVE_FROM)");
                $state->clearOpen($this->cfg->id, $docType, $id);
                continue;
            }

            $this->emit($orgnr, $state, $onDoc, $docType, $item, $open['ytelse_type'], $now, $seen);
        }
    }

    /**
     * @param callable(RawDoc): void $onDoc
     * @param array<string, true>    $seen
     */
    private function emit(
        string $orgnr,
        StateStore $state,
        callable $onDoc,
        string $docType,
        array $item,
        string $ytelseType,
        int $now,
        array &$seen,
    ): void {
        $def       = self::DOCTYPES[$docType];
        $id        = (string) $item[$def['idField']];
        $status    = isset($item['status']) ? (string) $item['status'] : null;
        $statusKey = $this->statusKey($docType, $item);

        $onDoc(new RawDoc(
            sourceId:  $this->cfg->id,
            docType:   $docType,
            ytelse:    $this->normalizeYtelse($item[$def['ytelseField']] ?? null, $ytelseType),
            id:        $id,
            fnr:       (string) ($item['soekerFnr'] ?? ''),
            json:      $item,
            pdfBytes:  null,
            statusKey: $statusKey,
        ));

        // Track after archiving, so a failed archive does not drop the item from refresh.
        if ($status === $def['openStatus']) {
            $state->markOpen($orgnr, $this->cfg->id, $docType, $id, $ytelseType, $now);
        } else {
            $state->clearOpen($this->cfg->id, $docType, $id);
        }
        $seen["{$docType}:{$id}"] = true;
    }

    /** The key the archiver records a document under; null when the item has none of the key fields. */
    private function statusKey(string $docType, array $item): ?string
    {
        $keyParts = array_map(fn(string $f) => (string) ($item[$f] ?? ''), self::DOCTYPES[$docType]['keyFields']);

        return implode('', $keyParts) === '' ? null : implode(':', $keyParts);
    }

    /**
     * Normalize a raw ytelse/ytelseType value (possibly a YtelseTypeDto object/array) to a plain string.
     *
     * - Non-empty string → returned as-is.
     * - Array (object decoded to assoc) → tries kode, type, navn, verdi keys in order;
     *   falls back to the first scalar value in the array cast to string; else $fallback.
     * - Anything else (null, bool, etc.) → $fallback.
     */
    private function normalizeYtelse(mixed $raw, string $fallback): string
    {
        if (is_string($raw) && $raw !== '') {
            return $raw;
        }

        if (is_array($raw)) {
            foreach (['kode', 'type', 'navn', 'verdi'] as $key) {
                if (isset($raw[$key]) && is_string($raw[$key]) && $raw[$key] !== '') {
                    return $raw[$key];
                }
            }
            // Fall back to first scalar value
            foreach ($raw as $value) {
                if (is_scalar($value) && (string) $value !== '') {
                    return (string) $value;
                }
            }
        }

        return $fallback;
    }
}
