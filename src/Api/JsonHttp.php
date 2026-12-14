<?php

namespace App\Api;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\Request;

/**
 * HTTP client for NAV's APIs through IntArk's Gravitee gateway.
 *
 * Every call carries the gateway API key and the orgnr. Gravitee fetches the Maskinporten token
 * with the systembruker claim for that orgnr; this app never talks to Maskinporten.
 */
class JsonHttp
{
    private readonly \Closure $sleep;

    /**
     * @param string $apiKey     Gravitee API key, sent as X-Gravitee-Api-Key.
     * @param int    $maxRetries Maximum number of attempts (including the first).
     * @param callable(int):void|null $sleep
     *     Called between retries. Receives the 1-based attempt index
     *     ($attempt = 1 after the first failed try, 2 after the second, etc.).
     *     Defaults to an exponential back-off starting at ~100 ms.
     */
    public function __construct(
        private readonly ClientInterface $http,
        private readonly string $apiKey,
        private readonly int $maxRetries = 3,
        ?callable $sleep = null,
    ) {
        $this->sleep = $sleep !== null
            ? \Closure::fromCallable($sleep)
            : static function (int $attempt): void {
                usleep(2 ** ($attempt - 1) * 100_000);
            };
    }

    /**
     * POST a JSON body; returns decoded assoc array.
     *
     * @param array<mixed> $body
     * @return array<mixed>
     */
    public function postJson(string $url, string $orgnr, array $body): array
    {
        $request = new Request('POST', $url, $this->headers($orgnr, [
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json',
        ]), json_encode($body, JSON_THROW_ON_ERROR));

        $raw = $this->sendWithRetry($request);
        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * GET a JSON resource; returns decoded assoc array.
     *
     * @return array<mixed>
     */
    public function getJson(string $url, string $orgnr): array
    {
        $request = new Request('GET', $url, $this->headers($orgnr, ['Accept' => 'application/json']));

        $raw = $this->sendWithRetry($request);
        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * GET a binary resource (e.g. PDF); returns raw response bytes.
     */
    public function getBytes(
        string $url,
        string $orgnr,
        string $accept = 'application/pdf',
    ): string {
        $request = new Request('GET', $url, $this->headers($orgnr, ['Accept' => $accept]));

        return $this->sendWithRetry($request);
    }

    /**
     * @param array<string, string> $extra
     * @return array<string, string>
     */
    private function headers(string $orgnr, array $extra): array
    {
        return ['X-Gravitee-Api-Key' => $this->apiKey, 'X-Org-Nr' => $orgnr] + $extra;
    }

    /**
     * Sends $request up to $maxRetries times, retrying on 5xx or transport errors.
     * Throws ApiException on 4xx, or after exhausting retries on 5xx.
     */
    private function sendWithRetry(Request $request): string
    {
        $lastStatus = 0;
        $lastBody   = '';

        for ($attempt = 0; $attempt < $this->maxRetries; $attempt++) {
            if ($attempt > 0) {
                ($this->sleep)($attempt);
            }

            try {
                $response = $this->http->send($request, ['http_errors' => false]);
            } catch (TransferException $e) {
                // Connection/transport failure — retry
                $lastStatus = 0;
                $lastBody   = $e->getMessage();
                continue;
            }

            $status = $response->getStatusCode();
            $body   = (string) $response->getBody();

            if ($status >= 200 && $status < 300) {
                return $body;
            }

            if ($status >= 400 && $status < 500) {
                // Client errors: fail immediately, no retry
                throw new ApiException($status, $body);
            }

            // 5xx: record and retry
            $lastStatus = $status;
            $lastBody   = $body;
        }

        throw new ApiException($lastStatus, $lastBody, "after {$this->maxRetries} attempts");
    }
}
