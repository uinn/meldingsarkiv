<?php

namespace App\Tests\Domain;

use App\Domain\HttpNameLookup;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * name API POST: legal names by national ID, 1-100 per call,
 * one entry per ID in request order, null for no match.
 */
final class HttpNameLookupTest extends TestCase
{
    private const URL = 'https://names.institusjon.example/v1/names';
    private const TOKEN = '5|secret-token-value';

    /** @var list<array{request: Request}> */
    private array $history = [];
    /** @var list<int> seconds slept */
    private array $slept = [];

    private function lookup(array $responses, int $maxRetries = 3): HttpNameLookup
    {
        $this->history = [];
        $this->slept = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new HttpNameLookup(
            new Client(['handler' => $stack]),
            self::URL,
            self::TOKEN,
            $maxRetries,
            function (int $seconds): void { $this->slept[] = $seconds; },
        );
    }

    private static function fnr(int $i): string
    {
        return sprintf('%011d', 10000000000 + $i);
    }

    private static function ok(array $data): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode(['data' => $data]));
    }

    /** @return list<string> */
    private function sentNins(int $i): array
    {
        return json_decode((string) $this->history[$i]['request']->getBody(), true)['nins'];
    }

    public function testPrefetchSendsBatchesOfAtMostHundredAndMapsLegalNames(): void
    {
        $fnrs = array_map(self::fnr(...), range(1, 150));
        $first = array_fill(0, 100, null);
        $first[0] = ['legal_surname' => 'Nordmann', 'legal_given_name' => 'Kari Anne'];
        $second = array_fill(0, 50, null);
        $second[49] = ['legal_surname' => 'Ødegård', 'legal_given_name' => 'Bjørn-Åge'];
        $lookup = $this->lookup([self::ok($first), self::ok($second)]);

        $lookup->prefetch($fnrs);

        $this->assertCount(2, $this->history);
        $this->assertSame(array_slice($fnrs, 0, 100), $this->sentNins(0));
        $this->assertSame(array_slice($fnrs, 100), $this->sentNins(1));
        $req = $this->history[0]['request'];
        $this->assertSame('POST', $req->getMethod());
        $this->assertSame('https://names.institusjon.example/v1/names', (string) $req->getUri());
        $this->assertSame('Bearer ' . self::TOKEN, $req->getHeaderLine('Authorization'));
        $this->assertSame('application/json', $req->getHeaderLine('Accept'));
        $this->assertStringStartsWith('application/json', $req->getHeaderLine('Content-Type'));

        // Surname and given name kept apart (files use surname first, the PDF given name first);
        // answers come from the cache.
        $this->assertSame('Nordmann Kari Anne', $lookup->forFnr(self::fnr(1))->surnameFirst());
        $this->assertSame('Kari Anne Nordmann', $lookup->forFnr(self::fnr(1))->givenFirst());
        $this->assertSame('Ødegård Bjørn-Åge', $lookup->forFnr(self::fnr(150))->surnameFirst());
        $this->assertNull($lookup->forFnr(self::fnr(2)), 'no match is cached as null');
        $this->assertCount(2, $this->history, 'no extra calls for prefetched IDs');
    }

    public function testPrefetchSkipsDuplicatesAlreadyKnownAndInvalidIds(): void
    {
        $lookup = $this->lookup([self::ok([null]), self::ok([null])]);
        $lookup->prefetch([self::fnr(1), self::fnr(1), '123', 'abcdefghijk', '']);
        $this->assertSame([self::fnr(1)], $this->sentNins(0));

        $lookup->prefetch([self::fnr(1), self::fnr(2)]);
        $this->assertSame([self::fnr(2)], $this->sentNins(1), 'IDs already looked up are not sent again');

        $lookup->prefetch(['1234567890', self::fnr(1)]);
        $this->assertCount(2, $this->history, 'nothing new to ask: no call');
    }

    public function testForFnrAsksForOneUnknownIdAndCachesIt(): void
    {
        $lookup = $this->lookup([self::ok([['legal_surname' => 'Hansen', 'legal_given_name' => 'Ole']])]);

        $this->assertSame('Hansen Ole', $lookup->forFnr(self::fnr(7))?->surnameFirst());
        $this->assertSame('Hansen Ole', $lookup->forFnr(self::fnr(7))?->surnameFirst());
        $this->assertCount(1, $this->history);
        $this->assertSame([self::fnr(7)], $this->sentNins(0));
    }

    public function testInvalidIdIsNullWithoutACall(): void
    {
        $lookup = $this->lookup([]);
        $this->assertNull($lookup->forFnr(''));
        $this->assertNull($lookup->forFnr('0101701234'));
        $this->assertNull($lookup->forFnr('0101701234X'));
        $this->assertCount(0, $this->history);
    }

    public function testRetriesHonouringRetryAfterOn429AndBackingOffOn503AndConnectionErrors(): void
    {
        $lookup = $this->lookup([
            new Response(429, ['Retry-After' => '7']),
            new Response(503, [], '{"error":"HR source unavailable"}'),
            new ConnectException('down', new Request('POST', 'https://names.institusjon.example/v1/names')),
            self::ok([['legal_surname' => 'Hansen', 'legal_given_name' => 'Ole']]),
        ]);

        $this->assertSame('Hansen Ole', $lookup->forFnr(self::fnr(3))?->surnameFirst());
        $this->assertCount(4, $this->history);
        $this->assertSame(7, $this->slept[0], 'Retry-After is honoured');
        $this->assertCount(3, $this->slept);
    }

    public function testRetryAfterIsCapped(): void
    {
        $lookup = $this->lookup([new Response(429, ['Retry-After' => '3600']), self::ok([null])]);
        $lookup->forFnr(self::fnr(3));
        $this->assertSame(60, $this->slept[0]);
    }

    public function testGivesUpAfterMaxRetriesWithoutLeakingTokenOrIds(): void
    {
        $lookup = $this->lookup([new Response(503), new Response(503), new Response(503)], maxRetries: 2);
        try {
            $lookup->forFnr(self::fnr(4));
            $this->fail('expected an exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('503', $e->getMessage());
            $this->assertStringNotContainsString(self::fnr(4), $e->getMessage());
            $this->assertStringNotContainsString('secret-token', $e->getMessage());
        }
        $this->assertCount(3, $this->history);
    }

    /** @return array<string, array{int}> */
    public static function fatalStatuses(): array
    {
        return ['401' => [401], '403' => [403], '422' => [422]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('fatalStatuses')]
    public function testAuthAndValidationErrorsFailAtOnceAndNameTheConfigKey(int $status): void
    {
        $lookup = $this->lookup([new Response($status, [], '{"message":"x"}')]);
        try {
            $lookup->forFnr(self::fnr(5));
            $this->fail('expected an exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString((string) $status, $e->getMessage());
            $this->assertStringContainsString('NAME_API_TOKEN', $e->getMessage());
            $this->assertStringContainsString('NAME_API_URL', $e->getMessage());
            $this->assertStringContainsString('name API', $e->getMessage());
            $this->assertStringNotContainsString('secret-token', $e->getMessage());
            $this->assertStringNotContainsString(self::fnr(5), $e->getMessage());
        }
        $this->assertCount(1, $this->history, 'no retry');
        $this->assertSame([], $this->slept);
    }

    public function testAnswerWithTheWrongNumberOfEntriesIsAnError(): void
    {
        $lookup = $this->lookup([self::ok([null, null])]);
        $this->expectException(\RuntimeException::class);
        $lookup->forFnr(self::fnr(6));
    }

    public function testEntryWithoutSurnameGivesTheGivenNameAsIs(): void
    {
        $lookup = $this->lookup([self::ok([
            ['legal_surname' => '', 'legal_given_name' => 'Ole'],
            ['legal_surname' => '', 'legal_given_name' => ''],
        ])]);
        $lookup->prefetch([self::fnr(8), self::fnr(9)]);
        $this->assertSame('Ole', $lookup->forFnr(self::fnr(8))?->givenFirst());
        $this->assertNull($lookup->forFnr(self::fnr(9)));
    }

    public function testAnswerWithoutDataIsAnError(): void
    {
        $lookup = $this->lookup([new Response(200, [], '{"message":"ok"}')]);
        $this->expectException(\RuntimeException::class);
        $lookup->forFnr(self::fnr(6));
    }

    public function testOtherClientErrorsAreNotRetried(): void
    {
        $lookup = $this->lookup([new Response(404)]);
        try {
            $lookup->forFnr(self::fnr(6));
            $this->fail('expected an exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('404', $e->getMessage());
        }
        $this->assertCount(1, $this->history);
    }

    public function testRedirectsAreNotFollowed(): void
    {
        // A redirect would resend the national IDs in the body to another place.
        $lookup = $this->lookup([new Response(307, ['Location' => 'http://elsewhere.example/x']), self::ok([null])]);
        $this->expectException(\RuntimeException::class);
        try {
            $lookup->forFnr(self::fnr(6));
        } finally {
            $this->assertCount(1, $this->history);
        }
    }

    public function testAfterAFailedLookupTheRestOfTheRunFailsAtOnce(): void
    {
        $lookup = $this->lookup([new Response(503), new Response(503), self::ok([null])], maxRetries: 1);
        try {
            $lookup->forFnr(self::fnr(1));
            $this->fail('expected an exception');
        } catch (\RuntimeException) {
        }
        $this->assertCount(2, $this->history);

        try {
            $lookup->forFnr(self::fnr(2));
            $this->fail('expected an exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('earlier', $e->getMessage());
        }
        $this->assertCount(2, $this->history, 'no new call: an outage does not cost every page its retries');
    }

    public function testARefusedTokenAlsoStopsFurtherCalls(): void
    {
        $lookup = $this->lookup([new Response(401), self::ok([null])]);
        try { $lookup->forFnr(self::fnr(1)); } catch (\RuntimeException) {}
        try { $lookup->forFnr(self::fnr(2)); } catch (\RuntimeException) {}
        $this->assertCount(1, $this->history);
    }

    public function testBackoffDoublesBetweenAttempts(): void
    {
        $lookup = $this->lookup([new Response(503), new Response(503), new Response(503), self::ok([null])]);
        $lookup->forFnr(self::fnr(1));
        $this->assertSame([1, 2, 4], $this->slept);
    }
}
