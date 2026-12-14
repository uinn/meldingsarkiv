<?php

declare(strict_types=1);

namespace App\Domain;

use App\Log\Logger;
use App\Storage\StateStore;

final class NameResolver
{
    public function __construct(
        private readonly StateStore $state,
        private readonly ?NameLookup $lookup,
        private readonly Logger $log,
    ) {
    }

    /**
     * Learn a worker name from a sykmelding JSON payload.
     * Only stores if both fnr and navn are present and non-empty.
     */
    public function learnFromSykmelding(array $sykmeldingJson): void
    {
        $fnr  = $sykmeldingJson['sykmeldt']['fnr']  ?? null;
        $navn = $sykmeldingJson['sykmeldt']['navn'] ?? null;

        if (!is_string($fnr) || $fnr === '' || !is_string($navn) || $navn === '') {
            return;
        }

        $this->state->putName($fnr, $navn);
    }

    /**
     * Before a page of documents is archived: hand the IDs without a learned name to a lookup that
     * can ask for many at once (the name API takes 100 per call). Lookups that cannot batch are left
     * alone; nameForFnr still asks them one at a time.
     *
     * @param iterable<string> $fnrs
     */
    public function prefetch(iterable $fnrs): void
    {
        if (!$this->lookup instanceof NamePrefetcher) {
            return;
        }
        $unknown = [];
        foreach ($fnrs as $fnr) {
            if ($fnr !== '' && !isset($unknown[$fnr]) && $this->state->getName($fnr) === null) {
                $unknown[$fnr] = true;
            }
        }
        if ($unknown === []) {
            return;
        }
        // Only an optimisation: if it fails, nameForFnr asks again for each document that needs a name.
        try {
            $this->lookup->prefetch(array_map('strval', array_keys($unknown)));
        } catch (\Throwable $e) {
            $this->log->warning("name prefetch failed: {$e->getMessage()}");
        }
    }

    /** The file-name slug for the given fnr; see nameForFnr(). */
    public function slugForFnr(string $fnr): string
    {
        return $this->nameForFnr($fnr)->slug;
    }

    /**
     * The name for the given fnr: a slug for the file name and the name to show in the PDF.
     *
     * Resolution order:
     *   1. Name stored from sykmelding (PDL-resolved, given-name-first order): slug and display alike
     *   2. Name lookup: name API (legal names): slug surname first, display given name first
     *   3. Deterministic placeholder "Ukjent_<6hex>" + warning log
     *
     * The slug is always non-empty and never starts with "_".
     */
    public function nameForFnr(string $fnr): ResolvedName
    {
        $learned = $this->state->getName($fnr);
        if ($learned !== null) {
            return new ResolvedName($this->slugify($learned), self::tidy($learned));
        }

        $legal = $this->lookup?->forFnr($fnr);
        if ($legal !== null) {
            return new ResolvedName($this->slugify($legal->surnameFirst()), self::tidy($legal->givenFirst()));
        }

        $hash        = substr(sha1($fnr), 0, 6);
        $placeholder = "Ukjent_{$hash}";
        $this->log->warning(
            "could not resolve name for fnr; using placeholder {$placeholder}"
        );

        return new ResolvedName($placeholder, "Ukjent {$hash}");
    }

    /** For the PDF: any Unicode whitespace (a no-break space too) becomes one plain space. */
    private static function tidy(string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
    }

    /**
     * Convert a display name to a filesystem-safe slug.
     * - Trim + collapse internal whitespace
     * - Spaces → underscores
     * - Strip chars that are not letters (incl. æøåÆØÅ), digits, underscore, or dash
     */
    private function slugify(string $name): string
    {
        // ASCII whitespace only (no /u), as before the PDF display name existed: other spaces are
        // dropped below, so existing file names keep their spelling.
        $name = trim($name);
        $name = preg_replace('/\s+/', ' ', $name) ?? $name;
        $name = str_replace(' ', '_', $name);
        // Keep Unicode letters, digits, underscore, dash; strip everything else.
        $name = preg_replace('/[^\p{L}\d_\-]/u', '', $name) ?? $name;

        return $name === '' ? 'Ukjent' : ltrim($name, '_');
    }
}
