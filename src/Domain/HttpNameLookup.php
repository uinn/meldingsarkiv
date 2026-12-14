<?php

declare(strict_types=1);

namespace App\Domain;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\ResponseInterface;

/**
 * Legal names by national ID from an institution's name API: POST to the configured URL (NAME_API_URL)
 * with {"nins": [...]}, answer {"data": [{"legal_surname", "legal_given_name"} | null, ...]} with one
 * entry per ID in the same order.
 *
 * prefetch() asks for up to 100 IDs per call; forFnr() answers from the run's cache and asks for
 * one ID only when it was not prefetched. No match is cached as null. Errors never contain the
 * token, an ID or a name; a failed lookup throws, so a document is never filed under a placeholder
 * because the API was briefly down.
 */
final class HttpNameLookup implements NameLookup, NamePrefetcher
{
    private const BATCH = 100;
    private const MAX_RETRY_AFTER = 60;

    /** @var array<string, ?PersonName> */
    private array $cache = [];

    /** Set once a call has failed for good: the rest of the run fails at once instead of retrying per page. */
    private ?string $broken = null;

    /** @var \Closure(int): void */
    private readonly \Closure $sleep;

    /** @param (callable(int): void)|null $sleep seconds to wait between attempts (tests pass a no-op) */
    public function __construct(
        private readonly ClientInterface $http,
        private readonly string $url,
        private readonly string $token,
        private readonly int $maxRetries = 3,
        ?callable $sleep = null,
    ) {
        $this->sleep = \Closure::fromCallable($sleep ?? static function (int $seconds): void { sleep($seconds); });
    }

    public function forFnr(string $fnr): ?PersonName
    {
        if (!self::valid($fnr)) {
            return null;
        }
        if (!array_key_exists($fnr, $this->cache)) {
            $this->fetch([$fnr]);
        }

        return $this->cache[$fnr];
    }

    /** @param iterable<string> $fnrs */
    public function prefetch(iterable $fnrs): void
    {
        $todo = [];
        foreach ($fnrs as $fnr) {
            if (self::valid($fnr) && !array_key_exists($fnr, $this->cache)) {
                $todo[$fnr] = true;
            }
        }
        foreach (array_chunk(array_keys($todo), self::BATCH) as $chunk) {
            $this->fetch(array_map('strval', $chunk));
        }
    }

    private static function valid(string $fnr): bool
    {
        return preg_match('/^\d{11}$/', $fnr) === 1;
    }

    /** @param list<string> $nins */
    private function fetch(array $nins): void
    {
        $data = $this->post($nins);
        if (!is_array($data) || !array_is_list($data) || count($data) !== count($nins)) {
            throw new \RuntimeException('name API: answer does not have one entry per ID');
        }
        foreach ($nins as $i => $nin) {
            $this->cache[$nin] = self::name($data[$i]);
        }
    }

    private static function name(mixed $entry): ?PersonName
    {
        if (!is_array($entry)) {
            return null;
        }

        return PersonName::of((string) ($entry['legal_surname'] ?? ''), (string) ($entry['legal_given_name'] ?? ''));
    }

    /** @param list<string> $nins */
    private function post(array $nins): mixed
    {
        if ($this->broken !== null) {
            throw new \RuntimeException("name API failed earlier in this run ({$this->broken}); not retried");
        }
        for ($attempt = 0; ; $attempt++) {
            $wait = 2 ** $attempt;
            try {
                $response = $this->http->request('POST', $this->url, [
                    'headers'     => ['Authorization' => 'Bearer ' . $this->token, 'Accept' => 'application/json'],
                    'json'        => ['nins' => $nins],
                    'http_errors' => false,
                    // A redirect would resend the national IDs in the body somewhere else.
                    'allow_redirects' => false,
                    'timeout'     => 30,
                    'connect_timeout' => 10,
                ]);
            } catch (ConnectException | RequestException) {
                $response = null;
            }

            $status = $response?->getStatusCode();
            if ($status === 200) {
                $json = json_decode((string) $response->getBody(), true);

                return is_array($json) ? ($json['data'] ?? null) : null;
            }
            if (in_array($status, [401, 403, 422], true)) {
                $this->fail(
                    "name API refused the request (HTTP {$status}): check NAME_API_TOKEN "
                    . 'and NAME_API_URL',
                    "HTTP {$status}",
                );
            }
            if ($status !== null && $status !== 429 && $status < 500) {
                $this->fail("name API failed with HTTP {$status}", "HTTP {$status}");
            }
            if ($attempt >= $this->maxRetries) {
                $what = $status === null ? 'connection failed' : "HTTP {$status}";
                $this->fail('name API failed after ' . ($attempt + 1) . " attempts ({$what})", $what);
            }
            if ($status === 429 && $response instanceof ResponseInterface) {
                $wait = self::retryAfter($response, $wait);
            }
            ($this->sleep)($wait);
        }
    }

    private function fail(string $message, string $reason): never
    {
        $this->broken = $reason;
        throw new \RuntimeException($message);
    }

    private static function retryAfter(ResponseInterface $response, int $default): int
    {
        $header = trim($response->getHeaderLine('Retry-After'));

        return ctype_digit($header) ? min((int) $header, self::MAX_RETRY_AFTER) : $default;
    }
}
