<?php

declare(strict_types=1);

namespace App\Domain\Pdf;

/** NAV's labels for endringsårsaker and naturalytelser (FP ref §5.1-5.2, K9 ref §6.1-6.2), keyed by Format::key(). */
final class ImHentLabels
{
    private const AARSAK = [
        'permittering'                    => 'Permittert',
        'nystilling'                      => 'Ny stilling',
        'nystillingsprosent'              => 'Ny stillingsprosent',
        'sykefravaer'                     => 'Sykefravær',
        'bonus'                           => 'Bonus',
        'ferietrekkellerutbetalingavferiepenger' => 'Ferietrekk eller utbetaling av feriepenger',
        'ferietrekk'                      => 'Ferietrekk eller utbetaling av feriepenger',
        'nyansatt'                        => 'Nyansatt',
        'mangelfullrapporteringaordning'  => 'Mangelfull rapportering i a-ordning',
        'inntektikkerapportertendaaordning' => 'Ikke rapportert enda i a-ordning',
        'tariffendring'                   => 'Tariffendring',
        'ferie'                           => 'Ferie',
        'varigloennsendring'              => 'Varig lønnsendring',
        'permisjon'                       => 'Permisjon',
    ];

    private const NATURALYTELSE = [
        'elektroniskkommunikasjon'                => 'Elektronisk kommunikasjon',
        'aksjergrunnfondsbevistilunderkurs'       => 'Aksjer grunnfondsbevis til underkurs',
        'losji'                                   => 'Losji',
        'kostdoegn'                               => 'Kostpenger døgnsats',
        'besoeksreiserhjemmetannet'               => 'Besøksreiser hjemmet annet',
        'kostbesparelseihjemmet'                  => 'Kostbesparelser i hjemmet',
        'rentefordellaan'                         => 'Rentefordel lån',
        'bil'                                     => 'Bil',
        'kostdager'                               => 'Kostpenger dager',
        'bolig'                                   => 'Bolig',
        'skattepliktigdelforsikringer'            => 'Skattepliktig del forsikringer',
        'fritransport'                            => 'Fri transport',
        'opsjoner'                                => 'Opsjoner',
        'tilskuddbarnehageplass'                  => 'Tilskudd barnehageplass',
        'annet'                                   => 'Annet',
        'bedriftsbarnehageplass'                  => 'Bedriftsbarnehageplass',
        'yrkebiltjenestligbehovkilometer'         => 'Yrkesbil tjenesteligbehov kilometer',
        'yrkebiltjenestligbehovlistepris'         => 'Yrkesbil tjenesteligbehov listepris',
        'innbetalingtilutenlandskpensjonsordning' => 'Innbetaling utenlandsk pensjonsordning',
    ];

    public static function aarsak(string $code): ?string
    {
        return self::AARSAK[Format::key($code)] ?? null;
    }

    /** fp spells ElektroniskKommunikasjon "Elektrisk kommunikasjon"; k9 "Elektronisk kommunikasjon". */
    public static function naturalytelse(string $code, bool $k9): ?string
    {
        $key = Format::key($code);
        if ($key === 'elektroniskkommunikasjon' && !$k9) {
            return 'Elektrisk kommunikasjon';
        }

        return self::NATURALYTELSE[$key] ?? null;
    }
}
