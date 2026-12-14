<?php

namespace App\Tests\Api;

use App\Api\ApiException;
use App\Api\JsonHttp;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class JsonHttpTest extends TestCase
{
    private function makeClient(array $responses, array &$history, int $maxRetries = 3): JsonHttp
    {
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $http = new Client(['handler' => $stack]);

        $noopSleep = function (int $attempt): void {};

        return new JsonHttp($http, 'test-api-key', $maxRetries, $noopSleep);
    }

    // -----------------------------------------------------------------------
    // postJson: sends API key + orgnr + JSON body, returns decoded array
    // -----------------------------------------------------------------------

    public function testPostJsonSendsGatewayHeadersAndJsonBody(): void
    {
        $history = [];
        $client = $this->makeClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['id' => 42])),
        ], $history);

        $result = $client->postJson(
            'https://api.nav.no/inntektsmelding',
            '911031981',
            ['dato' => '2024-01-01']
        );

        $this->assertSame(['id' => 42], $result);

        $req = $history[0]['request'];
        $this->assertSame('test-api-key', $req->getHeaderLine('X-Gravitee-Api-Key'));
        $this->assertSame('911031981', $req->getHeaderLine('X-Org-Nr'));
        $this->assertFalse($req->hasHeader('Authorization'));
        $this->assertSame('application/json', $req->getHeaderLine('Content-Type'));
        $this->assertSame('application/json', $req->getHeaderLine('Accept'));
        $this->assertSame('POST', $req->getMethod());
        $this->assertSame(['dato' => '2024-01-01'], json_decode((string) $req->getBody(), true));
    }

    // -----------------------------------------------------------------------
    // getJson: sends API key + orgnr, returns decoded array
    // -----------------------------------------------------------------------

    public function testGetJsonSendsGatewayHeadersAndReturnsDecodedArray(): void
    {
        $history = [];
        $client = $this->makeClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['status' => 'ok'])),
        ], $history);

        $result = $client->getJson('https://api.nav.no/resource', '911031981');

        $this->assertSame(['status' => 'ok'], $result);

        $req = $history[0]['request'];
        $this->assertSame('test-api-key', $req->getHeaderLine('X-Gravitee-Api-Key'));
        $this->assertSame('911031981', $req->getHeaderLine('X-Org-Nr'));
        $this->assertFalse($req->hasHeader('Authorization'));
        $this->assertSame('application/json', $req->getHeaderLine('Accept'));
        $this->assertSame('GET', $req->getMethod());
    }

    // -----------------------------------------------------------------------
    // getBytes: returns raw bytes, sends correct Accept header
    // -----------------------------------------------------------------------

    public function testGetBytesReturnsRawBytesWithCorrectAcceptHeader(): void
    {
        $pdfBytes = '%PDF-1.4 binary content';
        $history = [];
        $client = $this->makeClient([
            new Response(200, ['Content-Type' => 'application/pdf'], $pdfBytes),
        ], $history);

        $result = $client->getBytes('https://api.nav.no/doc.pdf', '911031981');

        $this->assertSame($pdfBytes, $result);

        $req = $history[0]['request'];
        $this->assertSame('test-api-key', $req->getHeaderLine('X-Gravitee-Api-Key'));
        $this->assertSame('911031981', $req->getHeaderLine('X-Org-Nr'));
        $this->assertFalse($req->hasHeader('Authorization'));
        $this->assertSame('application/pdf', $req->getHeaderLine('Accept'));
        $this->assertSame('GET', $req->getMethod());
    }

    public function testGetBytesCustomAcceptHeader(): void
    {
        $history = [];
        $client = $this->makeClient([
            new Response(200, ['Content-Type' => 'application/xml'], '<xml/>'),
        ], $history);

        $client->getBytes('https://api.nav.no/data.xml', '911031981', 'application/xml');

        $req = $history[0]['request'];
        $this->assertSame('application/xml', $req->getHeaderLine('Accept'));
    }

    // -----------------------------------------------------------------------
    // Retry: 503 then 200 succeeds after one retry (2 requests total)
    // -----------------------------------------------------------------------

    public function testRetryOn503ThenSucceeds(): void
    {
        $history = [];
        $client = $this->makeClient([
            new Response(503, [], 'Service Unavailable'),
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['ok' => true])),
        ], $history);

        $result = $client->postJson(
            'https://api.nav.no/inntektsmelding',
            '911031981',
            []
        );

        $this->assertSame(['ok' => true], $result);
        $this->assertCount(2, $history, '503 then 200: expected exactly 2 requests (1 retry)');
    }

    // -----------------------------------------------------------------------
    // Retry exhausted: three 503s throw ApiException with statusCode=503
    // -----------------------------------------------------------------------

    public function testThreeConsecutive503sThrowApiException(): void
    {
        $history = [];
        $client = $this->makeClient([
            new Response(503, [], 'Service Unavailable'),
            new Response(503, [], 'Service Unavailable'),
            new Response(503, [], 'Service Unavailable'),
        ], $history, maxRetries: 3);

        $this->expectException(ApiException::class);

        try {
            $client->postJson('https://api.nav.no/inntektsmelding', '911031981', []);
        } catch (ApiException $e) {
            $this->assertSame(503, $e->statusCode);
            $this->assertCount(3, $history, 'Expected 3 attempts before giving up');
            throw $e;
        }
    }

    // -----------------------------------------------------------------------
    // 4xx: throws ApiException immediately (no retry), captures body
    // -----------------------------------------------------------------------

    public function test400ThrowsApiExceptionImmediatelyWithBody(): void
    {
        $errorBody = json_encode(['error' => 'bad request', 'detail' => 'missing field']);
        $history = [];
        $client = $this->makeClient([
            new Response(400, ['Content-Type' => 'application/json'], $errorBody),
        ], $history);

        $this->expectException(ApiException::class);

        try {
            $client->postJson('https://api.nav.no/inntektsmelding', '911031981', []);
        } catch (ApiException $e) {
            $this->assertSame(400, $e->statusCode);
            $this->assertSame($errorBody, $e->responseBody);
            $this->assertCount(1, $history, '400 should not be retried');
            throw $e;
        }
    }

    public function test404ThrowsApiExceptionImmediately(): void
    {
        $history = [];
        $client = $this->makeClient([
            new Response(404, [], 'Not Found'),
        ], $history);

        $this->expectException(ApiException::class);

        try {
            $client->getJson('https://api.nav.no/missing', '911031981');
        } catch (ApiException $e) {
            $this->assertSame(404, $e->statusCode);
            $this->assertCount(1, $history, '404 should not be retried');
            throw $e;
        }
    }

    // -----------------------------------------------------------------------
    // ApiException carries statusCode and responseBody as readonly props
    // -----------------------------------------------------------------------

    public function testApiExceptionProperties(): void
    {
        $ex = new ApiException(422, 'Unprocessable Entity body here');
        $this->assertSame(0, $ex->getCode());        // NEW: getCode() must be 0
        $this->assertSame(422, $ex->statusCode);
        $this->assertSame('Unprocessable Entity body here', $ex->responseBody);
        $this->assertInstanceOf(\RuntimeException::class, $ex);
    }

    // -----------------------------------------------------------------------
    // Sleep callable receives 1-based attempt index on retries
    // -----------------------------------------------------------------------

    public function testSleepCalledWithAttemptIndexOnRetries(): void
    {
        $sleepArgs = [];
        $sleep = function (int $attempt) use (&$sleepArgs): void {
            $sleepArgs[] = $attempt;
        };

        $mock = new MockHandler([
            new Response(503, [], 'Service Unavailable'),
            new Response(503, [], 'Service Unavailable'),
            new Response(503, [], 'Service Unavailable'),
        ]);
        $stack = HandlerStack::create($mock);
        $http = new Client(['handler' => $stack]);

        $client = new JsonHttp($http, 'test-api-key', 3, $sleep);

        try {
            $client->postJson('https://api.nav.no/inntektsmelding', '911031981', []);
        } catch (ApiException) {
            // Expected: all retries exhausted
        }

        $this->assertCount(2, $sleepArgs, 'Sleep should be called exactly twice (between attempts)');
        $this->assertSame([1, 2], $sleepArgs, 'Sleep should receive 1-based attempt indices');
    }
}
