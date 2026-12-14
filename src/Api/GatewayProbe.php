<?php

namespace App\Api;

use App\YtelseSource;

/**
 * One cheap list call per org and source, to see whether the whole chain works:
 * gateway, Maskinporten token with systembruker, and Altinn delegation at NAV.
 * Reports status and row count only; never the documents.
 */
final class GatewayProbe
{
    public function __construct(private readonly JsonHttp $http) {}

    /** @return array{status: int, rows: ?int, hint: string} */
    public function probe(string $orgnr, YtelseSource $source): array
    {
        // The list the archiver reads: inntektsmeldinger (HR does not archive forespørsler).
        [$path, $body] = $source->kind === 'sykepenger'
            ? ['/v1/inntektsmeldinger', ['orgnr' => $orgnr]]
            : ['/v1/inntektsmelding/hent/inntektsmeldinger', ['orgnr' => $orgnr, 'ytelseType' => $source->ytelseTypes[0]]];

        try {
            $rows = $this->http->postJson($source->baseUrl . $path, $orgnr, $body);
        } catch (ApiException $e) {
            return ['status' => $e->statusCode, 'rows' => null, 'hint' => $this->hint($e)];
        }

        return ['status' => 200, 'rows' => count($rows), 'hint' => 'OK'];
    }

    private function hint(ApiException $e): string
    {
        $why = match ($e->statusCode) {
            0       => 'Fikk ikke kontakt med gatewayen',
            401     => 'Feil eller manglende GATEWAY_API_KEY, eller NAV avviste tokenet: systembruker-claimet mangler, eller systembrukeren dekker ikke denne underenheten (IKKE_TILGANG)',
            403     => 'Ikke tillatt. Orgnr er ikke på gateway-listen, eller stien er ikke tillatt',
            502     => 'Gatewayen fikk ikke Maskinporten-token fra /maskinporten. Sjekk maskinporten_prod_api_token i NAV-API-et (abonnement på «NAV inntektsmelding plan»), og at systembrukeren i Altinn står på institusjonens orgledd (det overordnede orgnr-et), ikke en underenhet. (Mot …/nav/test er 502 ventet: /test/maskinporten har ingen NAV-plan.)',
            default => 'Uventet svar',
        };

        return "{$why} ({$e->getMessage()})";
    }
}
