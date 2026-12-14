<?php

declare(strict_types=1);

namespace App\Tests\Domain;

use App\Domain\PathResolver;
use App\Source\RawDoc;
use PHPUnit\Framework\TestCase;

final class PathResolverTest extends TestCase
{
    private PathResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new PathResolver('/archive');
    }

    private function makeDoc(
        string $docType,
        string $ytelse,
        string $id,
        array $json,
    ): RawDoc {
        return new RawDoc(
            sourceId: 'test',
            docType: $docType,
            ytelse: $ytelse,
            id: $id,
            fnr: '01010100000',
            json: $json,
            pdfBytes: null,
            statusKey: null,
        );
    }

    // -------------------------------------------------------------------------
    // (a) Sykepenger IM — innsendtTid, dir=00 Sykepenger, label=Sykepenger
    // -------------------------------------------------------------------------

    // As the old script: dated by the første/bestemmende fraværsdag, which NAV's API carries as
    // inntekt.inntektsdato (proposed from bestemmendeFravaersdager, sykepenger-im-lps-api PriMessage.kt).
    public function testSykepengerImUsesInntektsdatoAndGoesToSykepengerDir(): void
    {
        $doc = $this->makeDoc('inntektsmelding', 'sykepenger', 'abc123', [
            'inntekt'     => ['beloep' => 1, 'inntektsdato' => '2025-12-28'],
            'agp'         => ['perioder' => [['fom' => '2025-12-12', 'tom' => '2025-12-27']]],
            'innsendtTid' => '2026-01-15T10:00:00',
        ]);

        $result = $this->resolver->target($doc, 'Ole_Hansen');

        self::assertStringEndsWith('NAV 2025/00 Sykepenger', $result['dir']);
        self::assertSame(
            'Ole_Hansen_Inntektsmelding_Sykepenger_251228_abc123',
            $result['basename']
        );
    }

    // Without inntekt: the first arbeidsgiverperiode's fom, filed under the year of its tom (old script).
    public function testSykepengerImWithoutInntektUsesFirstAgpPeriod(): void
    {
        $doc = $this->makeDoc('inntektsmelding', 'sykepenger', 'abc124', [
            'inntekt'     => null,
            'agp'         => ['perioder' => [
                ['fom' => '2026-01-02', 'tom' => '2026-01-05'],
                ['fom' => '2025-12-20', 'tom' => '2026-01-01'],
            ]],
            'innsendtTid' => '2026-02-01T10:00:00',
        ]);

        $result = $this->resolver->target($doc, 'Ole_Hansen');

        self::assertStringEndsWith('NAV 2026/00 Sykepenger', $result['dir']);
        self::assertSame('Ole_Hansen_Inntektsmelding_Sykepenger_251220_abc124', $result['basename']);
    }

    public function testSykepengerImSkipsAnEmptyInntektsdato(): void
    {
        $doc = $this->makeDoc('inntektsmelding', 'sykepenger', 'abc126', [
            'inntekt'     => ['inntektsdato' => ''],
            'agp'         => ['perioder' => [['fom' => '2026-01-02', 'tom' => '2026-01-17']]],
            'innsendtTid' => '2026-02-01T10:00:00',
        ]);

        self::assertSame('Ole_Hansen_Inntektsmelding_Sykepenger_260102_abc126', $this->resolver->target($doc, 'Ole_Hansen')['basename']);
    }

    public function testUnreadableDateIsAClearError(): void
    {
        $doc = $this->makeDoc('inntektsmelding', 'sykepenger', 'abc127', ['innsendtTid' => 'garbage']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no date for inntektsmelding abc127');
        $this->resolver->target($doc, 'Ole_Hansen');
    }

    public function testSykepengerImWithoutInntektOrAgpUsesInnsendtTid(): void
    {
        $doc = $this->makeDoc('inntektsmelding', 'sykepenger', 'abc125', [
            'inntekt'     => null,
            'agp'         => null,
            'innsendtTid' => '2026-02-01T10:00:00',
        ]);

        $result = $this->resolver->target($doc, 'Ole_Hansen');

        self::assertSame('Ole_Hansen_Inntektsmelding_Sykepenger_260201_abc125', $result['basename']);
    }

    // -------------------------------------------------------------------------
    // (b) SVANGERSKAPSPENGER IM — dir=00 Annet, label=Svangerskapspenger, year from startdato
    // -------------------------------------------------------------------------

    public function testSvangerskapspengerImGoesToAnnetDirWithStartdato(): void
    {
        $doc = $this->makeDoc('inntektsmelding', 'SVANGERSKAPSPENGER', 'def456', [
            'startdato'   => '2026-03-02',
            'innsendtTid' => '2026-04-01T08:00:00',
        ]);

        $result = $this->resolver->target($doc, 'Kari_Nordmann');

        self::assertStringEndsWith('NAV 2026/00 Annet', $result['dir']);
        self::assertSame(
            'Kari_Nordmann_Inntektsmelding_Svangerskapspenger_260302_def456',
            $result['basename']
        );
    }

    // -------------------------------------------------------------------------
    // (c) FORELDREPENGER IM — dir=00 Foreldrepenger
    // -------------------------------------------------------------------------

    public function testForeldrepengerImGoesToForeldrepengerDir(): void
    {
        $doc = $this->makeDoc('inntektsmelding', 'FORELDREPENGER', 'ghi789', [
            'startdato' => '2026-05-10',
        ]);

        $result = $this->resolver->target($doc, 'Per_Olsen');

        self::assertStringEndsWith('NAV 2026/00 Foreldrepenger', $result['dir']);
        self::assertSame(
            'Per_Olsen_Inntektsmelding_Foreldrepenger_260510_ghi789',
            $result['basename']
        );
    }

    // -------------------------------------------------------------------------
    // (d) Sykmelding — dir=00 Sykmelding, basename with fom-tom range
    // -------------------------------------------------------------------------

    public function testSykmeldingUsesPeriodeFomTomRange(): void
    {
        $doc = $this->makeDoc('sykmelding', 'sykepenger', 'syk001', [
            'sykmeldingPerioder' => [
                ['fom' => '2026-02-01', 'tom' => '2026-02-20'],
            ],
        ]);

        $result = $this->resolver->target($doc, 'Anne_Berg');

        self::assertStringEndsWith('NAV 2026/00 Sykmelding', $result['dir']);
        self::assertSame('Anne_Berg_260201-260220_syk001', $result['basename']);
    }

    // -------------------------------------------------------------------------
    // (d-ext) Sykmelding multiple periods — earliest fom, latest tom
    // -------------------------------------------------------------------------

    public function testSykmeldingMultiplePeriodsUsesEarliestFomLatestTom(): void
    {
        $doc = $this->makeDoc('sykmelding', 'sykepenger', 'syk002', [
            'sykmeldingPerioder' => [
                ['fom' => '2026-02-10', 'tom' => '2026-02-25'],
                ['fom' => '2026-02-01', 'tom' => '2026-02-28'],
            ],
        ]);

        $result = $this->resolver->target($doc, 'Anne_Berg');

        self::assertStringEndsWith('NAV 2026/00 Sykmelding', $result['dir']);
        self::assertSame('Anne_Berg_260201-260228_syk002', $result['basename']);
    }

    // -------------------------------------------------------------------------
    // (d-ext) Sykmelding no periods — falls back to mottattAvNav
    // -------------------------------------------------------------------------

    public function testSykmeldingFallsBackToMottattAvNav(): void
    {
        $doc = $this->makeDoc('sykmelding', 'sykepenger', 'syk003', [
            'mottattAvNav' => '2026-03-05T12:00:00',
        ]);

        $result = $this->resolver->target($doc, 'Anne_Berg');

        self::assertStringEndsWith('NAV 2026/00 Sykmelding', $result['dir']);
        self::assertSame('Anne_Berg_260305-260305_syk003', $result['basename']);
    }

    // -------------------------------------------------------------------------
    // (e) Sykepengesoeknad — fom/tom, dir=00 Sykepenger
    // -------------------------------------------------------------------------

    // As the old script: a søknad over new year is filed under the year it ends.
    public function testSykepengesoeknadIsFiledUnderTheYearOfTom(): void
    {
        $doc = $this->makeDoc('sykepengesoeknad', 'sykepenger', 'sok009', [
            'fom' => '2025-12-20',
            'tom' => '2026-01-05',
        ]);

        $result = $this->resolver->target($doc, 'Lars_Pettersen');

        self::assertStringEndsWith('NAV 2026/00 Sykepenger', $result['dir']);
        self::assertSame('Lars_Pettersen_251220-260105_sok009', $result['basename']);
    }

    public function testSykepengesoeknadUsesFomTom(): void
    {
        $doc = $this->makeDoc('sykepengesoeknad', 'sykepenger', 'sok001', [
            'fom' => '2026-01-01',
            'tom' => '2026-01-31',
        ]);

        $result = $this->resolver->target($doc, 'Lars_Pettersen');

        self::assertStringEndsWith('NAV 2026/00 Sykepenger', $result['dir']);
        self::assertSame('Lars_Pettersen_260101-260131_sok001', $result['basename']);
    }

    // -------------------------------------------------------------------------
    // (e-ext) Sykepengesoeknad missing tom — falls back to primary (fom)
    // -------------------------------------------------------------------------

    public function testSykepengesoeknadMissingTomFallsBackToPrimary(): void
    {
        $doc = $this->makeDoc('sykepengesoeknad', 'sykepenger', 'sok002', [
            'fom' => '2026-02-01',
        ]);

        $result = $this->resolver->target($doc, 'Lars_Pettersen');

        self::assertSame('Lars_Pettersen_260201-260201_sok002', $result['basename']);
    }

    // -------------------------------------------------------------------------
    // (f) Forespoersel (sykepenger) via sykmeldingsperioder.fom — dir=00 Forespørsel
    // -------------------------------------------------------------------------

    public function testForespoerselSykepengerUsesSykmeldingsperioderFom(): void
    {
        $doc = $this->makeDoc('forespoersel', 'sykepenger', 'fsp001', [
            'sykmeldingsperioder' => [
                ['fom' => '2026-04-01'],
            ],
        ]);

        $result = $this->resolver->target($doc, 'Nina_Dahl');

        self::assertStringEndsWith('NAV 2026/00 Forespørsel', $result['dir']);
        self::assertSame('Nina_Dahl_Forespoersel_260401_fsp001', $result['basename']);
    }

    // -------------------------------------------------------------------------
    // (g) Forespoersel (fp/k9) via startdato — dir=00 Forespørsel
    // -------------------------------------------------------------------------

    public function testForespoerselForeldrepengerUsesStartdato(): void
    {
        $doc = $this->makeDoc('forespoersel', 'FORELDREPENGER', 'fsp002', [
            'startdato' => '2026-06-15',
        ]);

        $result = $this->resolver->target($doc, 'Nina_Dahl');

        self::assertStringEndsWith('NAV 2026/00 Forespørsel', $result['dir']);
        self::assertSame('Nina_Dahl_Forespoersel_260615_fsp002', $result['basename']);
    }

    // -------------------------------------------------------------------------
    // (g-ext) Forespoersel falls back to opprettetTid
    // -------------------------------------------------------------------------

    public function testForespoerselFallsBackToOpprettetTid(): void
    {
        $doc = $this->makeDoc('forespoersel', 'sykepenger', 'fsp003', [
            'opprettetTid' => '2026-07-20T09:30:00',
        ]);

        $result = $this->resolver->target($doc, 'Nina_Dahl');

        self::assertStringEndsWith('NAV 2026/00 Forespørsel', $result['dir']);
        self::assertSame('Nina_Dahl_Forespoersel_260720_fsp003', $result['basename']);
    }

    // -------------------------------------------------------------------------
    // (h) No derivable date throws RuntimeException
    // -------------------------------------------------------------------------

    public function testNoDerivableDateThrowsRuntimeException(): void
    {
        $doc = $this->makeDoc('inntektsmelding', 'sykepenger', 'noid', []);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no date for inntektsmelding noid');

        $this->resolver->target($doc, 'Some_Person');
    }

    // -------------------------------------------------------------------------
    // (i) PLEIEPENGER_SYKT_BARN → 00 Annet + label as the old archive
    // -------------------------------------------------------------------------

    public function testPleiepengerSyktBarnGoesToAnnetWithPleiepengerBarnLabel(): void
    {
        $doc = $this->makeDoc('inntektsmelding', 'PLEIEPENGER_SYKT_BARN', 'psk001', [
            'startdato' => '2026-08-01',
        ]);

        $result = $this->resolver->target($doc, 'Tor_Olsen');

        self::assertStringEndsWith('NAV 2026/00 Annet', $result['dir']);
        self::assertSame(
            'Tor_Olsen_Inntektsmelding_PleiepengerBarn_260801_psk001',
            $result['basename']
        );
    }

    // -------------------------------------------------------------------------
    // (i-ext) PLEIEPENGER_I_LIVETS_SLUTTFASE → 00 Annet + label as the old archive
    // -------------------------------------------------------------------------

    public function testPleiepengerLivetsSluttfaseGoesToAnnetWithPleiepengerNaerstaaendeLabel(): void
    {
        $doc = $this->makeDoc('inntektsmelding', 'PLEIEPENGER_I_LIVETS_SLUTTFASE', 'pls001', [
            'startdato' => '2026-09-01',
        ]);

        $result = $this->resolver->target($doc, 'Tor_Olsen');

        self::assertStringEndsWith('NAV 2026/00 Annet', $result['dir']);
        self::assertSame(
            'Tor_Olsen_Inntektsmelding_PleiepengerNaerstaaende_260901_pls001',
            $result['basename']
        );
    }

    // -------------------------------------------------------------------------
    // (i-ext) OMSORGSPENGER → 00 Annet + label Omsorgspenger
    // -------------------------------------------------------------------------

    public function testOmsorgspengerGoesToAnnet(): void
    {
        $doc = $this->makeDoc('inntektsmelding', 'OMSORGSPENGER', 'omp001', [
            'startdato' => '2026-10-15',
        ]);

        $result = $this->resolver->target($doc, 'Tor_Olsen');

        self::assertStringEndsWith('NAV 2026/00 Annet', $result['dir']);
        self::assertStringContainsString('Omsorgspenger', $result['basename']);
    }

    // -------------------------------------------------------------------------
    // (i-ext) OPPLÆRINGSPENGER → 00 Annet + label Opplaeringspenger (ASCII, as the old archive)
    // -------------------------------------------------------------------------

    public function testOpplaeringspengerGoesToAnnet(): void
    {
        $doc = $this->makeDoc('inntektsmelding', 'OPPLÆRINGSPENGER', 'opp001', [
            'startdato' => '2026-11-01',
        ]);

        $result = $this->resolver->target($doc, 'Tor_Olsen');

        self::assertStringEndsWith('NAV 2026/00 Annet', $result['dir']);
        self::assertSame(
            'Tor_Olsen_Inntektsmelding_Opplaeringspenger_261101_opp001',
            $result['basename']
        );
    }

    // -------------------------------------------------------------------------
    // FORELDREPENGER IM missing startdato — falls back to innsendtTid
    // -------------------------------------------------------------------------

    public function testForeldrepengerImFallsBackToInnsendtTidWhenNoStartdato(): void
    {
        $doc = $this->makeDoc('inntektsmelding', 'FORELDREPENGER', 'fp002', [
            'innsendtTid' => '2026-05-20T14:00:00',
        ]);

        $result = $this->resolver->target($doc, 'Per_Olsen');

        self::assertStringEndsWith('NAV 2026/00 Foreldrepenger', $result['dir']);
        self::assertSame(
            'Per_Olsen_Inntektsmelding_Foreldrepenger_260520_fp002',
            $result['basename']
        );
    }

    // -------------------------------------------------------------------------
    // storageRoot with no trailing slash (dir never has double slash)
    // -------------------------------------------------------------------------

    // -------------------------------------------------------------------------
    // Short ID: the ID only keeps file names unique, so a UUID is cut to its first 8 characters
    // -------------------------------------------------------------------------

    public function testUuidIsShortenedToItsFirstEightCharacters(): void
    {
        $doc = $this->makeDoc('sykepengesoeknad', 'sykepenger', '3f2a9c1e-7b4d-3e2a-9c1f-0a1b2c3d4e5f', [
            'fom' => '2026-01-05', 'tom' => '2026-01-20',
        ]);

        self::assertSame('Lars_Pettersen_260105-260120_3f2a9c1e', $this->resolver->target($doc, 'Lars_Pettersen')['basename']);
    }

    public function testFullIdOnRequest(): void
    {
        $doc = $this->makeDoc('inntektsmelding', 'FORELDREPENGER', '3F2A9C1E-7B4D-4E2A-9C1F-0A1B2C3D4E5F', [
            'startdato' => '2026-03-01',
        ]);

        self::assertSame(
            'Ole_Hansen_Inntektsmelding_Foreldrepenger_260301_3F2A9C1E-7B4D-4E2A-9C1F-0A1B2C3D4E5F',
            $this->resolver->target($doc, 'Ole_Hansen', fullId: true)['basename'],
        );
        self::assertStringEndsWith('_3F2A9C1E', $this->resolver->target($doc, 'Ole_Hansen')['basename']);
    }

    public function testAnIdThatIsNotAUuidIsKeptWhole(): void
    {
        // Sequential numbers share their leading digits, so cutting them would not keep names unique.
        $doc = $this->makeDoc('forespoersel', 'sykepenger', '1234567890123', ['opprettetTid' => '2026-07-20T08:00:00']);

        self::assertSame('Nina_Dahl_Forespoersel_260720_1234567890123', $this->resolver->target($doc, 'Nina_Dahl')['basename']);
    }

    public function testDirHasNoTrailingSlash(): void
    {
        $doc = $this->makeDoc('inntektsmelding', 'sykepenger', 'x1', [
            'innsendtTid' => '2026-01-01T00:00:00',
        ]);

        $result = $this->resolver->target($doc, 'A_B');

        self::assertStringStartsWith('/archive/', $result['dir']);
        self::assertStringEndsNotWith('/', $result['dir']);
    }
}
