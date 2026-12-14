<?php

declare(strict_types=1);

namespace App\Tests\Domain\Pdf;

use App\Domain\Pdf\OrgNames;
use App\Domain\InntektsmeldingPdf;
use App\Tests\Support\ImFixtures;
use App\Tests\Support\PdfText;
use App\Tests\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;

final class ImHentLayoutTest extends TestCase
{
    use PdfText;

    private const NAME = 'Nordmann Ola';

    private InntektsmeldingPdf $pdf;
    private RecordingLogger $log;

    protected function setUp(): void
    {
        $this->log = new RecordingLogger();
        $this->pdf = new InntektsmeldingPdf(__DIR__ . '/../../../templates', $this->log, new OrgNames(['999999999' => 'EKSEMPEL LILLEHAMMER']));
    }

    /** @param array<string,mixed> $set */
    private function page(string $fixture, array $set = []): string
    {
        return $this->text($this->pdf->htmlFor(ImFixtures::doc($fixture, $set), self::NAME));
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

    public function testFpPageInNavsOrder(): void
    {
        $t = $this->page('fp');
        $this->assertInOrder($t, [
            'Innsendt: 5. november 2026 14:16:20', 'Inntektsmelding foreldrepenger',
            'Arbeidsgiver EKSEMPEL LILLEHAMMER, org.nr. 999999999',
            'Den ansatte NORDMANN OLA, f.nr. 010199 12345',
            'Kontaktperson fra bedriften Kari Kontakt, tlf. 99999999',
            'Første dag med foreldrepenger Fredag 27. november 2026',
            "Beregnet månedslønn Endret til: 51\u{a0}284,00 kr", 'Hva er årsaken til endringen?',
            'Varig lønnsendring: fra og med 01.05.2026',
            'Utbetaling og refusjon', 'Betaler dere den ansatte lønn under fraværet og krever refusjon?',
            'Ja, likt beløp i hele perioden', "Refusjonsbeløp dere krever per måned 51\u{a0}284,00 kr",
            'Naturalytelser', 'Har den ansatte naturalytelser som faller bort ved fraværet? Nei',
        ]);
        self::assertSame([], $this->log->warnings);
    }

    public function testK9PersonOrderIsArbeidsgiverKontaktpersonAnsatt(): void
    {
        $t = $this->page('psb');
        $this->assertInOrder($t, [
            'Innsendt: 5. november 2026 14:16:20', 'Inntektsmelding pleiepenger sykt barn',
            'Arbeidsgiver EKSEMPEL LILLEHAMMER, org.nr. 999999999',
            'Kontaktperson fra bedriften Kari Kontakt, tlf. 99999999',
            'Den ansatte NORDMANN OLA, f.nr. 010199 12345',
            'Første dag med pleiepenger sykt barn Mandag 7. desember 2026',
            "Endret til: 40\u{a0}000,00 kr", 'Ferietrekk eller utbetaling av feriepenger',
            'Ja, likt beløp i hele perioden', "Refusjonsbeløp dere krever per måned 40\u{a0}000,00 kr",
            'Har den ansatte naturalytelser som faller bort ved fraværet? Nei',
        ]);
        self::assertSame([], $this->log->warnings);
    }

    public function testPilsTitleIsPleiepengerNaerstaaende(): void
    {
        $d = ImFixtures::doc('psb');
        $pils = new \App\Source\RawDoc($d->sourceId, $d->docType, 'PLEIEPENGER_I_LIVETS_SLUTTFASE', $d->id, $d->fnr, $d->json, null, null);
        $t = $this->text($this->pdf->htmlFor($pils, self::NAME));
        self::assertStringContainsString('Inntektsmelding pleiepenger nærstående', $t);
        self::assertStringContainsString('Første dag med pleiepenger nærstående', $t);
    }

    public function testSvpTitle(): void
    {
        $d = ImFixtures::doc('fp');
        $svp = new \App\Source\RawDoc($d->sourceId, $d->docType, 'SVANGERSKAPSPENGER', $d->id, $d->fnr, $d->json, null, null);
        $t = $this->text($this->pdf->htmlFor($svp, self::NAME));
        self::assertStringContainsString('Inntektsmelding svangerskapspenger', $t);
        self::assertStringContainsString('Første dag med svangerskapspenger', $t);
    }

    public function testNoEndringsaarsakShowsPlainAmount(): void
    {
        $t = $this->page('fp', ['inntekt.endringAarsaker' => []]);
        self::assertStringContainsString("Beregnet månedslønn 51\u{a0}284,00 kr", $t);
        self::assertStringNotContainsString('Endret til', $t);
        self::assertStringNotContainsString('Hva er årsaken', $t);
    }

    public function testEndringsaarsakTexts(): void
    {
        $set = ['inntekt.endringAarsaker' => [
            ['aarsak' => 'PERMISJON', 'fom' => '2026-03-01', 'tom' => '2026-03-31'],
            ['aarsak' => 'BONUS'],
            ['aarsak' => 'TARIFFENDRING', 'fom' => '2026-05-01', 'bleKjentFom' => '2026-06-01'],
        ]];
        $fp = $this->page('fp', $set);
        self::assertStringContainsString('Permisjon: 01.03.2026 - 31.03.2026', $fp);
        self::assertStringContainsString('Bonus', $fp);
        self::assertStringContainsString('Tariffendring: fra og med 01.05.2026, ble kjent fra og med 01.06.2026', $fp);

        $set['inntekt.endringAarsaker'][2]['aarsak'] = 'Tariffendring';
        $set['inntekt.endringAarsaker'][0]['aarsak'] = 'Permisjon';
        $k9 = $this->page('psb', $set);
        self::assertStringContainsString('Permisjon: 01.03.2026 - 31.03.2026', $k9);
        self::assertStringContainsString('Tariffendring: fra og med 01.05.2026, ble kjent fra 01.06.2026', $k9);
    }

    public function testFpRefusjonRowsGetTheStartRowAdded(): void
    {
        $t = $this->page('fp', ['refusjon.endringer' => [['fom' => '2027-03-01', 'beloepPerMaaned' => 0]]]);
        $this->assertInOrder($t, [
            'Ja, men kun deler av perioden eller varierende beløp',
            "Fra og med 27.11.2026: 51\u{a0}284,00 kr", 'Fra og med 01.03.2027: 0,00 kr',
        ]);
    }

    public function testK9DropsTheApisExtraStopRowBeforeSorting(): void
    {
        $start = ['fom' => '2026-12-07', 'beloepPerMaaned' => 40000.0];
        $t = $this->page('psb', ['refusjon.endringer' => [
            $start, ['fom' => '2026-12-09', 'beloepPerMaaned' => 0], ['fom' => '2026-12-08', 'beloepPerMaaned' => 0],
        ]]);
        self::assertStringContainsString("Fra og med 07.12.2026: 40\u{a0}000,00 kr", $t);
        self::assertStringContainsString('Fra og med 09.12.2026: 0,00 kr', $t);
        self::assertStringNotContainsString('08.12.2026', $t);
        self::assertSame(2, substr_count($t, 'Fra og med'));
    }

    public function testNoRefusjonIsNei(): void
    {
        $t = $this->page('fp', ['refusjon.beloepPerMaaned' => null]);
        self::assertStringContainsString('krever refusjon? Nei', $t);
        self::assertStringNotContainsString('Refusjonsbeløp dere krever', $t);
    }

    public function testNaturalytelserBortfalt(): void
    {
        $t = $this->page('fp', ['naturalytelser' => [['naturalytelse' => 'BIL', 'beloep' => 2000, 'fom' => '2026-12-01']]]);
        $this->assertInOrder($t, [
            'faller bort ved fraværet? Ja', 'Naturalytelser som faller bort',
            "Bil, verdi 2\u{a0}000,00 kr: fra og med 01.12.2026",
        ]);
        $t = $this->page('psb', ['naturalytelser' => [['naturalytelse' => 'ElektroniskKommunikasjon', 'verdi' => 5, 'sluttdato' => '2026-12-01']]]);
        self::assertStringContainsString('Elektronisk kommunikasjon, verdi 5,00 kr: fra og med 01.12.2026', $t);
        $t = $this->page('fp', ['naturalytelser' => [['naturalytelse' => 'ELEKTRONISK_KOMMUNIKASJON', 'verdi' => 5, 'sluttdato' => '2026-12-01']]]);
        self::assertStringContainsString('Elektrisk kommunikasjon, verdi 5,00 kr', $t);
    }

    public function testUnknownFieldAndCodeAreWarnedByPathOnly(): void
    {
        $t = $this->page('fp', ['nyttFelt' => 'hemmelig', 'inntekt.endringAarsaker' => [['aarsak' => 'NY_KODE']]]);
        self::assertStringContainsString('NY_KODE', $t);
        $all = implode("\n", $this->log->warnings);
        self::assertStringContainsString('nyttFelt', $all);
        self::assertStringContainsString('inntekt.endringAarsaker.*.aarsak', $all);
        self::assertStringNotContainsString('hemmelig', $all);
        self::assertStringNotContainsString('NY_KODE', $all);
        self::assertStringContainsString('foreldrepenger inntektsmelding im-fp-1: ', $this->log->warnings[0]);
    }

    public function testMissingObjectsLeaveSectionsOutWithAWarning(): void
    {
        foreach (['inntekt', 'refusjon', 'arbeidsgiver.kontaktperson', 'naturalytelser'] as $path) {
            $this->log->warnings = [];
            $t = $this->page('fp', [$path => null]);
            self::assertStringContainsString('Inntektsmelding foreldrepenger', $t, $path);
            self::assertStringContainsString($path, implode("\n", $this->log->warnings), $path);
        }
        self::assertStringNotContainsString('Beregnet månedslønn', $this->page('fp', ['inntekt' => null]));
        self::assertStringNotContainsString('Utbetaling og refusjon', $this->page('fp', ['refusjon' => null]));
        self::assertStringNotContainsString('Kontaktperson', $this->page('fp', ['arbeidsgiver.kontaktperson' => null]));
        self::assertStringNotContainsString('Naturalytelser', $this->page('fp', ['naturalytelser' => null]));
    }

    public function testGarbageInnsendtAndAmountDoNotThrow(): void
    {
        $t = $this->page('fp', ['innsendtTid' => 'garbage', 'inntekt.beloep' => 'abc', 'startdato' => null]);
        self::assertStringNotContainsString('Innsendt:', $t);
        self::assertStringContainsString('Beregnet månedslønn Endret til: abc kr', $t);
        $all = implode("\n", $this->log->warnings);
        self::assertStringContainsString('innsendtTid', $all);
        self::assertStringContainsString('inntekt.beloep', $all);
        self::assertStringContainsString('startdato', $all);
    }

    public function testRefusjonWithoutStartdateIsNeverNei(): void
    {
        $t = $this->page('fp', ['startdato' => null]);
        self::assertStringContainsString('krever refusjon? Ja, likt beløp i hele perioden', $t);
        self::assertStringContainsString("Refusjonsbeløp dere krever per måned 51\u{a0}284,00 kr", $t);
        self::assertStringNotContainsString('refusjon? Nei', $t);
        self::assertStringContainsString('refusjon start row not built', implode("\n", $this->log->warnings));
    }

    public function testConfiguredNameIsShownAndOtherwiseOnlyTheOrgnr(): void
    {
        self::assertStringContainsString('Arbeidsgiver EKSEMPEL LILLEHAMMER, org.nr. 999999999', $this->page('fp'));
        $bare = new InntektsmeldingPdf(__DIR__ . '/../../../templates');
        $t    = $this->text($bare->htmlFor(ImFixtures::doc('fp'), self::NAME));
        self::assertStringContainsString('Arbeidsgiver org.nr. 999999999', $t);
        self::assertStringNotContainsString('EKSEMPEL', $t);
    }

    public function testOrgnrNotInMapPrintsOrgnrAloneAndWarns(): void
    {
        $t = $this->page('fp', ['arbeidsgiver.orgnr' => '777777777']);
        self::assertStringContainsString('Arbeidsgiver org.nr. 777777777', $t);
        self::assertStringContainsString('arbeidsgiver.orgnr', implode("\n", $this->log->warnings));
        self::assertStringContainsString('ORG_NAMES', implode("\n", $this->log->warnings));
    }

    public function testHtmlIsEscaped(): void
    {
        $html = $this->pdf->htmlFor(ImFixtures::doc('fp', ['arbeidsgiver.kontaktperson.navn' => 'Ærlig & Sønn <AS>']), self::NAME);
        self::assertStringContainsString('Ærlig &amp; Sønn &lt;AS&gt;', $html);
        self::assertStringNotContainsString('<AS>', $html);
    }

    public function testOmsorgspengerRefusjonskrav(): void
    {
        $t = $this->page('omp-refusjonskrav');
        $this->assertInOrder($t, [
            'Refusjonskrav for omsorgspenger', 'Om refusjon',
            'Utbetaler dere lønn under fraværet, og krever refusjon? Ja', 'Hvilket år søker dere refusjon for? 2026',
            'Arbeidsgiver og den ansatte', 'Arbeidsgiver', 'Kontaktperson fra bedriften', 'Den ansatte',
            'Omsorgspenger', 'Har dere dekket de 10 første omsorgsdagene i år? Ja',
            'Dager med fravær hele dagen', '21.10.2026 - 21.10.2026',
            'Dager med fravær bare deler av dagen', '23.10.2026, 3,5 timer',
            "Beregnet månedslønn og refusjonskrav Beregnet månedslønn og refusjonskrav 51\u{a0}884,00 kr",
            'Årsaker til endring av inntekt', 'Tariffendring: fra og med 01.05.2026, ble kjent fra 19.10.2026',
        ]);
        self::assertStringNotContainsString('Naturalytelser', $t);
        self::assertSame([], $this->log->warnings);
    }

    public function testOmsorgspengerEmptyListsSayIngen(): void
    {
        $t = $this->page('omp-refusjonskrav', [
            'omsorgspengerInfo.fraværHeleDagenPerioder' => [], 'omsorgspengerInfo.fravaerDelerAvDager' => [],
        ]);
        self::assertStringContainsString('Ingen dager med fravær hele dagen', $t);
        self::assertStringContainsString('Ingen dager med fravær bare deler av dagen', $t);
    }

    public function testOmsorgspengerAcceptsBothSpellings(): void
    {
        $t = $this->page('omp-refusjonskrav', [
            'omsorgspengerInfo.fraværHeleDagenPerioder' => null,
            'omsorgspengerInfo.fraevaerHeleDagenPerioder' => [['fom' => '2026-10-05', 'tom' => '2026-10-06']],
            'omsorgspengerInfo.fravaerDelerAvDager' => null,
            'omsorgspengerInfo.fraværDelerAvDager' => [['dato' => '2026-10-07', 'timer' => 2]],
        ]);
        self::assertStringContainsString('05.10.2026 - 06.10.2026', $t);
        self::assertStringContainsString('07.10.2026, 2 timer', $t);
        self::assertSame([], $this->log->warnings);
    }

    public function testOmsorgspengerWithoutInfoLeavesTheQuestionsOutAndWarns(): void
    {
        $t = $this->page('omp-refusjonskrav', ['omsorgspengerInfo' => null]);
        self::assertStringNotContainsString('Har dere dekket', $t);
        self::assertStringNotContainsString('Dager med fravær', $t);
        self::assertStringContainsString('Refusjonskrav for omsorgspenger', $t);
        self::assertStringContainsString('Beregnet månedslønn og refusjonskrav', $t);
        self::assertTrue((bool) array_filter($this->log->warnings, static fn ($w) => str_contains($w, 'omsorgspengerInfo')));
    }

    public function testOmsorgspengerInntektsmelding(): void
    {
        $t = $this->page('omp-inntektsmelding');
        $this->assertInOrder($t, [
            'Inntektsmelding omsorgspenger', 'Arbeidsgiver og den ansatte', 'Arbeidsgiver', 'Kontaktperson fra bedriften', 'Den ansatte',
            'Om fraværet', 'Dager med oppgitt fravær', '21.10.2026 - 21.10.2026',
            'Har dere utbetalt lønn for dette fraværet? Nei',
            'Månedslønn', 'Beregnet månedslønn', "51\u{a0}884,00 kr",
            'Årsaker til endring av inntekt', 'Tariffendring: fra og med 01.05.2026, ble kjent fra 19.10.2026',
        ]);
        self::assertStringNotContainsString('fravært', $t);
        self::assertStringNotContainsString('Naturalytelser', $t);
        self::assertSame([], $this->log->warnings);
    }

    public function testFpNyansatt(): void
    {
        $t = $this->page('fp-nyansatt');
        $this->assertInOrder($t, [
            'Refusjon for nyansatt med foreldrepenger', 'Arbeidsgiver', 'Den ansatte', 'Kontaktperson fra bedriften',
            'Første dag med refusjon', 'Fredag 27. november 2026', 'Refusjon i perioden',
            'Betaler dere den ansatte lønn under fraværet og krever refusjon?', 'Ja, likt beløp i hele perioden',
            "Refusjonsbeløp dere krever per måned 51\u{a0}284,00 kr",
        ]);
        self::assertStringNotContainsString('Beregnet månedslønn', $t);
        self::assertStringNotContainsString('Naturalytelser', $t);
        self::assertCount(1, $this->log->warnings);
        self::assertStringEndsWith('fp-nyansatt layout used', $this->log->warnings[0]);
    }

    public function testFpArbeidsgiverInitiertWithInntektsdatoIsOrdinary(): void
    {
        $t = $this->page('fp-nyansatt', ['inntekt.inntektsdato' => '2026-11-27']);
        self::assertStringContainsString('Inntektsmelding foreldrepenger', $t);
        self::assertStringNotContainsString('Refusjon for nyansatt', $t);
        self::assertSame([], $this->log->warnings);
    }

    public function testHeadingsStayWithTheirContent(): void
    {
        $html = $this->pdf->htmlFor(ImFixtures::doc('psb'), self::NAME);
        self::assertStringContainsString('page-break-after: avoid', $html);
        self::assertStringContainsString('page-break-inside: avoid', $html);
    }

    public function testLongOmpListSplitsAcrossPages(): void
    {
        $periods = [];
        for ($i = 1; $i <= 40; $i++) {
            $d = sprintf('2026-%02d-%02d', 1 + intdiv($i - 1, 28), 1 + ($i - 1) % 28);
            $periods[] = ['fom' => $d, 'tom' => $d];
        }
        $pdf = $this->pdf->render(ImFixtures::doc('omp-refusjonskrav', ['omsorgspengerInfo.fraværHeleDagenPerioder' => $periods]), self::NAME);
        self::assertStringStartsWith('%PDF-', $pdf);
        if (trim((string) shell_exec('command -v pdftotext')) === '') {
            self::markTestSkipped('pdftotext not installed');
        }
        $f = tempnam(sys_get_temp_dir(), 'imlong');
        try {
            file_put_contents($f, $pdf);
            $text = (string) shell_exec('pdftotext -layout ' . escapeshellarg($f) . ' -');
        } finally {
            unlink($f);
        }
        self::assertStringContainsString('01.01.2026 - 01.01.2026', $text);
        self::assertStringContainsString('12.02.2026 - 12.02.2026', $text);
        self::assertStringContainsString('Side 1 av', $text);
        self::assertStringContainsString('Side 2 av', $text);
        self::assertSame(1, substr_count($text, 'Side 1 av'));
    }

    /** @return iterable<string, array{string, array<string,mixed>, string}> */
    public static function nullObjects(): iterable
    {
        yield 'omi omsorgspengerInfo' => ['omp-inntektsmelding', ['omsorgspengerInfo' => null], 'omsorgspengerInfo'];
        foreach (['omp-refusjonskrav', 'omp-inntektsmelding'] as $f) {
            yield "$f inntekt" => [$f, ['inntekt' => null], 'inntekt'];
            yield "$f arbeidsgiver" => [$f, ['arbeidsgiver' => null], 'arbeidsgiver'];
            if ($f === 'omp-refusjonskrav') { // the inntektsmelding layout does not use startdato
                yield "$f startdato" => [$f, ['startdato' => null], 'startdato'];
            }
        }
        yield 'nyansatt refusjon' => ['fp-nyansatt', ['refusjon' => null], 'refusjon'];
        yield 'nyansatt startdato' => ['fp-nyansatt', ['startdato' => null], 'startdato'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nullObjects')]
    public function testNullObjectsRenderWithAWarning(string $fixture, array $set, string $path): void
    {
        $pdf = $this->pdf->render(ImFixtures::doc($fixture, $set), self::NAME);
        self::assertStringStartsWith('%PDF-', $pdf);
        self::assertTrue((bool) array_filter($this->log->warnings, static fn ($w) => str_contains($w, $path)), "No warning naming {$path}");
    }

    /** @return iterable<string, array{array<string,mixed>}> */
    public static function badHarUtbetalt(): iterable
    {
        yield 'null' => [['omsorgspengerInfo.harUtbetaltPliktigeDager' => null]];
        yield 'string' => [['omsorgspengerInfo.harUtbetaltPliktigeDager' => 'ja']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badHarUtbetalt')]
    public function testUnknownHarUtbetaltIsNeverNei(array $set): void
    {
        $t = $this->page('omp-refusjonskrav', $set);
        self::assertStringContainsString('Har dere dekket de 10 første omsorgsdagene i år?', $t);
        self::assertStringNotContainsString('i år? Nei', $t);
        self::assertStringNotContainsString('i år? Ja', $t);
        self::assertTrue((bool) array_filter($this->log->warnings, static fn ($w) => str_contains($w, 'omsorgspengerInfo.harUtbetaltPliktigeDager')));
    }

    public function testRenderMakesAPdfWithTheNewLayout(): void
    {
        $pdf = $this->pdf->render(ImFixtures::doc('psb'), self::NAME);
        self::assertStringStartsWith('%PDF-', $pdf);
    }

    private function warnings(): string
    {
        return implode("\n", $this->log->warnings);
    }

    public function testOmpPeriodWithoutADateHasNoDanglingDash(): void
    {
        $t = $this->page('omp-refusjonskrav', ['omsorgspengerInfo.fraværHeleDagenPerioder' => [
            ['fom' => '2026-10-21', 'tom' => null], ['fom' => null, 'tom' => '2026-10-22'],
        ]]);
        self::assertStringContainsString('Dager med fravær hele dagen 21.10.2026 22.10.2026 Dager med fravær bare deler', $t);
        self::assertStringNotContainsString(' - ', $t);
        self::assertStringContainsString('omsorgspengerInfo.fraværHeleDagenPerioder.*.tom missing', $this->warnings());
        self::assertStringContainsString('omsorgspengerInfo.fraværHeleDagenPerioder.*.fom missing', $this->warnings());
    }

    public function testOmpPeriodsWithoutAnyDateNeverSayIngen(): void
    {
        $t = $this->page('omp-refusjonskrav', [
            'omsorgspengerInfo.fraværHeleDagenPerioder' => [['fom' => null, 'tom' => null]],
            'omsorgspengerInfo.fravaerDelerAvDager' => [['dato' => null, 'timer' => null]],
        ]);
        self::assertStringContainsString('Dager med fravær hele dagen', $t);
        self::assertStringNotContainsString('Ingen dager med fravær hele dagen', $t);
        self::assertStringContainsString('Dager med fravær bare deler av dagen', $t);
        self::assertStringNotContainsString('Ingen dager med fravær bare deler', $t);
        self::assertStringNotContainsString(' - ', $t);
        self::assertStringNotContainsString('timer', $t);
        self::assertStringContainsString('omsorgspengerInfo.fravaerDelerAvDager.*.dato missing', $this->warnings());
        self::assertStringContainsString('omsorgspengerInfo.fravaerDelerAvDager.*.timer missing', $this->warnings());
    }

    public function testOmpDelvisDagWithoutTimerOrDato(): void
    {
        $t = $this->page('omp-refusjonskrav', ['omsorgspengerInfo.fravaerDelerAvDager' => [
            ['dato' => '2026-10-23'], ['timer' => 2], ['dato' => '2026-10-24', 'timer' => 'mye'],
        ]]);
        self::assertStringContainsString('Dager med fravær bare deler av dagen 23.10.2026 2 timer 24.10.2026, mye timer', $t);
        self::assertStringNotContainsString('23.10.2026,', $t);
        self::assertStringNotContainsString(', 2 timer', $t);
        self::assertStringContainsString('omsorgspengerInfo.fravaerDelerAvDager.*.timer missing', $this->warnings());
        self::assertStringContainsString('omsorgspengerInfo.fravaerDelerAvDager.*.dato missing', $this->warnings());
        self::assertStringContainsString('omsorgspengerInfo.fravaerDelerAvDager.*.timer is not a number', $this->warnings());
        self::assertStringNotContainsString('mye', $this->warnings());
    }

    public function testRefusjonRowWithoutBeloepHasNoDanglingKr(): void
    {
        $t = $this->page('psb', ['refusjon.endringer' => [['fom' => '2026-12-07', 'beloepPerMaaned' => null]]]);
        self::assertStringContainsString('Ja, likt beløp i hele perioden Refusjonsbeløp dere krever per måned Naturalytelser', $t);
        self::assertStringNotContainsString(' kr Naturalytelser', $t);
        self::assertStringContainsString('refusjon.endringer.*.beloepPerMaaned missing', $this->warnings());

        $this->log->warnings = [];
        $t = $this->page('fp', ['refusjon.endringer' => [['fom' => '2027-03-01', 'beloepPerMaaned' => null]]]);
        self::assertStringContainsString("Fra og med 27.11.2026: 51\u{a0}284,00 kr Fra og med 01.03.2027 Naturalytelser", $t);
        self::assertStringNotContainsString('01.03.2027:', $t);
        self::assertStringContainsString('refusjon.endringer.*.beloepPerMaaned missing', $this->warnings());
    }
}

