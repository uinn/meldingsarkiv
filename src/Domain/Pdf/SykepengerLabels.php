<?php

declare(strict_types=1);

namespace App\Domain\Pdf;

/** NAV's receipt-page labels for endringsårsaker, begrunnelser and naturalytelser (SP ref §4.3–4.5), keyed by Format::key(). */
final class SykepengerLabels
{
    private const AARSAK = [
        'bonus'              => 'Bonus',
        'feilregistrert'     => 'Mangelfull eller uriktig rapportering til a-ordningen',
        'ferie'              => 'Ferie',
        'ferietrekk'         => 'Ferietrekk/Utbetaling av feriepenger',
        'nyansatt'           => 'Nyansatt',
        'nystilling'         => 'Ny stilling',
        'nystillingsprosent' => 'Ny stillingsprosent',
        'permisjon'          => 'Permisjon',
        'permittering'       => 'Permittering',
        'sykefravaer'        => 'Sykefravær',
        'tariffendring'      => 'Tariffendring',
        'varigloennsendring' => 'Varig lønnsendring',
        'feilinntekt'        => 'Feil inntekt',
        'sammesomsist'       => 'Samme inntekt som sist innsending',
    ];

    /** NAV's trailing spaces (LovligFravaer, TidligereVirksomhet) are trimmed, as SP ref §4.4 says. */
    private const BEGRUNNELSE = [
        'lovligfravaer'           => 'Lovlig fravær uten lønn',
        'fravaerutengyldiggrunn'  => 'Ikke lovlig fravær',
        'arbeidopphoert'          => 'Arbeidsforholdet er avsluttet',
        'beskjedgittforsent'      => 'Beskjed om fravær gitt for sent eller sykmeldingen er ikke sendt i tide',
        'mangleropptjening'       => 'Det er ikke fire ukers opptjeningstid',
        'ikkeloenn'               => 'Det er ikke avtale om videre arbeid',
        'betvilerarbeidsufoerhet' => 'Vi betviler at ansatt er ute av stand til å jobbe',
        'ikkefravaer'             => 'Ansatt har ikke hatt fravær fra jobb',
        'streikellerlockout'      => 'Streik eller lockout',
        'permittering'            => 'Ansatt er helt eller delvis permittert',
        'fiskermedhyre'           => 'Ansatt er fisker med hyre på blad B',
        'saerregler'              => 'Ansatt skal være donor eller skal til kontrollundersøkelse som varer i mer enn 24 timer',
        'ferieelleravspasering'   => 'Mindre enn 16 dager siden arbeidet ble gjenopptatt på grunn av lovpålagt ferie eller avspasering',
        'ikkefullstillingsandel'  => 'Ansatt har ikke gjenopptatt full stilling etter forrige arbeidsgiverperiode',
        'tidligerevirksomhet'     => 'Arbeidsgiverperioden er helt eller delvis gjennomført hos tidligere virksomhet',
    ];

    private const NATURALYTELSE = [
        'elektroniskkommunikasjon'                => 'Elektronisk kommunikasjon',
        'aksjergrunnfondsbevistilunderkurs'       => 'Aksjer / grunnfondsbevis til underkurs',
        'losji'                                   => 'Losji',
        'kostdoegn'                               => 'Kost (døgn)',
        'besoeksreiserhjemmetannet'               => 'Besøksreiser i hjemmet annet',
        'kostbesparelseihjemmet'                  => 'Kostbesparelse i hjemmet',
        'rentefordellaan'                         => 'Rentefordel lån',
        'bil'                                     => 'Bil',
        'kostdager'                               => 'Kost (dager)',
        'bolig'                                   => 'Bolig',
        'skattepliktigdelforsikringer'            => 'Skattepliktig del av visse forsikringer',
        'fritransport'                            => 'Fri transport',
        'opsjoner'                                => 'Opsjoner',
        'tilskuddbarnehageplass'                  => 'Tilskudd barnehageplass',
        'bedriftsbarnehageplass'                  => 'Bedriftsbarnehageplass',
        'yrkebiltjenestligbehovkilometer'         => 'Yrkesbil tjenestebehov kilometer',
        'yrkebiltjenestligbehovlistepris'         => 'Yrkesbil tjenestebehov listepris',
        'innbetalingtilutenlandskpensjonsordning' => 'Innbetaling utenlandsk pensjonsordning',
        'annet'                                   => 'Annet',
    ];

    public static function aarsak(string $code): ?string
    {
        return self::AARSAK[Format::key($code)] ?? null;
    }

    public static function begrunnelse(string $code): ?string
    {
        return self::BEGRUNNELSE[Format::key($code)] ?? null;
    }

    public static function naturalytelse(string $code): ?string
    {
        return self::NATURALYTELSE[Format::key($code)] ?? null;
    }
}
