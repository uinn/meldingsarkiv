<?php

declare(strict_types=1);

namespace App\Tests\Domain\Pdf;

use App\Domain\Pdf\OrgNames;
use App\Domain\InntektsmeldingPdf;
use App\Domain\Pdf\SykepengerLabels;
use App\Source\RawDoc;
use App\Tests\Support\ImFixtures;
use App\Tests\Support\PdfText;
use App\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The sykepenger inntektsmelding PDF, laid out like NAV's receipt page (SP ref §2–3). Made-up data only. */
final class SykepengerLayoutTest extends TestCase
{
    use PdfText;

    private const NAME = 'Nordmann Ola';

    private InntektsmeldingPdf $pdf;
    private RecordingLogger $log;

    protected function setUp(): void
    {
        $this->log = new RecordingLogger();
        $this->pdf = new InntektsmeldingPdf(__DIR__ . '/../../../templates', $this->log, new OrgNames(['888888888' => 'EKSEMPEL HAMAR']));
    }

    /** @param array<string,mixed> $set */
    private function html(string $fixture, array $set = []): string
    {
        return $this->pdf->htmlFor(ImFixtures::doc($fixture, $set), self::NAME);
    }

    /** @param array<string,mixed> $set */
    private function page(string $fixture, array $set = []): string
    {
        return $this->text($this->html($fixture, $set));
    }

    /** @param list<string> $parts */
    private function assertInOrder(string $text, array $parts): void
    {
        $pos = 0;
        foreach ($parts as $part) {
            $found = strpos($text, $part, $pos);
            self::assertNotFalse($found, "Missing or out of order: {$part}");
            $pos = $found + strlen($part);
        }
    }

    private function warnings(): string
    {
        return implode("\n", $this->log->warnings);
    }

    /** @param ?array<mixed> $perioder */
    private function withPerioder(RawDoc $d, ?array $perioder): RawDoc
    {
        return new RawDoc($d->sourceId, $d->docType, $d->ytelse, $d->id, $d->fnr, $d->json, $d->pdfBytes, $d->statusKey, $perioder);
    }

    public function testForespurtReceiptInOrder(): void
    {
        $t = $this->page('sp-forespurt');
        $this->assertInOrder($t, ['Innsendt: 15. januar 2026 10:30:12', 'Inntektsmelding sykepenger',
            'Kvittering - innsendt inntektsmelding', 'Den ansatte', 'Navn NORDMANN OLA', 'Fødselsnummer 010199 12345',
            'Arbeidsgiveren', 'Virksomhetsnavn EKSEMPEL HAMAR', 'Orgnr. for underenhet 888888888',
            'Innsender Kari Kontakt', 'Telefon innsender 62430000',
            'Fraværsperiode', 'Sykmelding', 'Fra 01.01.2026', 'Til 14.01.2026',
            'Bestemmende fraværsdag', 'Dato 28.12.2025', 'Arbeidsgiverperiode', 'arbeidsgiverperioden',
            'Beregnet månedslønn', "Registrert inntekt 55\u{a0}000,00 kr/måned",
            'Refusjon', 'Betaler arbeidsgiver ut full lønn til arbeidstaker i arbeidsgiverperioden? Ja',
            "Refusjonsbeløp per måned (Nav vil refundere opp til 6G av årslønn) 55\u{a0}000,00 kr/måned",
            'Naturalytelser', 'Ingen naturalytelser har falt bort']);
        self::assertStringNotContainsString('arbeidsgiverpeioden', $t);
        self::assertStringNotContainsString('kl.', $t);                     // no closing line
        self::assertStringContainsString('Bestemmende fraværsdag angir den dato som sykelønn skal beregnes utfra. Dato 28.12.2025', $t);
        self::assertStringContainsString('Arbeidsgiverperiode Arbeidsgiver er ansvarlig for å betale ut lønn til den sykmeldte under arbeidsgiverperioden. Deretter betaler Nav lønn til den syke eller refunderer bedriften. Fra 12.12.2025 Til 27.12.2025', $t);
        self::assertStringContainsString('Betaler arbeidsgiver lønn og krever refusjon under sykefraværet? Ja Refusjonsbeløp', $t);
        self::assertStringNotContainsString('Dato for endring', $t);
        self::assertStringNotContainsString('Eventuelle', $t);
        self::assertSame([], $this->log->warnings);
    }

    public function testTheFravaerBlockIsTwoColumnsWithTheBoxOnTheRight(): void
    {
        $html = $this->html('sp-forespurt');
        self::assertMatchesRegularExpression('~<table class="cols">\s*<tr>\s*<td>\s*<h2>Fraværsperiode</h2>.*?</td>\s*<td>\s*<div class="box">\s*<h2>Bestemmende fraværsdag</h2>~s', $html);
        self::assertStringContainsString('<div class="banner-bar"></div>', $html);
        self::assertStringContainsString('<h1>Inntektsmelding sykepenger</h1>', $html);
    }

    public function testSelvbestemtHasEmptyLeftColumnAndEventuelleNaturalytelser(): void
    {
        $html = $this->html('sp-selvbestemt');
        $t    = $this->text($html);
        self::assertStringNotContainsString('Fraværsperiode', $t);
        self::assertStringNotContainsString('Sykmelding', $t);
        self::assertMatchesRegularExpression('~<td>\s*</td>\s*<td>\s*<div class="box">\s*<h2>Bestemmende fraværsdag</h2>~', $html);
        $this->assertInOrder($t, ['Innsendt: 2. mars 2026 09:05:44', 'Inntektsmelding sykepenger', 'Den ansatte',
            'Bestemmende fraværsdag', 'Dato 09.02.2026', 'Arbeidsgiverperiode', 'Fra 09.02.2026', 'Til 24.02.2026',
            "Registrert inntekt 48\u{a0}250,50 kr/måned",
            'Refusjon', 'Betaler arbeidsgiver ut full lønn til arbeidstaker i arbeidsgiverperioden? Ja',
            'Betaler arbeidsgiver lønn og krever refusjon under sykefraværet? Nei',
            'Eventuelle naturalytelser', 'Type ytelse Bortfallsdato Verdi', 'Elektronisk kommunikasjon 09.02.2026 500,00 kr']);
        self::assertSame([], $this->log->warnings);
    }

    public function testSelvbestemtWithoutAgpSaysThereIsNone(): void
    {
        $t = $this->page('sp-selvbestemt', ['agp' => null]);
        self::assertStringContainsString('Arbeidsgiverperiode Det er ikke arbeidsgiverperiode.', $t);
        self::assertSame([], $this->log->warnings); // a NAV quirk, a valid state (SP ref §2.5)
        $t = $this->page('sp-selvbestemt', ['agp.perioder' => []]);
        self::assertStringContainsString('Arbeidsgiverperiode Det er ikke arbeidsgiverperiode.', $t);
    }

    public function testWithoutAgpOnlyBestemmendeFravaersdagShows(): void
    {
        $html = $this->html('sp-forespurt', ['agp' => null]);
        $t    = $this->text($html);
        self::assertStringNotContainsString('Arbeidsgiverperiode', $t);
        self::assertStringNotContainsString('Fraværsperiode', $t);
        self::assertStringNotContainsString('Sykmelding', $t);
        self::assertStringNotContainsString('class="box"', $html);
        self::assertStringContainsString('Bestemmende fraværsdag Bestemmende fraværsdag angir den dato som sykelønn skal beregnes utfra. Dato 28.12.2025', $t);
        // refusjon is set, so the Refusjon section and its full-lønn question stay.
        self::assertStringContainsString('arbeidsgiverperioden? Ja', $t);
        self::assertSame([], $this->log->warnings); // NAV's own rule hides it: a valid state, no warning
    }

    public function testForespurtWithoutAgpAndRefusjonHidesRefusjon(): void
    {
        $t = $this->page('sp-forespurt', ['agp' => null, 'refusjon' => null]);
        self::assertStringNotContainsString('Refusjon', $t);
        self::assertStringNotContainsString('krever refusjon', $t);
        self::assertStringContainsString('Naturalytelser Ingen naturalytelser har falt bort', $t);
        self::assertSame([], $this->log->warnings);
    }

    public function testForespurtWithoutRefusjonButWithAgpAnswersNei(): void
    {
        $t = $this->page('sp-forespurt', ['refusjon' => null]);
        self::assertStringContainsString('arbeidsgiverperioden? Ja Betaler arbeidsgiver lønn og krever refusjon under sykefraværet? Nei', $t);
        self::assertStringNotContainsString('Refusjonsbeløp', $t);
        self::assertSame([], $this->log->warnings);
    }

    public function testForespurtWithoutInntektHidesInntektAndNaturalytelser(): void
    {
        $t = $this->page('sp-forespurt', ['inntekt' => null]);
        self::assertStringNotContainsString('Bestemmende fraværsdag', $t);
        self::assertStringNotContainsString('Beregnet månedslønn', $t);
        self::assertStringNotContainsString('Naturalytelser', $t);
        self::assertStringContainsString('Arbeidsgiverperiode', $t);
        self::assertSame([], $this->log->warnings);
    }

    public function testReducedPayInAgp(): void
    {
        $t = $this->page('sp-forespurt', ['agp.redusertLoennIAgp' => ['beloep' => 0, 'begrunnelse' => 'ArbeidOpphoert']]);
        self::assertStringContainsString('Betaler arbeidsgiver ut full lønn til arbeidstaker i arbeidsgiverperioden? Nei Utbetalt under arbeidsgiverperiode 0,00 kr Begrunnelse for ingen eller redusert utbetaling Arbeidsforholdet er avsluttet', $t);

        $t = $this->page('sp-forespurt', ['agp.redusertLoennIAgp' => ['beloep' => 12345.6, 'begrunnelse' => 'LovligFravaer']]);
        self::assertStringContainsString("Utbetalt under arbeidsgiverperiode 12\u{a0}345,60 kr Begrunnelse for ingen eller redusert utbetaling Lovlig fravær uten lønn", $t);
        self::assertSame('Lovlig fravær uten lønn', SykepengerLabels::begrunnelse('LovligFravaer'));
        self::assertSame('Arbeidsgiverperioden er helt eller delvis gjennomført hos tidligere virksomhet', SykepengerLabels::begrunnelse('TidligereVirksomhet'));
        self::assertSame([], $this->log->warnings);
    }

    public function testUnknownBegrunnelseIsPrintedAsTheCodeAndWarned(): void
    {
        $t = $this->page('sp-forespurt', ['agp.redusertLoennIAgp' => ['beloep' => 0, 'begrunnelse' => 'NyBegrunnelse']]);
        self::assertStringContainsString('Begrunnelse for ingen eller redusert utbetaling NyBegrunnelse', $t);
        self::assertStringContainsString('agp.redusertLoennIAgp.begrunnelse', $this->warnings());
        self::assertStringNotContainsString('NyBegrunnelse', $this->warnings());
    }

    public function testRefusjonEndringerBeforeBestemmendeFravaersdagAreDropped(): void
    {
        $t = $this->page('sp-forespurt', ['refusjon.endringer' => [
            ['beloep' => 20000, 'startdato' => '2025-12-01'],
            ['beloep' => 30000, 'startdato' => '2025-12-28'],
            ['beloep' => 0, 'startdato' => '2026-02-01'],
        ]]);
        self::assertStringContainsString("Dato for endring Endret refusjonsbeløp 28.12.2025 30\u{a0}000,00 01.02.2026 0,00", $t);
        self::assertStringNotContainsString('01.12.2025', $t);
        self::assertStringNotContainsString("30\u{a0}000,00 kr", $t);       // no "kr" in the table
        self::assertStringContainsString('01.02.2026 0,00 Naturalytelser', $t);

        $t = $this->page('sp-forespurt', ['refusjon.endringer' => [['beloep' => 20000, 'startdato' => '2025-12-01']]]);
        self::assertStringNotContainsString('Dato for endring', $t);
    }

    public function testRefusjonEndringerAreAllKeptWithoutInntekt(): void
    {
        $t = $this->page('sp-forespurt', ['inntekt' => null, 'refusjon.endringer' => [['beloep' => 20000, 'startdato' => '2025-12-01']]]);
        self::assertStringContainsString("Dato for endring Endret refusjonsbeløp 01.12.2025 20\u{a0}000,00", $t);
    }

    public function testEndringsaarsakDetails(): void
    {
        $t = $this->page('sp-forespurt', ['inntekt.endringAarsaker' => [
            ['aarsak' => 'Tariffendring', 'gjelderFra' => '2025-09-01', 'bleKjent' => '2025-12-01'],
            ['aarsak' => 'Ferie', 'ferier' => [['fom' => '2025-07-01', 'tom' => '2025-07-21'], ['fom' => '2025-10-06', 'tom' => '2025-10-10']]],
            ['aarsak' => 'VarigLoennsendring', 'gjelderFra' => '2025-11-01'],
            ['aarsak' => 'NyStillingsprosent', 'gjelderFra' => '2025-08-01'],
            ['aarsak' => 'Sykefravaer', 'sykefravaer' => [['fom' => '2025-06-02', 'tom' => '2025-06-06']]],
            ['aarsak' => 'Feilregistrert'],
            ['aarsak' => 'Ferietrekk'],
        ]]);
        $this->assertInOrder($t, [
            "Registrert inntekt 55\u{a0}000,00 kr/måned",
            'Endret med årsak Tariffendring Tariffendring gjelder fra: 01.09.2025 Dato tariffendring ble kjent: 01.12.2025',
            'Endret med årsak Ferie Ferie fra 01.07.2025 Ferie til 21.07.2025 Ferie fra 06.10.2025 Ferie til 10.10.2025',
            'Endret med årsak Varig lønnsendring Varig lønnsendringsdato 01.11.2025',
            'Endret med årsak Ny stillingsprosent Ny stillingsprosent fra 01.08.2025',
            'Endret med årsak Sykefravær Sykefravær fra 02.06.2025 Sykefravær til 06.06.2025',
            'Endret med årsak Mangelfull eller uriktig rapportering til a-ordningen',
            'Endret med årsak Ferietrekk/Utbetaling av feriepenger',
            'Refusjon',
        ]);
        self::assertSame([], $this->log->warnings);
    }

    public function testFlereArbeidsforholdTable(): void
    {
        $t = $this->page('sp-forespurt', ['flereArbeidsforhold' => [
            'harLikLoenn' => false, 'erSykmeldtFraAlle' => false,
            'arbeidsforhold' => [
                ['inkludertISykefravaer' => true, 'yrkesbeskrivelse' => 'Lektor', 'inntekt' => 30000, 'stillingsprosent' => 37.5],
                ['inkludertISykefravaer' => false, 'yrkesbeskrivelse' => 'Sensor', 'inntekt' => 12000.5, 'stillingsprosent' => 20],
            ],
        ]]);
        $this->assertInOrder($t, ["Registrert inntekt 55\u{a0}000,00 kr/måned",
            "Syk Yrkestittel Månedslønn Stillingsprosent Ja Lektor 30\u{a0}000,00 37,5 % Nei Sensor 12\u{a0}000,50 20 %",
            'Refusjon']);
        self::assertStringNotContainsString("30\u{a0}000,00 kr", $t);
        self::assertSame([], $this->log->warnings);
        self::assertStringNotContainsString('Yrkestittel', $this->page('sp-forespurt'));
    }

    public function testNaturalytelserTableUsesNavsLabels(): void
    {
        $t = $this->page('sp-forespurt', ['naturalytelser' => [
            ['naturalytelse' => 'YRKEBILTJENESTLIGBEHOVKILOMETER', 'verdiBeloep' => 1500, 'sluttdato' => '2026-01-01'],
            ['naturalytelse' => 'KOSTDOEGN', 'verdiBeloep' => 0, 'sluttdato' => '2026-01-02'],
        ]]);
        self::assertStringContainsString("Naturalytelser Type ytelse Bortfallsdato Verdi Yrkesbil tjenestebehov kilometer 01.01.2026 1\u{a0}500,00 kr Kost (døgn) 02.01.2026 0,00 kr", $t);
        self::assertStringNotContainsString('Ingen naturalytelser', $t);
    }

    public function testForespurtListsOnlyNaturalytelserWithASluttdato(): void
    {
        $rows = [['naturalytelse' => 'BIL', 'verdiBeloep' => 100, 'sluttdato' => null]];
        self::assertStringContainsString('Naturalytelser Ingen naturalytelser har falt bort', $this->page('sp-forespurt', ['naturalytelser' => $rows]));
        self::assertStringContainsString('naturalytelser.*.sluttdato', $this->warnings());
        self::assertStringContainsString('Eventuelle naturalytelser Type ytelse Bortfallsdato Verdi Bil 100,00 kr', $this->page('sp-selvbestemt', ['naturalytelser' => $rows]));
    }

    public function testEmptySykmeldingsperioderRendersWithoutSykmelding(): void
    {
        $html = $this->pdf->htmlFor($this->withPerioder(ImFixtures::doc('sp-forespurt'), []), self::NAME);
        $t    = $this->text($html);
        self::assertStringNotContainsString('Sykmelding', $t);
        self::assertStringNotContainsString('Fraværsperiode', $t);
        self::assertMatchesRegularExpression('~<td>\s*</td>\s*<td>\s*<div class="box">~', $html);
        self::assertStringContainsString('Arbeidsgiverperiode', $t);
        self::assertSame([], $this->log->warnings); // the source has already warned
    }

    public function testForespurtWithoutLookedUpSykmeldingsperioderWarns(): void
    {
        $t = $this->text($this->pdf->htmlFor($this->withPerioder(ImFixtures::doc('sp-forespurt'), null), self::NAME));
        self::assertStringNotContainsString('Sykmelding', $t);
        self::assertStringContainsString('sykmeldingsperioder', $this->warnings());
    }

    public function testSeveralSykmeldingsperioderStack(): void
    {
        $doc = $this->withPerioder(ImFixtures::doc('sp-forespurt'), [['fom' => '2026-01-01', 'tom' => '2026-01-14'], ['fom' => '2026-01-15', 'tom' => '2026-01-31']]);
        $t   = $this->text($this->pdf->htmlFor($doc, self::NAME));
        self::assertStringContainsString('Sykmelding Fra 01.01.2026 Til 14.01.2026 Fra 15.01.2026 Til 31.01.2026', $t);
    }

    public function testForespurtEksternGetsTheFullReceipt(): void
    {
        self::assertSame($this->page('sp-forespurt'), $this->page('sp-forespurt', ['typeInnsending' => 'FORESPURT_EKSTERN']));
        self::assertSame([], $this->log->warnings);
    }

    public function testUnknownTypeInnsendingUsesForespurtRulesAndWarns(): void
    {
        foreach (['NY_TYPE', null] as $type) {
            $this->log->warnings = [];
            self::assertSame($this->page('sp-forespurt'), $this->page('sp-forespurt', ['typeInnsending' => $type]));
            self::assertStringContainsString('typeInnsending', $this->warnings());
            self::assertStringNotContainsString('NY_TYPE', $this->warnings());
        }
    }

    public function testOrgnrNotInMapLeavesVirksomhetsnavnEmptyAndWarns(): void
    {
        $t = $this->page('sp-forespurt', ['arbeidsgiver.orgnr' => '999999999']);
        self::assertStringContainsString('Virksomhetsnavn Orgnr. for underenhet 999999999', $t);
        self::assertStringContainsString('arbeidsgiver.orgnr', $this->warnings());
        self::assertStringContainsString('ORG_NAMES', $this->warnings());
        self::assertStringNotContainsString('999999999', $this->warnings());
    }

    public function testUnknownFieldsWarnedByPath(): void
    {
        $t = $this->page('sp-forespurt', [
            'nyttFelt'                => 'hemmelig',
            'agp.nyttAgpFelt'         => 'hemmelig2',
            'inntekt.endringAarsaker' => [['aarsak' => 'NyKode', 'estimertBonus' => 12000]],
            'naturalytelser'          => [['naturalytelse' => 'NY_YTELSE', 'verdiBeloep' => 1, 'sluttdato' => '2026-01-01']],
        ]);
        self::assertStringContainsString('Endret med årsak NyKode', $t);
        self::assertStringContainsString('NY_YTELSE', $t);
        $all = $this->warnings();
        foreach (['nyttFelt', 'agp.nyttAgpFelt', 'inntekt.endringAarsaker.*.estimertBonus', 'inntekt.endringAarsaker.*.aarsak', 'naturalytelser.*.naturalytelse'] as $path) {
            self::assertStringContainsString($path, $all);
        }
        foreach (['hemmelig', 'NyKode', 'NY_YTELSE', '12000'] as $value) {
            self::assertStringNotContainsString($value, $all);
        }
        self::assertStringStartsWith('sykepenger inntektsmelding im-sp-1: ', $this->log->warnings[0]);
    }

    public function testKnownFieldsTheReceiptDoesNotShowAreNotWarned(): void
    {
        $this->page('sp-forespurt', [
            'valideringsfeil'         => ['feilkode' => 'INNTEKT_AVVIKER_FRA_A_ORDNINGEN', 'feilmelding' => 'x'],
            'agp.egenmeldinger'       => [['fom' => '2025-12-10', 'tom' => '2025-12-11']],
            'refusjon.sluttdato'      => '2026-03-31',
            'flereArbeidsforhold'     => ['harLikLoenn' => true, 'erSykmeldtFraAlle' => true, 'arbeidsforhold' => []],
        ]);
        self::assertSame([], $this->log->warnings);
    }

    /** @return iterable<string, array{string, array<string,mixed>, string}> */
    public static function missingObjects(): iterable
    {
        yield 'sp-selvbestemt inntekt' => ['sp-selvbestemt', ['inntekt' => null], 'inntekt']; // selvbestemt always shows it
        foreach (['sp-forespurt', 'sp-selvbestemt'] as $f) {
            yield "$f arbeidsgiver" => [$f, ['arbeidsgiver' => null], 'arbeidsgiver'];
            yield "$f agp.perioder" => [$f, ['agp.perioder' => null], 'agp.perioder'];
            yield "$f naturalytelser" => [$f, ['naturalytelser' => null], 'naturalytelser'];
            yield "$f inntekt.beloep" => [$f, ['inntekt.beloep' => null], 'inntekt.beloep'];
            yield "$f inntekt.inntektsdato" => [$f, ['inntekt.inntektsdato' => null], 'inntekt.inntektsdato'];
            yield "$f innsendtTid" => [$f, ['innsendtTid' => 'garbage'], 'innsendtTid'];
            yield "$f odd types" => [$f, ['agp' => 'x', 'inntekt.endringAarsaker' => 'x', 'refusjon' => ['beloepPerMaaned' => 'abc', 'endringer' => 'x']], 'agp'];
        }
        yield 'forespurt refusjon.beloepPerMaaned' => ['sp-forespurt', ['refusjon.beloepPerMaaned' => null], 'refusjon.beloepPerMaaned'];
    }

    /** @param array<string,mixed> $set */
    #[DataProvider('missingObjects')]
    public function testMissingObjectsDoNotThrow(string $fixture, array $set, string $path): void
    {
        $pdf = $this->pdf->render(ImFixtures::doc($fixture, $set), self::NAME);
        self::assertStringStartsWith('%PDF-', $pdf);
        self::assertTrue((bool) array_filter($this->log->warnings, static fn ($w) => str_contains($w, $path)), "No warning naming {$path}: " . $this->warnings());
    }

    /** States where NAV's own show/hide rule hides a section (SP ref §2.0, §2.5): valid, so no warning. */
    public static function validNavStates(): iterable
    {
        yield 'forespurt agp null (forlengelse)' => ['sp-forespurt', ['agp' => null]];
        yield 'forespurt inntekt null' => ['sp-forespurt', ['inntekt' => null]];
        yield 'forespurt refusjon null' => ['sp-forespurt', ['refusjon' => null]];
        yield 'forespurt agp and refusjon null' => ['sp-forespurt', ['agp' => null, 'refusjon' => null]];
        yield 'forespurt agp and inntekt null' => ['sp-forespurt', ['agp' => null, 'inntekt' => null]];
        yield 'forespurt only agp' => ['sp-forespurt', ['inntekt' => null, 'refusjon' => null]];
        yield 'selvbestemt agp null' => ['sp-selvbestemt', ['agp' => null]];
    }

    /** @param array<string,mixed> $set */
    #[DataProvider('validNavStates')]
    public function testValidNavStatesRenderWithoutWarnings(string $fixture, array $set): void
    {
        $pdf = $this->pdf->render(ImFixtures::doc($fixture, $set), self::NAME);
        self::assertStringStartsWith('%PDF-', $pdf);
        self::assertSame([], $this->log->warnings);
    }

    public function testMissingObjectsLeaveTheirPartsOut(): void
    {
        $t = $this->page('sp-forespurt', ['arbeidsgiver' => null]);
        self::assertStringContainsString('Arbeidsgiveren Virksomhetsnavn Orgnr. for underenhet Innsender Telefon innsender', $t);
        $t = $this->page('sp-forespurt', ['naturalytelser' => null]);
        self::assertStringNotContainsString('Naturalytelser', $t);
        self::assertStringNotContainsString('Ingen naturalytelser', $t);
        $t = $this->page('sp-forespurt', ['refusjon.beloepPerMaaned' => null]);
        self::assertStringNotContainsString('sykefraværet? Nei', $t); // a claim with no amount is never answered Nei
        $t = $this->page('sp-forespurt', ['innsendtTid' => 'garbage']);
        self::assertStringNotContainsString('Innsendt:', $t);
        $t = $this->page('sp-forespurt', ['inntekt.beloep' => 'abc']);
        self::assertStringContainsString('Registrert inntekt abc kr/måned', $t);
    }

    public function testInnsendtTidShapes(): void
    {
        foreach (['2026-01-15T10:30:12', '2026-01-15T10:30:12.12', '2026-01-15T10:30:12+01:00'] as $tid) {
            self::assertStringContainsString('Innsendt: 15. januar 2026 10:30:12', $this->page('sp-forespurt', ['innsendtTid' => $tid]));
        }
    }

    public function testHtmlIsEscaped(): void
    {
        $html = $this->pdf->htmlFor(ImFixtures::doc('sp-forespurt', [
            'arbeidsgiver.kontaktinformasjon' => 'Ærlig & Sønn <AS>',
            'arbeidsgiver.tlf'                => '"62" <b>',
        ]), '<b>Áilu Ŋ</b>');
        self::assertStringContainsString('Ærlig &amp; Sønn &lt;AS&gt;', $html);
        self::assertStringContainsString('&quot;62&quot; &lt;b&gt;', $html);
        self::assertStringContainsString('&lt;B&gt;ÁILU Ŋ&lt;/B&gt;', $html);
        self::assertStringNotContainsString('<AS>', $html);
        self::assertStringNotContainsString('<b>', $html);
    }

    public function testSectionsAreKeptTogether(): void
    {
        $html = $this->html('sp-forespurt');
        self::assertGreaterThanOrEqual(5, substr_count($html, 'class="keep"'));
    }

    public function testRenderMakesAPdfWithNorwegianLettersAndPageNumbers(): void
    {
        $pdf = $this->pdf->render(ImFixtures::doc('sp-forespurt'), 'Ærlig Østby Åse');
        self::assertStringStartsWith('%PDF-', $pdf);
        if (trim((string) shell_exec('command -v pdftotext')) === '') {
            self::markTestSkipped('pdftotext not installed');
        }
        $f = tempnam(sys_get_temp_dir(), 'imsp');
        try {
            file_put_contents($f, $pdf);
            $text = (string) shell_exec('pdftotext -layout ' . escapeshellarg($f) . ' -');
        } finally {
            unlink($f);
        }
        self::assertStringContainsString('Kvittering - innsendt inntektsmelding', $text);
        self::assertStringContainsString('ÆRLIG ØSTBY ÅSE', $text);
        self::assertStringContainsString('Side 1 av 1', $text);
    }

    public function testColumnsHaveAGutterSoALongVirksomhetsnavnDoesNotRunIntoTheOrgnr(): void
    {
        if (trim((string) shell_exec('command -v pdftotext')) === '') {
            self::markTestSkipped('pdftotext not installed');
        }
        $f = tempnam(sys_get_temp_dir(), 'imsp');
        try {
            file_put_contents($f, $this->pdf->render(ImFixtures::doc('sp-forespurt'), 'Ola Nordmann'));
            $words = (string) shell_exec('pdftotext -bbox ' . escapeshellarg($f) . ' -');
        } finally {
            unlink($f);
        }
        // The fixture's virksomhetsnavn ends in "HAMAR"; the orgnr starts the next column.
        self::assertSame(1, preg_match('~xMax="([\d.]+)"[^>]*>HAMAR<~', $words, $name));
        self::assertSame(1, preg_match('~xMin="([\d.]+)"[^>]*>888888888<~', $words, $orgnr));
        self::assertGreaterThanOrEqual(4.0, (float) $orgnr[1] - (float) $name[1], 'at least ~1.5mm between the columns');
    }

    /** @return list<array{fom: string, tom: string}> back-to-back periods of $len days from $start */
    private static function periodsFrom(string $start, int $n, int $len): array
    {
        $d   = new \DateTimeImmutable($start);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = ['fom' => $d->format('Y-m-d'), 'tom' => $d->modify('+' . ($len - 1) . ' days')->format('Y-m-d')];
            $d     = $d->modify("+{$len} days");
        }

        return $out;
    }

    private function pdfText(RawDoc $doc): string
    {
        $pdf = $this->pdf->render($doc, self::NAME);
        if (trim((string) shell_exec('command -v pdftotext')) === '') {
            self::markTestSkipped('pdftotext not installed');
        }
        $f = tempnam(sys_get_temp_dir(), 'imsp');
        try {
            file_put_contents($f, $pdf);

            return (string) shell_exec('pdftotext -layout ' . escapeshellarg($f) . ' -');
        } finally {
            unlink($f);
        }
    }

    /** @param list<array{fom: string, tom: string}> $periods */
    private static function assertEveryDateShown(array $periods, string $text): void
    {
        foreach ($periods as $p) {
            foreach ([$p['fom'], $p['tom']] as $iso) {
                $date = substr($iso, 8, 2) . '.' . substr($iso, 5, 2) . '.' . substr($iso, 0, 4);
                self::assertStringContainsString($date, $text, "date {$date} clipped");
            }
        }
    }

    /** A column taller than a page cannot split (one table row): long lists stack full width instead. */
    public function testFortySykmeldingsperioderAreAllShown(): void
    {
        $sm   = self::periodsFrom('2026-01-01', 40, 3);
        $doc  = $this->withPerioder(ImFixtures::doc('sp-forespurt'), $sm);
        $html = $this->pdf->htmlFor($doc, self::NAME);
        self::assertDoesNotMatchRegularExpression('~<td>\s*<h2>Fraværsperiode</h2>~', $html, 'stacked, not in a column');
        $text = $this->pdfText($doc);
        self::assertEveryDateShown($sm, $text);
        self::assertEveryDateShown(ImFixtures::doc('sp-forespurt')->json['agp']['perioder'], $text);
        self::assertStringContainsString('Bestemmende fraværsdag', $text);
        self::assertStringContainsString('28.12.2025', $text);
        self::assertSame([], $this->log->warnings);
    }

    public function testTwentyFourAgpPeriodsAreAllShown(): void
    {
        $agp  = self::periodsFrom('2025-10-01', 24, 2);
        $doc  = ImFixtures::doc('sp-forespurt', ['agp.perioder' => $agp]);
        $html = $this->pdf->htmlFor($doc, self::NAME);
        self::assertDoesNotMatchRegularExpression('~<td>\s*<div class="box">~', $html, 'stacked, not in a column');
        $text = $this->pdfText($doc);
        self::assertEveryDateShown($agp, $text);
        self::assertEveryDateShown($doc->sykmeldingsperioder ?? [], $text);
        self::assertSame([], $this->log->warnings);
    }

    public function testShortListsKeepTheTwoColumns(): void
    {
        $doc = $this->withPerioder(ImFixtures::doc('sp-forespurt', ['agp.perioder' => self::periodsFrom('2025-10-01', 12, 2)]), self::periodsFrom('2026-01-01', 12, 3));
        self::assertMatchesRegularExpression('~<td>\s*<h2>Fraværsperiode</h2>.*?</td>\s*<td>\s*<div class="box">~s', $this->pdf->htmlFor($doc, self::NAME));
    }

    /** Finding 5: header, person block and a 2+2 fravær block share page 1. */
    public function testTheFravaerBlockStartsOnPageOne(): void
    {
        $doc  = $this->withPerioder(ImFixtures::doc('sp-forespurt', ['agp.perioder' => [
            ['fom' => '2025-12-12', 'tom' => '2025-12-19'], ['fom' => '2025-12-20', 'tom' => '2025-12-27'],
        ]]), [['fom' => '2026-01-01', 'tom' => '2026-01-14'], ['fom' => '2026-01-15', 'tom' => '2026-01-31']]);
        $text  = $this->pdfText($doc);
        $page1 = explode("\f", $text)[0];
        self::assertStringContainsString('Fraværsperiode', $page1);
        self::assertStringContainsString('20.12.2025', $page1);
        self::assertStringContainsString('31.01.2026', $page1);
    }

    public function testReducedPayWithoutBeloepIsEmptyAndWarned(): void
    {
        $t = $this->page('sp-forespurt', ['agp.redusertLoennIAgp' => ['begrunnelse' => 'ArbeidOpphoert']]);
        self::assertStringContainsString('arbeidsgiverperioden? Nei Utbetalt under arbeidsgiverperiode Begrunnelse for ingen eller redusert utbetaling Arbeidsforholdet er avsluttet', $t);
        self::assertStringNotContainsString('arbeidsgiverperiode 0,00', $t);
        self::assertSame(['sykepenger inntektsmelding im-sp-1: agp.redusertLoennIAgp.beloep missing'], $this->log->warnings);
    }

    public function testMissingPeriodDatesAreWarned(): void
    {
        $doc = $this->withPerioder(ImFixtures::doc('sp-forespurt', ['agp.perioder' => [['fom' => null, 'tom' => '2025-12-27']]]), [['fom' => '2026-01-01']]);
        $t   = $this->text($this->pdf->htmlFor($doc, self::NAME));
        self::assertStringContainsString('Sykmelding Fra 01.01.2026 Til', $t);
        self::assertStringContainsString('Til 27.12.2025', $t);
        self::assertStringContainsString('agp.perioder.*.fom missing', $this->warnings());
        self::assertStringContainsString('sykmeldingsperioder.*.tom missing', $this->warnings());
    }

    public function testAgpPeriodsWithoutAnyDateNeverSayThereIsNone(): void
    {
        $t = $this->page('sp-forespurt', ['agp.perioder' => [['fom' => null, 'tom' => null]]]);
        self::assertStringContainsString('Arbeidsgiverperiode', $t);
        self::assertStringNotContainsString('Det er ikke arbeidsgiverperiode', $t);
        self::assertStringNotContainsString('Arbeidsgiver er ansvarlig', $t);
        self::assertStringContainsString('agp.perioder.*.fom missing', $this->warnings());
        self::assertStringContainsString('agp.perioder.*.tom missing', $this->warnings());
    }

    public function testEndringsaarsakWithoutItsDateIsWarned(): void
    {
        $this->page('sp-forespurt', ['inntekt.endringAarsaker' => [['aarsak' => 'VarigLoennsendring'], ['aarsak' => 'Tariffendring']]]);
        self::assertStringContainsString('inntekt.endringAarsaker.*.gjelderFra missing', $this->warnings());
        self::assertStringContainsString('inntekt.endringAarsaker.*.bleKjent missing', $this->warnings());
    }

    public function testFlereArbeidsforholdHidesWithTheInntektSection(): void
    {
        $t = $this->page('sp-forespurt', ['inntekt' => null, 'flereArbeidsforhold' => [
            'harLikLoenn' => false, 'erSykmeldtFraAlle' => false,
            'arbeidsforhold' => [['inkludertISykefravaer' => true, 'yrkesbeskrivelse' => 'Lektor', 'inntekt' => 30000, 'stillingsprosent' => 50]],
        ]]);
        self::assertStringNotContainsString('Yrkestittel', $t);
        self::assertStringNotContainsString('Lektor', $t);
        self::assertSame([], $this->log->warnings);
    }
}

