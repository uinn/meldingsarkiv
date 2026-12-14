<?php

namespace App\Tests;

use PHPUnit\Framework\TestCase;

/**
 * docs/altinn/altinn.sh --dry-run must target the right host, scope and body, and never leak the API key.
 */
final class AltinnHelperTest extends TestCase
{
    private const SH = __DIR__ . '/../docs/altinn/altinn.sh';
    private const GATEWAY = 'https://gw-test.intark.uh-it.no';
    private const CLIENT = '00000000-0000-4000-8000-000000000001';

    /** A filled-in copy of the docs/altinn/system.json template. */
    private string $system;

    protected function setUp(): void
    {
        $this->system = (string) tempnam(sys_get_temp_dir(), 'system');
        file_put_contents($this->system, AltinnSystemBodyTest::filled('999999999', self::CLIENT));
    }

    protected function tearDown(): void
    {
        @unlink($this->system);
    }

    /** Settings every run needs: no env file, the filled system file, the gateway and the party. */
    private function base(): string
    {
        return 'ALTINN_ENV_FILE=/dev/null ALTINN_SYSTEM_FILE=' . escapeshellarg($this->system)
            . ' GATEWAY_URL=' . self::GATEWAY . ' ALTINN_PARTY_ORGNO=999999999';
    }

    /** @return array{0: string, 1: int} output and exit code */
    private function sh(string $env, string $args): array
    {
        exec("$env bash " . escapeshellarg(self::SH) . " $args 2>&1", $out, $code);

        return [implode("\n", $out), $code];
    }

    private function dry(string $args): string
    {
        [$o, $code] = $this->sh($this->base() . ' GATEWAY_API_KEY=secret-key MP_CLIENT_ID=' . self::CLIENT, "--dry-run $args");
        self::assertSame(0, $code, $o);

        return $o;
    }

    public function testRegisterSystemPostsCommittedBodyWithWriteScope(): void
    {
        $o = $this->dry('register-system');
        self::assertStringContainsString('POST ' . self::GATEWAY . '/maskinporten', $o);
        self::assertStringContainsString('POST https://platform.altinn.no/authentication/api/v1/systemregister/vendor', $o);
        self::assertStringContainsString('scope: altinn:authentication/systemregister.write', $o);
        self::assertStringContainsString('iss: ' . self::CLIENT, $o);
        self::assertStringContainsString('"999999999_inntektsmelding-arkiv"', $o);
        self::assertStringNotContainsString('secret-key', $o);
    }

    public function testRequestSystemuserUsesRightsFromBody(): void
    {
        $o = $this->dry('request-systemuser');
        self::assertStringContainsString('POST https://platform.altinn.no/authentication/api/v1/systemuser/request/vendor', $o);
        self::assertStringContainsString('scope: altinn:authentication/systemuser.request.write', $o);
        self::assertStringContainsString('"partyOrgNo": "999999999"', $o);
        self::assertStringContainsString('"integrationTitle": "Testhøgskolen inntektsmelding-arkiv"', $o);
        self::assertStringContainsString('nav_sykdom-i-familien_inntektsmelding', $o);
        self::assertStringContainsString('"accessPackages": []', $o);
    }

    public function testRequestSystemuserNeedsPartyOrgno(): void
    {
        $env = 'ALTINN_ENV_FILE=/dev/null ALTINN_SYSTEM_FILE=' . escapeshellarg($this->system) . ' GATEWAY_URL=' . self::GATEWAY
            . ' GATEWAY_API_KEY=k';
        [$o, $code] = $this->sh($env, '--dry-run request-systemuser');
        self::assertSame(2, $code, $o);
        self::assertStringContainsString('ALTINN_PARTY_ORGNO', $o);
        [$o, $code] = $this->sh($env . ' ALTINN_PARTY_ORGNO=12345', '--dry-run request-systemuser');
        self::assertSame(2, $code, $o);
        self::assertStringContainsString('9 sifre', $o);
    }

    public function testGatewayUrlIsRequiredAndHttps(): void
    {
        $env = 'ALTINN_ENV_FILE=/dev/null ALTINN_SYSTEM_FILE=' . escapeshellarg($this->system) . ' GATEWAY_API_KEY=k';
        [$o, $code] = $this->sh($env, '--dry-run token nav:helseytelser/sykepenger');
        self::assertNotSame(0, $code, $o);
        self::assertStringContainsString('Mangler GATEWAY_URL', $o);
        [$o, $code] = $this->sh($env . ' GATEWAY_URL=http://gw-test.intark.uh-it.no', '--dry-run token nav:helseytelser/sykepenger');
        self::assertNotSame(0, $code, $o);
        self::assertStringContainsString('https://', $o);
    }

    public function testUnfilledTemplateIsRefused(): void
    {
        $env = 'ALTINN_ENV_FILE=/dev/null GATEWAY_URL=' . self::GATEWAY . ' GATEWAY_API_KEY=k ALTINN_PARTY_ORGNO=999999999';
        foreach (['register-system', 'get-system', 'request-systemuser', 'list-systemusers'] as $cmd) {
            [$o, $code] = $this->sh($env, "--dry-run $cmd");
            self::assertSame(2, $code, "$cmd: $o");
            self::assertStringContainsString('SETT_INN', $o, $cmd);
        }
        // Without a client id from the file, token needs MP_CLIENT_ID.
        [$o, $code] = $this->sh($env, '--dry-run token nav:helseytelser/sykepenger');
        self::assertNotSame(0, $code, $o);
        self::assertStringContainsString('Mangler MP_CLIENT_ID', $o);
    }

    public function testGetRequestUsesReadScope(): void
    {
        $o = $this->dry('get-request 123e4567-e89b-12d3-a456-426614174000');
        self::assertStringContainsString('GET https://platform.altinn.no/authentication/api/v1/systemuser/request/vendor/123e4567-e89b-12d3-a456-426614174000', $o);
        self::assertStringContainsString('scope: altinn:authentication/systemuser.request.read', $o);
    }

    public function testAcceptsMaskinportenApiKeyAliasAndDefaultsClientIdFromBody(): void
    {
        [$o, $code] = $this->sh($this->base() . ' MASKINPORTEN_API_KEY=secret-key', '--dry-run token altinn:authentication/systemregister.write');
        self::assertSame(0, $code, $o);
        self::assertStringContainsString('iss: ' . self::CLIENT, $o);
        self::assertStringNotContainsString('secret-key', $o);
    }

    public function testSecretsNeverGoOnCurlCommandLine(): void
    {
        $src = (string) file_get_contents(self::SH);
        self::assertDoesNotMatchRegularExpression('/curl[^\n]*\$(GATEWAY_API_KEY|bearer|mp|t)\b/', $src);
        self::assertDoesNotMatchRegularExpression('/-H "(Authorization|X-Gravitee-Api-Key): \$/', $src);
    }

    /** Runs the script live against the fake curl in tests/fixtures/fake-curl. */
    private function fake(string $args, array $env): array
    {
        $log = tempnam(sys_get_temp_dir(), 'fakecurl');
        $env += ['FAKE_CURL_LOG' => $log, 'ALTINN_ENV_FILE' => '/dev/null', 'GATEWAY_API_KEY' => 'k',
            'ALTINN_SYSTEM_FILE' => $this->system, 'GATEWAY_URL' => self::GATEWAY, 'ALTINN_PARTY_ORGNO' => '999999999'];
        $prefix = 'PATH=' . escapeshellarg(__DIR__ . '/fixtures/fake-curl:' . getenv('PATH'));
        foreach ($env as $k => $v) {
            $prefix .= " $k=" . escapeshellarg((string) $v);
        }
        exec("$prefix bash " . escapeshellarg(self::SH) . " $args 2>&1", $out, $code);
        $calls = file($log, FILE_IGNORE_NEW_LINES) ?: [];
        unlink($log);

        return [implode("\n", $out), $code, $calls];
    }

    public function testRegisterSystem400PrintsProblemJsonWithHintAndFails(): void
    {
        $problem = '{"validationErrors":[{"code":2,"detail":"The system id already exists"}]}';
        [$o, $code] = $this->fake('register-system', ['FAKE_STATUS_API' => 400, 'FAKE_BODY_API' => $problem]);
        self::assertNotSame(0, $code);
        self::assertStringContainsString('HTTP 400', $o);
        self::assertStringContainsString('"code": 2', $o);
        self::assertStringContainsString('finnes alt', $o);
    }

    public function testRequestSystemuserErrorPrintsProblemJsonAndFails(): void
    {
        $problem = '{"title":"SystemUser_AlreadyExists","detail":"already approved"}';
        [$o, $code] = $this->fake('request-systemuser', ['FAKE_STATUS_API' => 409, 'FAKE_BODY_API' => $problem]);
        self::assertNotSame(0, $code);
        self::assertStringContainsString('SystemUser_AlreadyExists', $o);
    }

    public function testGetRequestShowsEscalatedAndTimedOut(): void
    {
        $body = '{"id":"r1","status":"New","confirmUrl":"u","created":"c","partyOrgNo":"999999999","systemId":"s","escalated":true,"timedOut":false}';
        [$o, $code] = $this->fake('get-request r1', ['FAKE_BODY_API' => $body]);
        self::assertSame(0, $code, $o);
        self::assertStringContainsString('"escalated": true', $o);
        self::assertStringContainsString('"timedOut": false', $o);
    }

    public function testListSystemsFailsOnNon2xx(): void
    {
        [, $code] = $this->fake('list-systems', ['FAKE_STATUS_API' => 403, 'FAKE_BODY_API' => '{"title":"Forbidden"}']);
        self::assertNotSame(0, $code);
    }

    public function testTokenFailureStopsBeforeAnyAltinnCall(): void
    {
        [$o, $code, $calls] = $this->fake('get-system', ['FAKE_STATUS_MP' => 401, 'ALTINN_RAW_TOKEN' => 1]);
        self::assertNotSame(0, $code);
        self::assertStringContainsString('401', $o);
        self::assertCount(1, $calls, implode("\n", $calls));
        self::assertStringEndsWith('/maskinporten', $calls[0]);
    }

    public function testTokenPathAndMethodAreConfigurable(): void
    {
        [$o, $code] = $this->sh($this->base() . ' GATEWAY_API_KEY=k TOKEN_PATH=/test/maskinporten TOKEN_METHOD=GET',
            '--dry-run token nav:helseytelser/sykepenger');
        self::assertSame(0, $code, $o);
        self::assertStringContainsString('GET ' . self::GATEWAY . '/test/maskinporten', $o);
    }

    public function testLiveTokenCallUsesConfiguredPathAndMethod(): void
    {
        [, $code, $calls] = $this->fake('token nav:helseytelser/sykepenger', ['TOKEN_PATH' => '/test/maskinporten', 'TOKEN_METHOD' => 'GET']);
        self::assertSame(0, $code);
        self::assertSame([self::GATEWAY . '/test/maskinporten'], $calls);
    }

    public function testUnknownCommandFails(): void
    {
        exec('ALTINN_ENV_FILE=/dev/null bash ' . escapeshellarg(self::SH) . ' nope 2>&1', $out, $code);
        self::assertSame(2, $code);
    }
}
