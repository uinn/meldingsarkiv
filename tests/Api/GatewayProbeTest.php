<?php

namespace App\Tests\Api;

use App\Api\GatewayProbe;
use App\Api\JsonHttp;
use App\YtelseSource;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class GatewayProbeTest extends TestCase
{
    private array $history = [];

    private function probe(array $responses): GatewayProbe
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new GatewayProbe(new JsonHttp(new Client(['handler' => $stack]), 'key', 1, fn(int $a) => null));
    }

    private function source(string $kind): YtelseSource
    {
        return new YtelseSource(
            id: $kind === 'sykepenger' ? 'sykepenger' : 'foreldrepenger',
            baseUrl: $kind === 'sykepenger' ? 'https://gw/nav/sykepenger' : 'https://gw/nav/fp',
            altinnResource: 'r',
            kind: $kind,
            ytelseTypes: $kind === 'sykepenger' ? [] : ['FORELDREPENGER', 'SVANGERSKAPSPENGER'],
            enabled: true,
        );
    }

    public function test_sykepenger_probe_lists_inntektsmeldinger_for_the_org(): void
    {
        $result = $this->probe([new Response(200, [], '[{"loepenr":1},{"loepenr":2}]')])
            ->probe('911031981', $this->source('sykepenger'));

        $req = $this->history[0]['request'];
        $this->assertSame('POST', $req->getMethod());
        $this->assertSame('https://gw/nav/sykepenger/v1/inntektsmeldinger', (string) $req->getUri());
        $this->assertSame(['orgnr' => '911031981'], json_decode((string) $req->getBody(), true));
        $this->assertSame('911031981', $req->getHeaderLine('X-Org-Nr'));
        $this->assertSame(['status' => 200, 'rows' => 2, 'hint' => 'OK'], $result);
    }

    public function test_im_hent_probe_uses_the_first_ytelse_type(): void
    {
        $this->probe([new Response(200, [], '[]')])->probe('911031981', $this->source('im-hent'));

        $req = $this->history[0]['request'];
        $this->assertSame('https://gw/nav/fp/v1/inntektsmelding/hent/inntektsmeldinger', (string) $req->getUri());
        $this->assertSame(
            ['orgnr' => '911031981', 'ytelseType' => 'FORELDREPENGER'],
            json_decode((string) $req->getBody(), true),
        );
    }

    public function test_502_points_at_the_nav_plan_key_and_systembruker(): void
    {
        $result = $this->probe([new Response(502, [], 'Kunne ikke hente Maskinporten-token')])
            ->probe('911031981', $this->source('sykepenger'));

        $this->assertSame(502, $result['status']);
        $this->assertNull($result['rows']);
        // The token comes from /maskinporten via the NAV API's key on the NAV plan; the systembruker sits on the orgledd.
        $this->assertStringContainsString('maskinporten_prod_api_token', $result['hint']);
        $this->assertStringContainsString('NAV inntektsmelding plan', $result['hint']);
        $this->assertStringContainsString('orgledd', $result['hint']);
        $this->assertStringContainsString('test', $result['hint'], 'on /nav/test every call gives 502 by design');
        $this->assertStringContainsString('Kunne ikke hente Maskinporten-token', $result['hint']);
    }

    public function test_403_and_401_get_their_own_hints(): void
    {
        $probe = $this->probe([new Response(403, [], 'nope'), new Response(401, [], '')]);

        // 403 comes only from the gateway. NAV answers 401 for missing Altinn rights, so that case belongs there.
        $hint403 = $probe->probe('911031981', $this->source('sykepenger'))['hint'];
        $this->assertStringContainsString('gateway-listen', $hint403);
        $this->assertStringNotContainsString('delegert', $hint403);

        $hint401 = $probe->probe('911031981', $this->source('sykepenger'))['hint'];
        $this->assertStringContainsString('token', $hint401);
        $this->assertStringContainsString('underenhet', $hint401);
    }

    // Gravitee itself answers 401 for a missing or wrong API key, so that is the first thing to check.
    public function test_401_mentions_the_gateway_api_key(): void
    {
        $result = $this->probe([new Response(401, [], '')])->probe('911031981', $this->source('sykepenger'));

        $this->assertStringContainsString('GATEWAY_API_KEY', $result['hint']);
    }

    public function test_transport_failure_is_reported_not_thrown(): void
    {
        $result = $this->probe([new ConnectException('no route', new Request('POST', 'https://gw'))])
            ->probe('911031981', $this->source('sykepenger'));

        $this->assertSame(0, $result['status']);
        $this->assertStringContainsString('no route', $result['hint']);
    }
}
