<?php

declare(strict_types=1);

namespace App\Domain;

use App\Source\RawDoc;

final class PathResolver
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public function __construct(private readonly string $storageRoot) {}

    /**
     * The ID in a file name only keeps names unique, so a UUID is cut to its first 8 characters (NAV's
     * IDs are hash-based or random UUIDs: every character varies). $fullId gives the whole ID, for the
     * rare document whose short name another document already has (Archiver).
     *
     * @return array{dir: string, basename: string}
     */
    public function target(RawDoc $d, string $nameSlug, bool $fullId = false): array
    {
        $primary = $this->primaryDate($d);
        $year    = $this->yearOf($this->yearDate($d, $primary));
        $dir     = $this->storageRoot . '/NAV ' . $year . '/' . $this->category($d);

        return [
            'dir'      => $dir,
            'basename' => $this->basename($d, $nameSlug, $primary, $fullId ? $d->id : $this->shortId($d->id)),
        ];
    }

    // -------------------------------------------------------------------------
    // Category
    // -------------------------------------------------------------------------

    private function category(RawDoc $d): string
    {
        return match ($d->docType) {
            'sykmelding'       => '00 Sykmelding',
            'forespoersel'     => '00 Forespørsel',
            'sykepengesoeknad' => '00 Sykepenger',
            'inntektsmelding'  => match ($d->ytelse) {
                'sykepenger'     => '00 Sykepenger',
                'FORELDREPENGER' => '00 Foreldrepenger',
                default          => '00 Annet',
            },
            default => '00 Annet',
        };
    }

    // -------------------------------------------------------------------------
    // Primary date cascade
    // -------------------------------------------------------------------------

    private function primaryDate(RawDoc $d): string
    {
        $json = $d->json;

        $date = match ($d->docType) {
            // As the old script: første (bestemmende) fraværsdag, which NAV's API carries as
            // inntekt.inntektsdato; else the first arbeidsgiverperiode; else the submission time.
            'inntektsmelding' => $d->ytelse === 'sykepenger'
                ? $this->firstDate($json['inntekt']['inntektsdato'] ?? null, $this->firstAgpPeriod($json)['fom'] ?? null, $json['innsendtTid'] ?? null)
                : $this->firstDate($json['startdato'] ?? null, $json['innsendtTid'] ?? null),

            'sykepengesoeknad' => $this->firstDate($json['fom'] ?? null),

            'sykmelding' => $this->firstDate($this->earliestFom($json['sykmeldingPerioder'] ?? []), $json['mottattAvNav'] ?? null),

            'forespoersel' => $this->firstDate(
                $json['startdato'] ?? null,
                $this->earliestFom($json['sykmeldingsperioder'] ?? []),
                $json['opprettetTid'] ?? null,
            ),

            default => null,
        };

        if ($date === null) {
            throw new \RuntimeException("no date for {$d->docType} {$d->id}");
        }

        return $date;
    }

    /**
     * The date whose year names the folder. Usually the file date; as in the old script, a søknad is
     * filed under the year it ends, and a sykepenger IM dated by its arbeidsgiverperiode under the
     * year that period ends.
     */
    private function yearDate(RawDoc $d, string $primary): string
    {
        $json = $d->json;

        return match (true) {
            $d->docType === 'sykepengesoeknad' => $this->firstDate($json['tom'] ?? null, $primary),
            $d->docType === 'inntektsmelding' && $d->ytelse === 'sykepenger'
                && $this->firstDate($json['inntekt']['inntektsdato'] ?? null) === null
                && $this->firstAgpPeriod($json) !== null => $this->firstDate($this->firstAgpPeriod($json)['tom'] ?? null, $primary),
            default => $primary,
        };
    }

    /** The first candidate that is an ISO date (YYYY-MM-DD…); empty or unreadable ones are skipped. */
    private function firstDate(mixed ...$candidates): ?string
    {
        foreach ($candidates as $c) {
            if (is_string($c) && preg_match('/^\d{4}-\d{2}-\d{2}/', $c) === 1) {
                return $c;
            }
        }

        return null;
    }

    /** @return array{fom?: string, tom?: string}|null the arbeidsgiverperiode with the earliest fom */
    private function firstAgpPeriod(array $json): ?array
    {
        $periods = array_filter(
            is_array($json['agp']['perioder'] ?? null) ? $json['agp']['perioder'] : [],
            fn($p) => is_array($p) && is_string($p['fom'] ?? null),
        );
        if ($periods === []) {
            return null;
        }
        usort($periods, fn(array $a, array $b) => strcmp($a['fom'], $b['fom']));

        return $periods[0];
    }

    // -------------------------------------------------------------------------
    // End date (only for søknad / sykmelding)
    // -------------------------------------------------------------------------

    private function endDate(RawDoc $d, string $primary): string
    {
        $json = $d->json;

        return match ($d->docType) {
            'sykepengesoeknad' => $this->firstDate($json['tom'] ?? null, $primary),
            'sykmelding'       => $this->firstDate($this->latestTom($json['sykmeldingPerioder'] ?? []), $primary),
            default            => $primary,
        };
    }

    // -------------------------------------------------------------------------
    // Basename
    // -------------------------------------------------------------------------

    /** The first 8 characters of a UUID; any other ID whole (sequential numbers share their leading digits). */
    private function shortId(string $id): string
    {
        return preg_match(self::UUID, $id) === 1 ? substr($id, 0, 8) : $id;
    }

    private function basename(RawDoc $d, string $nameSlug, string $primary, string $id): string
    {
        return match ($d->docType) {
            'inntektsmelding' => sprintf(
                '%s_Inntektsmelding_%s_%s_%s',
                $nameSlug,
                $this->ytelseLabel($d->ytelse),
                $this->ymd($primary),
                $id,
            ),

            'forespoersel' => sprintf(
                '%s_Forespoersel_%s_%s',
                $nameSlug,
                $this->ymd($primary),
                $id,
            ),

            default => sprintf(
                '%s_%s-%s_%s',
                $nameSlug,
                $this->ymd($primary),
                $this->ymd($this->endDate($d, $primary)),
                $id,
            ),
        };
    }

    // -------------------------------------------------------------------------
    // Ytelse label map: the labels the old script put in file names (Model.class.php)
    // -------------------------------------------------------------------------

    private function ytelseLabel(string $ytelse): string
    {
        return match ($ytelse) {
            'sykepenger'                     => 'Sykepenger',
            'FORELDREPENGER'                 => 'Foreldrepenger',
            'SVANGERSKAPSPENGER'             => 'Svangerskapspenger',
            'OMSORGSPENGER'                  => 'Omsorgspenger',
            'PLEIEPENGER_SYKT_BARN'          => 'PleiepengerBarn',
            'PLEIEPENGER_I_LIVETS_SLUTTFASE' => 'PleiepengerNaerstaaende',
            'OPPLÆRINGSPENGER'               => 'Opplaeringspenger',
            default                          => ucfirst(mb_strtolower($ytelse)),
        };
    }

    // -------------------------------------------------------------------------
    // Date helpers
    // -------------------------------------------------------------------------

    private function yearOf(string $isoDate): string
    {
        return substr($isoDate, 0, 4);
    }

    private function ymd(string $isoDate): string
    {
        // Accept YYYY-MM-DD or YYYY-MM-DDTHH:MM:SS
        $datePart = substr($isoDate, 0, 10);
        return date('ymd', strtotime($datePart));
    }

    /** @param list<array<string,string>> $periods */
    private function earliestFom(array $periods): ?string
    {
        if ($periods === []) {
            return null;
        }
        $foms = array_filter(array_column($periods, 'fom'));
        if ($foms === []) {
            return null;
        }
        sort($foms);
        return $foms[0];
    }

    /** @param list<array<string,string>> $periods */
    private function latestTom(array $periods): ?string
    {
        if ($periods === []) {
            return null;
        }
        $toms = array_filter(array_column($periods, 'tom'));
        if ($toms === []) {
            return null;
        }
        rsort($toms);
        return $toms[0];
    }
}
