<?php

declare(strict_types=1);

namespace App\Domain\Pdf;

use App\Source\RawDoc;

/**
 * Display data for the fp/svp/k9 inntektsmelding PDFs, laid out like NAV's own (FP ref §2, K9 ref §2).
 * Never throws on missing or odd data: a section is left out and a warning (path only, never a value) is added.
 */
final class ImHentView
{
    use ReadsDisplayValues;

    public const YTELSE_WORDS = [
        'FORELDREPENGER'                 => 'foreldrepenger',
        'SVANGERSKAPSPENGER'             => 'svangerskapspenger',
        'PLEIEPENGER_SYKT_BARN'          => 'pleiepenger sykt barn',
        'PLEIEPENGER_I_LIVETS_SLUTTFASE' => 'pleiepenger nærstående',
        'OPPLÆRINGSPENGER'               => 'opplæringspenger',
        'OMSORGSPENGER'                  => 'omsorgspenger',
    ];

    private const KNOWN = [
        'inntektsmeldingId', 'loepenr', 'status', 'forespoerselId', 'typeInnsending', 'ytelse', 'soekerFnr',
        'startdato', 'innsendtTid', 'avsender.systemNavn', 'avsender.systemVersjon',
        'arbeidsgiver.orgnr', 'arbeidsgiver.kontaktperson.navn', 'arbeidsgiver.kontaktperson.telefonnummer',
        'inntekt.beloep', 'inntekt.inntektsdato',
        'inntekt.endringAarsaker.*.aarsak', 'inntekt.endringAarsaker.*.fom', 'inntekt.endringAarsaker.*.tom',
        'inntekt.endringAarsaker.*.bleKjentFom',
        'refusjon.beloepPerMaaned', 'refusjon.sluttdato', 'refusjon.endringer.*.fom', 'refusjon.endringer.*.beloepPerMaaned',
        'naturalytelser.*.naturalytelse', 'naturalytelser.*.verdi', 'naturalytelser.*.verdiBeloep', 'naturalytelser.*.beloep',
        'naturalytelser.*.sluttdato', 'naturalytelser.*.fom',
    ];

    private const OMP_KNOWN = [
        'omsorgspengerInfo.harUtbetaltPliktigeDager',
        'omsorgspengerInfo.fraværHeleDagenPerioder.*.fom', 'omsorgspengerInfo.fraværHeleDagenPerioder.*.tom',
        'omsorgspengerInfo.fraevaerHeleDagenPerioder.*.fom', 'omsorgspengerInfo.fraevaerHeleDagenPerioder.*.tom',
        'omsorgspengerInfo.fravaerDelerAvDager.*.dato', 'omsorgspengerInfo.fravaerDelerAvDager.*.timer',
        'omsorgspengerInfo.fraværDelerAvDager.*.dato', 'omsorgspengerInfo.fraværDelerAvDager.*.timer',
    ];

    /** @var list<string> */
    private array $warnings = [];

    /** @var list<string> */
    private array $known = self::KNOWN;

    private function __construct(private readonly RawDoc $d, private readonly bool $k9, private readonly OrgNames $orgs) {}

    /**
     * @return array{layout: string, title: string, innsendt: string, sections: list<array{heading: ?string, blocks: list<array{label: ?string, text: ?string, bullets: list<string>}>}>, warnings: list<string>}
     */
    public static function build(RawDoc $d, string $name, OrgNames $orgs): array
    {
        return (new self($d, $d->sourceId === 'k9', $orgs))->make($name);
    }

    /** @return array{layout: string, title: string, innsendt: string, sections: list<array{heading: ?string, blocks: list<array{label: ?string, text: ?string, bullets: list<string>}>}>, warnings: list<string>} */
    private function make(string $name): array
    {
        $j      = $this->d->json;
        $word   = $this->ytelseWord();
        $innsendt = Format::innsendt($this->str($j['innsendtTid'] ?? null));
        if ($innsendt === '') {
            $this->warn('innsendtTid missing or unreadable');
        }

        $layout = $this->layout();
        $title  = match ($layout) {
            'omp-refusjonskrav'  => 'Refusjonskrav for omsorgspenger',
            'omp-inntektsmelding' => 'Inntektsmelding omsorgspenger',
            'fp-nyansatt'        => 'Refusjon for nyansatt med ' . $word,
            default              => 'Inntektsmelding ' . $word,
        };
        $sections = match ($layout) {
            'omp-refusjonskrav'   => $this->ompRefusjonskrav($name),
            'omp-inntektsmelding' => $this->ompInntektsmelding($name),
            'fp-nyansatt'         => $this->fpNyansatt($name),
            default               => $this->ordinary($name, $word),
        };
        if ($layout === 'fp-nyansatt') {
            $this->warn('fp-nyansatt layout used');
        }
        if (str_starts_with($layout, 'omp-')) {
            $this->known = array_merge(self::KNOWN, self::OMP_KNOWN);
        }

        foreach (FieldAudit::unknownPaths($j, $this->known) as $path) {
            $this->warn('unknown field ' . $path);
        }

        return [
            'layout'   => $layout,
            'title'    => $title,
            'innsendt' => $innsendt,
            'sections' => $sections,
            'warnings' => $this->warnings,
        ];
    }

    /** First match wins (K9 ref §1, FP ref §1.1). */
    private function layout(): string
    {
        $j = $this->d->json;
        if ($this->d->ytelse === 'OMSORGSPENGER') {
            $r = $j['refusjon'] ?? null;

            return is_array($r) && ($r['beloepPerMaaned'] ?? null) !== null ? 'omp-refusjonskrav' : 'omp-inntektsmelding';
        }
        $inntekt = $j['inntekt'] ?? null;
        if (!$this->k9 && ($j['typeInnsending'] ?? null) === 'ARBEIDSGIVER_INITIERT' && (!is_array($inntekt) || ($inntekt['inntektsdato'] ?? null) === null)) {
            return 'fp-nyansatt';
        }

        return 'inntektsmelding';
    }

    /** @return list<array{heading: ?string, blocks: list<array{label: ?string, text: ?string, bullets: list<string>}>}> */
    private function ordinary(string $name, string $word): array
    {
        return $this->compact([
            $this->personSection($name),
            $this->startSection($word),
            $this->inntektSection(),
            $this->refusjonSection(),
            $this->naturalytelseSection(),
        ]);
    }

    /** @return list<array{heading: ?string, blocks: list<array{label: ?string, text: ?string, bullets: list<string>}>}> */
    private function fpNyansatt(string $name): array
    {
        return $this->compact([
            $this->personSection($name),
            $this->startSection('refusjon'),
            $this->refusjonSection('Refusjon i perioden'),
        ]);
    }

    /** @return list<array{heading: ?string, blocks: list<array{label: ?string, text: ?string, bullets: list<string>}>}> */
    private function ompRefusjonskrav(string $name): array
    {
        $year = substr($this->str($this->d->json['startdato'] ?? null) ?? '', 0, 4);
        $om   = null;
        if (preg_match('/^\d{4}$/', $year) === 1) {
            $om = ['heading' => 'Om refusjon', 'blocks' => [
                $this->block('Utbetaler dere lønn under fraværet, og krever refusjon?', 'Ja'),
                $this->block('Hvilket år søker dere refusjon for?', $year),
            ]];
        } else {
            $this->warn('startdato missing or unreadable');
        }
        $info    = $this->ompInfo();
        $omp     = null;
        if ($info !== null) {
            $omp = ['heading' => 'Omsorgspenger', 'blocks' => array_merge(
                [$this->block('Har dere dekket de 10 første omsorgsdagene i år?', $this->yesNo($info['harUtbetaltPliktigeDager'] ?? null))],
                $this->ompDays($info, true),
            )];
        }

        return $this->compact([
            $om,
            $this->personSection($name, 'Arbeidsgiver og den ansatte'),
            $omp,
            $this->ompInntekt('Beregnet månedslønn og refusjonskrav', 'Beregnet månedslønn og refusjonskrav'),
        ]);
    }

    /** @return list<array{heading: ?string, blocks: list<array{label: ?string, text: ?string, bullets: list<string>}>}> */
    private function ompInntektsmelding(string $name): array
    {
        $info   = $this->ompInfo();
        $blocks = $info === null ? [] : $this->ompDays($info, false);
        $blocks[] = $this->block('Har dere utbetalt lønn for dette fraværet?', 'Nei');

        return $this->compact([
            $this->personSection($name, 'Arbeidsgiver og den ansatte'),
            ['heading' => 'Om fraværet', 'blocks' => $blocks],
            $this->ompInntekt('Månedslønn', 'Beregnet månedslønn'),
        ]);
    }

    /** Never answers Nei when unknown: a non-bool leaves the answer empty and warns. */
    private function yesNo(mixed $v): ?string
    {
        if (!is_bool($v)) {
            $this->warn('omsorgspengerInfo.harUtbetaltPliktigeDager missing or not a boolean');

            return null;
        }

        return $v ? 'Ja' : 'Nei';
    }

    /** @return ?array<mixed> */
    private function ompInfo(): ?array
    {
        $info = $this->d->json['omsorgspengerInfo'] ?? null;
        if (!is_array($info)) {
            $this->warn('omsorgspengerInfo missing');

            return null;
        }

        return $info;
    }

    /**
     * Hele-dagen and delvis-dagen blocks. The refusjonskrav shows both; the inntektsmelding only the periods.
     *
     * @param array<mixed> $info
     * @return list<array{label: ?string, text: ?string, bullets: list<string>}>
     */
    private function ompDays(array $info, bool $withDelvis): array
    {
        $hele  = [];
        $given = false; // entries present, even if none is readable: then never "Ingen dager ..."
        foreach ($this->list($info['fraværHeleDagenPerioder'] ?? $info['fraevaerHeleDagenPerioder'] ?? null) as $p) {
            if (!is_array($p)) {
                continue;
            }
            $given = true;
            $hele[] = $this->joined(' - ', [
                $this->date($p['fom'] ?? null, 'omsorgspengerInfo.fraværHeleDagenPerioder.*.fom', true),
                $this->date($p['tom'] ?? null, 'omsorgspengerInfo.fraværHeleDagenPerioder.*.tom', true),
            ]);
        }
        $label  = $withDelvis ? 'Dager med fravær hele dagen' : 'Dager med oppgitt fravær';
        $blocks = [$this->daysBlock($label, 'Ingen dager med fravær hele dagen', $hele, $given)];
        if (!$withDelvis) {
            return $blocks;
        }
        $delvis = [];
        $given  = false;
        foreach ($this->list($info['fravaerDelerAvDager'] ?? $info['fraværDelerAvDager'] ?? null) as $d) {
            if (!is_array($d)) {
                continue;
            }
            $given    = true;
            $delvis[] = $this->joined(', ', [
                $this->date($d['dato'] ?? null, 'omsorgspengerInfo.fravaerDelerAvDager.*.dato', true),
                $this->timer($d['timer'] ?? null),
            ]);
        }
        $blocks[] = $this->daysBlock('Dager med fravær bare deler av dagen', 'Ingen dager med fravær bare deler av dagen', $delvis, $given);

        return $blocks;
    }

    /** "3,5 timer"; '' (warned) when missing; a non-number is printed as it is, warned. */
    private function timer(mixed $timer): string
    {
        $path = 'omsorgspengerInfo.fravaerDelerAvDager.*.timer';
        if ($this->str($timer) === null) {
            $this->warn($path . ' missing');

            return '';
        }
        $num = Format::number($timer);
        if ($num === null) {
            $this->warn($path . ' is not a number');
        }

        return ($num ?? (string) $this->str($timer)) . ' timer';
    }

    /** @param list<string> $parts the non-empty ones joined, so a missing part leaves no dangling separator */
    private function joined(string $sep, array $parts): string
    {
        return implode($sep, array_filter($parts, static fn (string $p): bool => $p !== ''));
    }

    /**
     * @param list<string> $bullets
     * @return array{label: ?string, text: ?string, bullets: list<string>}
     */
    private function daysBlock(string $label, string $none, array $bullets, bool $given): array
    {
        $bullets = array_values(array_filter($bullets, static fn (string $b): bool => $b !== ''));
        if ($bullets !== []) {
            return $this->block($label, null, $bullets);
        }

        // Entries were given but none could be read (warned): the label alone, never "Ingen ...".
        return $given ? $this->block($label, null) : $this->block($label, $none);
    }

    /** @return ?array{heading: ?string, blocks: list<array{label: ?string, text: ?string, bullets: list<string>}>} */
    private function ompInntekt(string $heading, string $label): ?array
    {
        $inntekt = $this->d->json['inntekt'] ?? null;
        $amount  = is_array($inntekt) ? $this->amount($inntekt['beloep'] ?? null, 'inntekt.beloep') : null;
        if ($amount === null) {
            $this->warn('inntekt missing');

            return null;
        }
        $blocks = [$this->block($label, $amount . ' kr')];
        $bullets = [];
        foreach ($this->list($inntekt['endringAarsaker'] ?? null) as $a) {
            if (is_array($a)) {
                $bullets[] = $this->aarsakText($a);
            }
        }
        if ($bullets !== []) {
            $blocks[] = $this->block('Årsaker til endring av inntekt', null, $bullets);
        }

        return ['heading' => $heading, 'blocks' => $blocks];
    }

    /** @return list<mixed> */
    private function list(mixed $v): array
    {
        return is_array($v) ? array_values($v) : [];
    }

    /**
     * @param list<?array{heading: ?string, blocks: list<array{label: ?string, text: ?string, bullets: list<string>}>}> $sections
     * @return list<array{heading: ?string, blocks: list<array{label: ?string, text: ?string, bullets: list<string>}>}>
     */
    private function compact(array $sections): array
    {
        return array_values(array_filter($sections, static fn ($s) => $s !== null));
    }

    private function ytelseWord(): string
    {
        $y = $this->d->ytelse;
        if (isset(self::YTELSE_WORDS[$y])) {
            return self::YTELSE_WORDS[$y];
        }
        $this->warn('unknown ytelse');

        return mb_strtolower(str_replace('_', ' ', $y));
    }

    /** @return array{heading: ?string, blocks: list<array{label: ?string, text: ?string, bullets: list<string>}>} */
    private function personSection(string $name, ?string $heading = null): array
    {
        $j     = $this->d->json;
        $orgnr = $this->str($j['arbeidsgiver']['orgnr'] ?? null) ?? '';
        $navn  = $orgnr === '' ? null : $this->orgs->name($orgnr);
        if ($orgnr === '') {
            $this->warn('arbeidsgiver.orgnr missing');
        } elseif ($navn === null) {
            $this->warn('no virksomhetsnavn for arbeidsgiver.orgnr: the org number is not in ORG_NAMES');
        }
        $arbeidsgiver = implode(', ', array_filter([$navn, $orgnr === '' ? null : 'org.nr. ' . $orgnr], static fn ($v) => $v !== null));
        $blocks = ['arbeidsgiver' => $this->block('Arbeidsgiver', $arbeidsgiver === '' ? null : $arbeidsgiver)];

        $fnr = $this->str($j['soekerFnr'] ?? null) ?? $this->d->fnr;
        $ansatt = $this->block('Den ansatte', mb_strtoupper($name) . ', f.nr. ' . Format::fnr($fnr));

        $kp = $j['arbeidsgiver']['kontaktperson'] ?? null;
        $kontakt = null;
        if (is_array($kp)) {
            $text = implode(', ', array_filter([
                $this->str($kp['navn'] ?? null),
                ($tlf = $this->str($kp['telefonnummer'] ?? null)) === null ? null : 'tlf. ' . $tlf,
            ], static fn ($v) => $v !== null && $v !== ''));
            $kontakt = $text === '' ? null : $this->block('Kontaktperson fra bedriften', $text);
        }
        if ($kontakt === null) {
            $this->warn('arbeidsgiver.kontaktperson missing');
        }

        $ordered = $this->k9 ? [$blocks['arbeidsgiver'], $kontakt, $ansatt] : [$blocks['arbeidsgiver'], $ansatt, $kontakt];

        return ['heading' => $heading, 'blocks' => array_values(array_filter($ordered, static fn ($b) => $b !== null && $b['text'] !== null))];
    }

    /** @return ?array{heading: ?string, blocks: list<array{label: ?string, text: ?string, bullets: list<string>}>} */
    private function startSection(string $word): ?array
    {
        $iso  = $this->str($this->d->json['startdato'] ?? null);
        $text = Format::longDate($iso);
        if ($text === '') {
            $this->warn('startdato missing or unreadable');

            return null;
        }

        return ['heading' => 'Første dag med ' . $word, 'blocks' => [$this->block(null, $text)]];
    }

    /** @return ?array{heading: ?string, blocks: list<array{label: ?string, text: ?string, bullets: list<string>}>} */
    private function inntektSection(): ?array
    {
        $inntekt = $this->d->json['inntekt'] ?? null;
        if (!is_array($inntekt)) {
            $this->warn('inntekt missing');

            return null;
        }
        $amount = $this->amount($inntekt['beloep'] ?? null, 'inntekt.beloep');
        if ($amount === null) {
            $this->warn('inntekt.beloep missing');

            return null;
        }
        $bullets = [];
        $list    = $inntekt['endringAarsaker'] ?? [];
        foreach (is_array($list) ? $list : [] as $a) {
            if (is_array($a)) {
                $bullets[] = $this->aarsakText($a);
            }
        }
        if ($bullets === []) {
            return ['heading' => 'Beregnet månedslønn', 'blocks' => [$this->block(null, $amount . ' kr')]];
        }

        return ['heading' => 'Beregnet månedslønn', 'blocks' => [
            $this->block(null, 'Endret til: ' . $amount . ' kr'),
            $this->block('Hva er årsaken til endringen?', null, $bullets),
        ]];
    }

    /** @param array<mixed> $a */
    private function aarsakText(array $a): string
    {
        $code  = $this->str($a['aarsak'] ?? null) ?? '';
        $label = $code === '' ? null : ImHentLabels::aarsak($code);
        if ($label === null) {
            $this->warn('unknown code at inntekt.endringAarsaker.*.aarsak');
            $label = $code;
        }
        $fom  = $this->date($a['fom'] ?? null, 'inntekt.endringAarsaker.*.fom');
        $tom  = $this->date($a['tom'] ?? null, 'inntekt.endringAarsaker.*.tom');
        $kjent = $this->date($a['bleKjentFom'] ?? null, 'inntekt.endringAarsaker.*.bleKjentFom');
        if ($fom !== '' && $tom !== '') {
            return $label . ': ' . $fom . ' - ' . $tom;
        }
        if ($fom === '') {
            return $label;
        }
        $text = $label . ': fra og med ' . $fom;
        if ($kjent !== '') {
            $text .= ', ble kjent fra ' . ($this->k9 ? '' : 'og med ') . $kjent;
        }

        return $text;
    }

    /** @return ?array{heading: ?string, blocks: list<array{label: ?string, text: ?string, bullets: list<string>}>} */
    private function refusjonSection(string $heading = 'Utbetaling og refusjon'): ?array
    {
        $r = $this->d->json['refusjon'] ?? null;
        if (!is_array($r)) {
            $this->warn('refusjon missing');

            return null;
        }
        $question = 'Betaler dere den ansatte lønn under fraværet og krever refusjon?';
        $rows     = $this->refusjonRows($r);
        if ($rows === [] && ($r['beloepPerMaaned'] ?? null) !== null) {
            // A claim exists but no row could be built (startdato missing): never answer "Nei".
            $this->warn('startdato missing; refusjon start row not built');
            $rows = [['fom' => '', 'beloep' => $r['beloepPerMaaned'], 'path' => 'refusjon.beloepPerMaaned']];
        }
        if ($rows === []) {
            return ['heading' => $heading, 'blocks' => [$this->block($question, 'Nei')]];
        }
        $label = 'Refusjonsbeløp dere krever per måned';
        if (count($rows) === 1) {
            return ['heading' => $heading, 'blocks' => [
                $this->block($question, 'Ja, likt beløp i hele perioden'),
                $this->block($label, $this->kr($rows[0]['beloep'], $rows[0]['path'])),
            ]];
        }
        $bullets = [];
        foreach ($rows as $row) {
            $kr        = $this->kr($row['beloep'], $row['path']);
            $bullets[] = 'Fra og med ' . $this->date($row['fom'], 'refusjon.endringer.*.fom') . ($kr === '' ? '' : ': ' . $kr);
        }

        return ['heading' => $heading, 'blocks' => [
            $this->block($question, 'Ja, men kun deler av perioden eller varierende beløp'),
            $this->block($label, null, $bullets),
        ]];
    }

    /**
     * NAV's list of refusjon rows, sorted by fom (design part 2, "Data").
     *
     * @param array<mixed> $r
     * @return list<array{fom: string, beloep: mixed, path: string}> path: where beloep came from, for warnings
     */
    private function refusjonRows(array $r): array
    {
        if (($r['beloepPerMaaned'] ?? null) === null) {
            return [];
        }
        $rows = [];
        if (!$this->k9) {
            // fp leaves out the first row (FP ref §2.6).
            $start = $this->str($this->d->json['startdato'] ?? null);
            if ($start === null) {
                $this->warn('startdato missing, refusjon start row left out');
            } else {
                $rows[] = ['fom' => $start, 'beloep' => $r['beloepPerMaaned'], 'path' => 'refusjon.beloepPerMaaned'];
            }
        }
        $endringer = $r['endringer'] ?? [];
        foreach (is_array($endringer) ? $endringer : [] as $e) {
            $fom = is_array($e) ? $this->str($e['fom'] ?? null) : null;
            if ($fom === null) {
                $this->warn('refusjon.endringer.*.fom missing');
                continue;
            }
            $rows[] = ['fom' => $fom, 'beloep' => $e['beloepPerMaaned'] ?? null, 'path' => 'refusjon.endringer.*.beloepPerMaaned'];
        }
        if ($this->k9 && $rows === []) {
            $start = $this->str($this->d->json['startdato'] ?? null);
            if ($start !== null) {
                $rows[] = ['fom' => $start, 'beloep' => $r['beloepPerMaaned'], 'path' => 'refusjon.beloepPerMaaned'];
            }
        }
        if ($this->k9) {
            // NAV's API appends (opphørsdato, 0) after the real stop row (opphørsdato + 1 day, 0).
            $last = end($rows);
            if ($last && (float) $last['beloep'] == 0.0 && ($next = $this->nextDay($last['fom'])) !== null) {
                foreach (array_slice($rows, 0, -1) as $row) {
                    if ((float) $row['beloep'] == 0.0 && $row['fom'] === $next) {
                        array_pop($rows);
                        break;
                    }
                }
            }
        }
        usort($rows, static fn ($a, $b) => strcmp($a['fom'], $b['fom']));

        return $rows;
    }

    /** "45 000,00 kr"; '' with a "<path> missing" warning when the amount is absent. */
    private function kr(mixed $beloep, string $path): string
    {
        $amount = $this->amount($beloep, $path);
        if ($amount === null) {
            $this->warn($path . ' missing');

            return '';
        }

        return $amount . ' kr';
    }

    private function nextDay(string $iso): ?string
    {
        try {
            return (new \DateTimeImmutable(substr($iso, 0, 10)))->modify('+1 day')->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return ?array{heading: ?string, blocks: list<array{label: ?string, text: ?string, bullets: list<string>}>} */
    private function naturalytelseSection(): ?array
    {
        $list = $this->d->json['naturalytelser'] ?? null;
        if (!is_array($list)) {
            $this->warn('naturalytelser missing');

            return null;
        }
        $question = 'Har den ansatte naturalytelser som faller bort ved fraværet?';
        $bullets  = [];
        foreach ($list as $n) {
            if (!is_array($n)) {
                continue;
            }
            $code  = $this->str($n['naturalytelse'] ?? null) ?? '';
            $label = $code === '' ? null : ImHentLabels::naturalytelse($code, $this->k9);
            if ($label === null) {
                $this->warn('unknown code at naturalytelser.*.naturalytelse');
                $label = $code;
            }
            $verdi = $this->amount($n['verdi'] ?? $n['verdiBeloep'] ?? $n['beloep'] ?? null, 'naturalytelser.*.verdi');
            $fom   = $this->date($n['sluttdato'] ?? $n['fom'] ?? null, 'naturalytelser.*.sluttdato');
            $bullets[] = $label . ($verdi === null ? '' : ', verdi ' . $verdi . ' kr') . ($fom === '' ? '' : ': fra og med ' . $fom);
        }
        if ($bullets === []) {
            return ['heading' => 'Naturalytelser', 'blocks' => [$this->block($question, 'Nei')]];
        }

        return ['heading' => 'Naturalytelser', 'blocks' => [
            $this->block($question, 'Ja'),
            $this->block('Naturalytelser som faller bort', null, $bullets),
        ]];
    }

    /**
     * @param list<string> $bullets
     * @return array{label: ?string, text: ?string, bullets: list<string>}
     */
    private function block(?string $label, ?string $text, array $bullets = []): array
    {
        return ['label' => $label, 'text' => $text, 'bullets' => $bullets];
    }


    private function warn(string $w): void
    {
        $this->warnings[] = $w;
    }
}
