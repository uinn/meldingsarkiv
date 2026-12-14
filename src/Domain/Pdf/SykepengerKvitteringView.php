<?php

declare(strict_types=1);

namespace App\Domain\Pdf;

use App\Source\RawDoc;

/**
 * Display data for the sykepenger inntektsmelding PDF, laid out like NAV's receipt page
 * "Kvittering - innsendt inntektsmelding" (SP ref §2, design part 1 "What the page contains").
 *
 * FORESPURT and FORESPURT_EKSTERN follow the forespurt page's rules (SP ref §2.0): what shows depends
 * on which of agp, inntekt and refusjon are set. ARBEIDSGIVER_INITIERT follows the selvbestemt page
 * (SP ref §2.9): every section, fixed flags.
 *
 * Never throws on missing or odd data: a part is left out and a warning (path only, never a value) is added.
 */
final class SykepengerKvitteringView
{
    use ReadsDisplayValues;

    private const KNOWN = [
        'loepenr', 'id', 'navReferanseId', 'sykmeldtFnr', 'aarsakInnsending', 'typeInnsending', 'status',
        'innsendtTid', 'versjon', 'valideringsfeil.feilkode', 'valideringsfeil.feilmelding',
        'flereArbeidsforhold.harLikLoenn', 'flereArbeidsforhold.erSykmeldtFraAlle',
        'flereArbeidsforhold.arbeidsforhold.*.inkludertISykefravaer', 'flereArbeidsforhold.arbeidsforhold.*.yrkesbeskrivelse',
        'flereArbeidsforhold.arbeidsforhold.*.inntekt', 'flereArbeidsforhold.arbeidsforhold.*.stillingsprosent',
        'agp.perioder.*.fom', 'agp.perioder.*.tom', 'agp.egenmeldinger.*.fom', 'agp.egenmeldinger.*.tom',
        'agp.redusertLoennIAgp.beloep', 'agp.redusertLoennIAgp.begrunnelse',
        'inntekt.beloep', 'inntekt.inntektsdato', 'inntekt.endringAarsaker.*.aarsak',
        'inntekt.endringAarsaker.*.gjelderFra', 'inntekt.endringAarsaker.*.bleKjent',
        'inntekt.endringAarsaker.*.ferier.*.fom', 'inntekt.endringAarsaker.*.ferier.*.tom',
        'inntekt.endringAarsaker.*.permisjoner.*.fom', 'inntekt.endringAarsaker.*.permisjoner.*.tom',
        'inntekt.endringAarsaker.*.permitteringer.*.fom', 'inntekt.endringAarsaker.*.permitteringer.*.tom',
        'inntekt.endringAarsaker.*.sykefravaer.*.fom', 'inntekt.endringAarsaker.*.sykefravaer.*.tom',
        'refusjon.beloepPerMaaned', 'refusjon.endringer.*.beloep', 'refusjon.endringer.*.startdato', 'refusjon.sluttdato',
        'naturalytelser.*.naturalytelse', 'naturalytelser.*.sluttdato', 'naturalytelser.*.verdiBeloep',
        'arbeidsgiver.orgnr', 'arbeidsgiver.tlf', 'arbeidsgiver.kontaktinformasjon',
        'avsender.systemNavn', 'avsender.systemVersjon',
    ];

    /** Endringsårsaker with periods: list key in the JSON, and the Fra/Til labels (SP ref §2.6). */
    private const PERIOD_AARSAKER = [
        'sykefravaer'  => ['sykefravaer', 'Sykefravær'],
        'permittering' => ['permitteringer', 'Permittering'],
        'permisjon'    => ['permisjoner', 'Permisjon'],
        'ferie'        => ['ferier', 'Ferie'],
    ];

    /** Endringsårsaker with one gjelderFra date and its label (SP ref §2.6). */
    private const DATE_AARSAKER = [
        'varigloennsendring' => 'Varig lønnsendringsdato',
        'nystilling'         => 'Ny stilling fra',
        'nystillingsprosent' => 'Ny stillingsprosent fra',
    ];

    /**
     * More periods than this in one column and the fravær block is stacked full width: the two columns
     * are one table row, which dompdf cannot split, so a column taller than a page would be clipped.
     */
    public const COLUMN_MAX_PERIODS = 12;

    public const AGP_TEXT = 'Arbeidsgiver er ansvarlig for å betale ut lønn til den sykmeldte under arbeidsgiverperioden. '
        . 'Deretter betaler Nav lønn til den syke eller refunderer bedriften.';

    /** @var list<string> */
    private array $warnings = [];

    private function __construct(private readonly RawDoc $d, private readonly OrgNames $orgs) {}

    /** @return array<string, mixed> innsendt, person, ruleAfterPerson, fravaer, inntekt, arbeidsforhold, refusjon, naturalytelser, warnings */
    public static function build(RawDoc $d, string $name, OrgNames $orgs): array
    {
        return (new self($d, $orgs))->make($name);
    }

    /** @return array<string, mixed> */
    private function make(string $name): array
    {
        $j = $this->d->json;

        $innsendt = Format::innsendt($this->str($j['innsendtTid'] ?? null));
        if ($innsendt === '') {
            $this->warn('innsendtTid missing or unreadable');
        }

        $type = $j['typeInnsending'] ?? null;
        $selvbestemt = $type === 'ARBEIDSGIVER_INITIERT';
        if (!$selvbestemt && $type !== 'FORESPURT' && $type !== 'FORESPURT_EKSTERN') {
            $this->warn('typeInnsending missing or unknown; forespurt rules used');
        }

        $agp     = $this->obj('agp');
        $inntekt = $this->obj('inntekt');
        $refusjonSet = ($j['refusjon'] ?? null) !== null;

        // SP ref §2.0 (forespurt, derived from the submitted inntektsmelding) and §2.9 (selvbestemt, fixed).
        $showAgp      = $selvbestemt || $agp !== null;
        $showInntekt  = $selvbestemt || $inntekt !== null;
        $showRefusjon = $selvbestemt || $agp !== null || $refusjonSet;
        // A section NAV's own rule hides (forespurt agp/inntekt/refusjon null, e.g. a forlengelse) is a
        // valid state, not an anomaly: no warning. The selvbestemt page always shows inntekt.
        if ($selvbestemt && $inntekt === null) {
            $this->warn('inntekt missing; Beregnet månedslønn left out');
        }

        $view = [
            'innsendt'        => $innsendt,
            'person'          => $this->person($name),
            'ruleAfterPerson' => $selvbestemt || $inntekt !== null || $agp !== null,
            'fravaer'         => $this->fravaer($selvbestemt, $showAgp, $showInntekt, $agp, $inntekt),
            'inntekt'         => $inntekt === null ? null : $this->inntekt($inntekt),
            // The flere-arbeidsforhold table belongs to the Beregnet månedslønn section (SP ref §2.6).
            'arbeidsforhold'  => $inntekt === null ? [] : $this->arbeidsforhold(),
            'refusjon'        => $showRefusjon ? $this->refusjon($agp, $inntekt) : null,
            'naturalytelser'  => $showInntekt ? $this->naturalytelser($selvbestemt) : null,
        ];

        foreach (FieldAudit::unknownPaths($j, self::KNOWN) as $path) {
            $this->warn('unknown field ' . $path);
        }
        $view['warnings'] = $this->warnings;

        return $view;
    }

    /** @return array{navn: string, fnr: string, virksomhetsnavn: string, orgnr: string, innsender: string, tlf: string} */
    private function person(string $name): array
    {
        $ag    = $this->obj('arbeidsgiver');
        $orgnr = $this->str($ag['orgnr'] ?? null) ?? '';
        $navn  = $orgnr === '' ? null : $this->orgs->name($orgnr);
        if ($ag === null) {
            $this->warn('arbeidsgiver missing');
        } elseif ($orgnr === '') {
            $this->warn('arbeidsgiver.orgnr missing');
        } elseif ($navn === null) {
            $this->warn('no virksomhetsnavn for arbeidsgiver.orgnr: the org number is not in ORG_NAMES');
        }
        $fnr = $this->str($this->d->json['sykmeldtFnr'] ?? null) ?? $this->d->fnr;

        return [
            'navn'            => mb_strtoupper($name),
            'fnr'             => Format::fnr($fnr),
            'virksomhetsnavn' => $navn ?? '',
            'orgnr'           => $orgnr,
            'innsender'       => $this->str($ag['kontaktinformasjon'] ?? null) ?? '',
            'tlf'             => $this->str($ag['tlf'] ?? null) ?? '',
        ];
    }

    /**
     * SP ref §2.5. Layout A (columns) when the arbeidsgiverperiode shows; layout B (bestemmende
     * fraværsdag alone, full width) when it doesn't. Null when nothing in the block shows.
     *
     * stacked: a column has more than COLUMN_MAX_PERIODS periods, so the block is laid out full width.
     * keepBox: the framed box is short enough to keep on one page.
     *
     * @param ?array<mixed> $agp
     * @param ?array<mixed> $inntekt
     * @return ?array{columns: bool, stacked: bool, keepBox: bool, sykmelding: list<array{fom: string, tom: string}>, bfd: ?string, agp: ?list<array{fom: string, tom: string}>, agpText: ?string}
     */
    private function fravaer(bool $selvbestemt, bool $showAgp, bool $showInntekt, ?array $agp, ?array $inntekt): ?array
    {
        $bfd = null;
        if ($showInntekt) {
            $bfd = $this->date($inntekt['inntektsdato'] ?? null, 'inntekt.inntektsdato');
            if ($bfd === '' && $inntekt !== null) {
                $this->warn('inntekt.inntektsdato missing');
            }
        }
        if (!$showAgp) {
            return $bfd === null ? null : ['columns' => false, 'stacked' => false, 'keepBox' => true, 'sykmelding' => [], 'bfd' => $bfd, 'agp' => null, 'agpText' => null];
        }

        $perioder = [];
        $agpText  = 'Det er ikke arbeidsgiverperiode.';
        // Selvbestemt with agp null is a valid state (NAV's page shows the long text with no periods, a NAV
        // quirk): treat it as no arbeidsgiverperiode (SP ref §2.5), no warning.
        if ($agp !== null && !is_array($agp['perioder'] ?? null)) {
            $this->warn('agp.perioder missing');
            $agpText = null; // unknown: say nothing rather than "no arbeidsgiverperiode"
        } elseif ($agp !== null) {
            $perioder = $this->periods($agp['perioder'], 'agp.perioder');
            if ($perioder !== []) {
                $agpText = self::AGP_TEXT;
            } elseif ($agp['perioder'] !== []) {
                $agpText = null; // periods given but none readable (warned): never "no arbeidsgiverperiode"
            }
        }

        $sykmelding = [];
        $raw = $this->d->sykmeldingsperioder;
        if ($raw === null && !$selvbestemt) {
            $this->warn('sykmeldingsperioder not looked up; Sykmelding left out');
        } elseif ($raw !== null) {
            $sykmelding = $this->periods($raw, 'sykmeldingsperioder');
        }

        $stacked = max(count($sykmelding), count($perioder)) > self::COLUMN_MAX_PERIODS;

        return ['columns' => true, 'stacked' => $stacked, 'keepBox' => count($perioder) <= self::COLUMN_MAX_PERIODS, 'sykmelding' => $sykmelding, 'bfd' => $bfd, 'agp' => $perioder, 'agpText' => $agpText];
    }

    /**
     * @param array<mixed> $inntekt
     * @return array{beloep: string, aarsaker: list<array{label: string, details: list<array<string, string>>}>}
     */
    private function inntekt(array $inntekt): array
    {
        $beloep = $this->amount($inntekt['beloep'] ?? null, 'inntekt.beloep');
        if ($beloep === null) {
            $this->warn('inntekt.beloep missing');
        }
        $aarsaker = [];
        foreach ($this->list($inntekt['endringAarsaker'] ?? null, 'inntekt.endringAarsaker') as $a) {
            if (!is_array($a)) {
                continue;
            }
            $code  = $this->str($a['aarsak'] ?? null) ?? '';
            $label = $code === '' ? null : SykepengerLabels::aarsak($code);
            if ($label === null) {
                $this->warn('unknown code at inntekt.endringAarsaker.*.aarsak');
                $label = $code;
            }
            $aarsaker[] = ['label' => $label, 'details' => $this->aarsakDetails(Format::key($code), $a)];
        }

        return ['beloep' => $beloep === null ? '' : $beloep . ' kr/måned', 'aarsaker' => $aarsaker];
    }

    /**
     * SP ref §2.6, EndringAarsakVisning. Kinds: line (plain text), field (semibold label over value),
     * period (Fra/Til pair with the årsak's own labels).
     *
     * @param array<mixed> $a
     * @return list<array<string, string>>
     */
    private function aarsakDetails(string $key, array $a): array
    {
        $p = 'inntekt.endringAarsaker.*.';
        if ($key === 'tariffendring') {
            return [
                ['kind' => 'line', 'text' => 'Tariffendring gjelder fra: ' . $this->date($a['gjelderFra'] ?? null, $p . 'gjelderFra', true)],
                ['kind' => 'line', 'text' => 'Dato tariffendring ble kjent: ' . $this->date($a['bleKjent'] ?? null, $p . 'bleKjent', true)],
            ];
        }
        if (isset(self::DATE_AARSAKER[$key])) {
            return [['kind' => 'field', 'label' => self::DATE_AARSAKER[$key], 'value' => $this->date($a['gjelderFra'] ?? null, $p . 'gjelderFra', true)]];
        }
        if (isset(self::PERIOD_AARSAKER[$key])) {
            [$listKey, $word] = self::PERIOD_AARSAKER[$key];
            $details = [];
            foreach ($this->periods($a[$listKey] ?? null, $p . $listKey) as $period) {
                $details[] = ['kind' => 'period', 'fomLabel' => $word . ' fra', 'fom' => $period['fom'], 'tomLabel' => $word . ' til', 'tom' => $period['tom']];
            }

            return $details;
        }

        return [];
    }

    /**
     * The FaisuKvittering table (SP ref §2.6): no heading, månedslønn without "kr".
     *
     * @return list<array{syk: string, tittel: string, loenn: string, prosent: string}>
     */
    private function arbeidsforhold(): array
    {
        $fa = $this->obj('flereArbeidsforhold');
        if ($fa === null) {
            return [];
        }
        $rows = [];
        $p    = 'flereArbeidsforhold.arbeidsforhold.*.';
        foreach ($this->list($fa['arbeidsforhold'] ?? null, 'flereArbeidsforhold.arbeidsforhold') as $af) {
            if (!is_array($af)) {
                continue;
            }
            $syk = $af['inkludertISykefravaer'] ?? null;
            if (!is_bool($syk)) {
                $this->warn($p . 'inkludertISykefravaer missing or not a boolean');
            }
            $pst = $af['stillingsprosent'] ?? null;
            $num = Format::number($pst);
            if ($num === null && $pst !== null) {
                $this->warn($p . 'stillingsprosent is not a number');
                $num = is_scalar($pst) ? (string) $pst : null;
            }
            $rows[] = [
                'syk'     => is_bool($syk) ? ($syk ? 'Ja' : 'Nei') : '',
                'tittel'  => $this->str($af['yrkesbeskrivelse'] ?? null) ?? '',
                'loenn'   => $this->amount($af['inntekt'] ?? null, $p . 'inntekt') ?? '',
                'prosent' => $num === null ? '' : $num . ' %',
            ];
        }

        return $rows;
    }

    /**
     * SP ref §2.7: the full-lønn question, then the refusjon question, amount and endringer.
     *
     * @param ?array<mixed> $agp
     * @param ?array<mixed> $inntekt
     * @return array{fullLonn: string, utbetalt: ?string, begrunnelse: ?string, krever: string, beloep: ?string, endringer: list<array{dato: string, beloep: string}>}
     */
    private function refusjon(?array $agp, ?array $inntekt): array
    {
        $view = ['fullLonn' => 'Ja', 'utbetalt' => null, 'begrunnelse' => null, 'krever' => 'Nei', 'beloep' => null, 'endringer' => []];

        $redusert = $agp['redusertLoennIAgp'] ?? null;
        if (is_array($redusert)) {
            $view['fullLonn']  = 'Nei';
            $utbetalt          = $this->amount($redusert['beloep'] ?? null, 'agp.redusertLoennIAgp.beloep');
            if ($utbetalt === null) {
                $this->warn('agp.redusertLoennIAgp.beloep missing'); // never print a made-up 0,00 kr
            }
            $view['utbetalt']  = $utbetalt === null ? '' : $utbetalt . ' kr';
            $code              = $this->str($redusert['begrunnelse'] ?? null) ?? '';
            $label             = $code === '' ? null : SykepengerLabels::begrunnelse($code);
            if ($label === null) {
                $this->warn($code === '' ? 'agp.redusertLoennIAgp.begrunnelse missing' : 'unknown code at agp.redusertLoennIAgp.begrunnelse');
            }
            $view['begrunnelse'] = $label ?? $code;
        } elseif ($redusert !== null) {
            $this->warn('agp.redusertLoennIAgp is not an object');
            $view['fullLonn'] = '';
        }

        $r = $this->d->json['refusjon'] ?? null;
        if ($r === null) {
            return $view;
        }
        if (!is_array($r)) {
            $this->warn('refusjon is not an object');
            $view['krever'] = ''; // unknown: never "Nei"

            return $view;
        }
        $view['krever'] = 'Ja';
        $beloep = $this->amount($r['beloepPerMaaned'] ?? null, 'refusjon.beloepPerMaaned');
        if ($beloep === null) {
            $this->warn('refusjon.beloepPerMaaned missing');
        }
        $view['beloep'] = $beloep === null ? '' : $beloep . ' kr/måned';

        // Endringer before the bestemmende fraværsdag are dropped, as NAV does (lagRefusjonVisning.ts:25-32).
        $bfd = Format::date($this->str($inntekt['inntektsdato'] ?? null)) === '' ? null : substr((string) $inntekt['inntektsdato'], 0, 10);
        foreach ($this->list($r['endringer'] ?? null, 'refusjon.endringer') as $e) {
            if (!is_array($e)) {
                continue;
            }
            $start = $this->str($e['startdato'] ?? null);
            if ($bfd !== null && $start !== null && Format::date($start) !== '' && substr($start, 0, 10) < $bfd) {
                continue;
            }
            $beloep = $this->amount($e['beloep'] ?? null, 'refusjon.endringer.*.beloep');
            if ($beloep === null) {
                $this->warn('refusjon.endringer.*.beloep missing');
            }
            $view['endringer'][] = [
                'dato'   => $this->date($start, 'refusjon.endringer.*.startdato', true),
                'beloep' => $beloep ?? '',
            ];
        }

        return $view;
    }

    /** @return ?array{heading: string, rows: list<array{type: string, dato: string, verdi: string}>} */
    private function naturalytelser(bool $selvbestemt): ?array
    {
        $list = $this->d->json['naturalytelser'] ?? null;
        if (!is_array($list)) {
            $this->warn('naturalytelser missing; Naturalytelser left out');

            return null;
        }
        $rows = [];
        foreach ($list as $n) {
            if (!is_array($n)) {
                continue;
            }
            if (!$selvbestemt && $this->str($n['sluttdato'] ?? null) === null) {
                // The forespurt page lists only naturalytelser with a sluttdato (SP ref §2.8).
                $this->warn('naturalytelser.*.sluttdato missing; row left out (NAV\'s rule)');
                continue;
            }
            $code  = $this->str($n['naturalytelse'] ?? null) ?? '';
            $label = $code === '' ? null : SykepengerLabels::naturalytelse($code);
            if ($label === null) {
                $this->warn('unknown code at naturalytelser.*.naturalytelse');
            }
            $verdi  = $this->amount($n['verdiBeloep'] ?? null, 'naturalytelser.*.verdiBeloep');
            $rows[] = [
                'type'  => $label ?? $code,
                'dato'  => $this->date($n['sluttdato'] ?? null, 'naturalytelser.*.sluttdato'),
                'verdi' => $verdi === null ? '' : $verdi . ' kr',
            ];
        }

        return ['heading' => $selvbestemt ? 'Eventuelle naturalytelser' : 'Naturalytelser', 'rows' => $rows];
    }

    /**
     * A pair with neither date is left out, as PeriodeFraTil does. Every missing date is warned: the
     * shown list needs both.
     *
     * @return list<array{fom: string, tom: string}>
     */
    private function periods(mixed $list, string $path): array
    {
        $out = [];
        foreach ($this->list($list, $path) as $p) {
            if (!is_array($p)) {
                continue;
            }
            $fom = $this->date($p['fom'] ?? null, $path . '.*.fom', true);
            $tom = $this->date($p['tom'] ?? null, $path . '.*.tom', true);
            if ($fom !== '' || $tom !== '') {
                $out[] = ['fom' => $fom, 'tom' => $tom];
            }
        }

        return $out;
    }

    /** The object at a top-level key; null when absent, or (with a warning) when not an object. @return ?array<mixed> */
    private function obj(string $key): ?array
    {
        $v = $this->d->json[$key] ?? null;
        if ($v !== null && !is_array($v)) {
            $this->warn($key . ' is not an object');

            return null;
        }

        return $v;
    }

    /** @return list<mixed> */
    private function list(mixed $v, string $path): array
    {
        if ($v !== null && !is_array($v)) {
            $this->warn($path . ' is not a list');
        }

        return is_array($v) ? array_values($v) : [];
    }


    private function warn(string $w): void
    {
        $this->warnings[] = $w;
    }
}
