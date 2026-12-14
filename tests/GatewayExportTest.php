<?php

namespace App\Tests;

use App\Source\ImHentSource;
use App\Source\SykepengerSource;
use PHPUnit\Framework\TestCase;

/**
 * The Gravitee export only lets through the calls the archiver makes. This keeps the two in step:
 * a new endpoint in a source must also be opened in docs/gravitee/eksempel/nav-inntektsmeldinger.json.
 */
final class GatewayExportTest extends TestCase
{
    private const EXPORT = __DIR__ . '/../docs/gravitee/eksempel/nav-inntektsmeldinger.json';
    private const INPUT = __DIR__ . '/fixtures/gravitee/nav-inntektsmeldinger-1-2.sanitized.json';
    private const GATEWAY = 'https://gw-INSTITUSJON.intark.uh-it.no';

    /** route prefix => source class */
    private const ROUTES = [
        '/sykepenger/'      => SykepengerSource::class,
        '/test/sykepenger/' => SykepengerSource::class,
        '/fp/'              => ImHentSource::class,
        '/test/fp/'         => ImHentSource::class,
        '/k9/'              => ImHentSource::class,
        '/test/k9/'         => ImHentSource::class,
    ];

    /** @return list<array{string, string}> [method, path] */
    private function callsOf(string $class): array
    {
        $calls = [];
        foreach ((new \ReflectionClass($class))->getConstant('DOCTYPES') as $def) {
            if ($class === SykepengerSource::class) {
                $calls[] = ['POST', $def['path']];
                if ($def['pdfPath'] !== null) {
                    $calls[] = ['GET', $def['pdfPath']];
                }
            } else {
                $calls[] = ['POST', $def['listPath']];
                $calls[] = ['GET', $def['getPath']];
            }
        }

        return array_map(fn(array $c) => [$c[0], str_replace('{id}', 'abc-123', $c[1])], $calls);
    }

    /** @return list<array{methods: string[], pattern: string}> */
    private function whitelist(): array
    {
        $api = json_decode(file_get_contents(self::EXPORT), true, 512, JSON_THROW_ON_ERROR);
        $filter = array_values(array_filter($api['plans'][0]['flows'][0]['pre'], fn($p) => $p['policy'] === 'resource-filtering'));
        return $filter[0]['configuration']['whitelist'];
    }

    private function allowed(string $method, string $path): bool
    {
        foreach ($this->whitelist() as $rule) {
            // Ant pattern as used here: '*' matches one path segment.
            $regex = '#^' . str_replace('\*', '[^/]+', preg_quote($rule['pattern'], '#')) . '$#';
            if (in_array($method, $rule['methods'], true) && preg_match($regex, $path)) {
                return true;
            }
        }

        return false;
    }

    public function test_every_call_the_archiver_makes_is_allowed_on_every_route(): void
    {
        foreach (self::ROUTES as $prefix => $class) {
            foreach ($this->callsOf($class) as [$method, $path]) {
                $full = rtrim($prefix, '/') . $path;
                $this->assertTrue($this->allowed($method, $full), "{$method} {$full} is blocked by the gateway export");
            }
        }
    }

    public function test_submitting_an_inntektsmelding_is_blocked(): void
    {
        $this->assertFalse($this->allowed('POST', '/sykepenger/v1/inntektsmelding'));
        $this->assertFalse($this->allowed('POST', '/fp/v1/inntektsmelding/send-inn'));
    }

    private function api(): array
    {
        return json_decode(file_get_contents(self::EXPORT), true, 512, JSON_THROW_ON_ERROR);
    }

    // APIM refuses to deserialize a definition where a group shares a name with an endpoint.
    public function test_group_and_endpoint_names_are_all_distinct(): void
    {
        $names = [];
        foreach ($this->api()['proxy']['groups'] as $group) {
            $names[] = $group['name'];
            foreach ($group['endpoints'] as $endpoint) {
                $names[] = $endpoint['name'];
            }
        }
        $this->assertSame($names, array_values(array_unique($names)));
    }

    public function test_path_check_rejects_encoded_slashes_and_dot_segments(): void
    {
        $check = $this->api()['plans'][0]['flows'][0]['pre'][0];
        $this->assertSame('policy-request-validation', $check['policy']);
        $rule = $check['configuration']['rules'][0];
        $this->assertSame('{#request.path}', $rule['input']);
        $pattern = '#' . $rule['constraint']['parameters'][0] . '#';

        foreach (self::ROUTES as $prefix => $class) {
            foreach ($this->callsOf($class) as [, $path]) {
                $this->assertMatchesRegularExpression($pattern, '/nav' . rtrim($prefix, '/') . $path);
            }
        }
        foreach (['/nav/fp/v1/forespoersel/..%2F..%2Fsend-inn', '/nav/fp/v1/forespoersel/../x', '/nav/fp/v1/forespoersel/%2e%2e'] as $bad) {
            $this->assertDoesNotMatchRegularExpression($pattern, $bad);
        }
    }

    public function test_api_tokens_are_placeholders_marked_for_encryption(): void
    {
        foreach ($this->api()['properties'] as $prop) {
            if (str_ends_with($prop['key'], '_api_token')) {
                $this->assertSame('SETT_INN', $prop['value']);
                $this->assertTrue($prop['encryptable']);
                $this->assertFalse($prop['encrypted']);
            }
        }
    }

    public function test_no_post_pattern_has_a_wildcard(): void
    {
        foreach ($this->whitelist() as $rule) {
            if (in_array('POST', $rule['methods'], true)) {
                $this->assertStringNotContainsString('*', $rule['pattern']);
            }
        }
    }

    // 1.0 sent prod traffic with test credentials. Every part of a flow must belong to one environment.
    public function test_each_flow_uses_one_environment_throughout(): void
    {
        foreach ($this->api()['flows'] as $flow) {
            $env = str_starts_with($flow['path-operator']['path'], '/test/') ? 'test' : 'prod';
            $json = json_encode($flow['pre'], JSON_UNESCAPED_SLASHES);
            $other = $env === 'test' ? 'prod' : 'test';

            $this->assertStringContainsString("inntektsmelding_orgnr_{$env}", $json);
            $this->assertStringContainsString("maskinporten_{$env}_api_token", $json);
            $this->assertStringContainsString("-{$env}']", $json);
            $this->assertStringNotContainsString("_{$other}", $json);
            $this->assertStringNotContainsString("-{$other}']", $json);

            $callout = array_values(array_filter($flow['pre'], fn($p) => $p['policy'] === 'policy-http-callout'))[0];
            $this->assertSame(
                $env === 'test',
                str_contains($callout['configuration']['url'], '/test/'),
                "{$flow['path-operator']['path']} calls the wrong token service",
            );
        }
    }

    // Tokens come from the existing /maskinporten APIs (plan "NAV inntektsmelding plan"), not from a separate
    // token service. The plan sets the client and the systembruker claim, so the callout sends only key and scope.
    public function test_each_route_gets_its_token_from_the_maskinporten_api_of_its_environment(): void
    {
        foreach ($this->api()['flows'] as $flow) {
            $test = str_starts_with($flow['path-operator']['path'], '/test/');
            $callout = array_values(array_filter($flow['pre'], fn($p) => $p['policy'] === 'policy-http-callout'))[0]['configuration'];
            $this->assertSame(
                $test ? self::GATEWAY . '/test/maskinporten' : self::GATEWAY . '/maskinporten',
                $callout['url'],
                $flow['path-operator']['path'],
            );
            $this->assertSame(['X-Gravitee-Api-Key', 'scope'], array_column($callout['headers'], 'name'), 'no X-Org-Nr, no iss');
            $this->assertStringNotContainsString('maskinporten-systembruker', json_encode($flow, JSON_UNESCAPED_SLASHES));
        }
    }

    // The committed example is what build_export.py writes from the anonymised input, so the builder and the
    // JSON cannot drift apart. The builder is idempotent: building from its own output gives the same file.
    public function test_committed_export_is_what_build_export_writes(): void
    {
        $out = tempnam(sys_get_temp_dir(), 'nav11');
        $this->assertSame([0, ''], $this->buildExport(self::INPUT, $out));
        $this->assertSame(file_get_contents(self::EXPORT), file_get_contents($out));
        $this->assertSame([0, ''], $this->buildExport(self::EXPORT, $out));
        $this->assertSame(file_get_contents(self::EXPORT), file_get_contents($out));
        unlink($out);
    }

    /** @return array{int, string} */
    private function buildExport(string $src, string $dst): array
    {
        exec('python3 -I ' . escapeshellarg(__DIR__ . '/../docs/gravitee/build_export.py') . ' ' . escapeshellarg($src) . ' '
            . escapeshellarg($dst) . ' --gateway ' . escapeshellarg(self::GATEWAY) . ' 2>&1', $msg, $code);

        return [$code, implode("\n", $msg)];
    }

    public function test_gateway_must_be_https(): void
    {
        $out = tempnam(sys_get_temp_dir(), 'navgw');
        foreach (['http://gw-x.intark.uh-it.no', 'gw-x.intark.uh-it.no', 'ftp://gw-x.intark.uh-it.no'] as $gw) {
            exec('python3 -I ' . escapeshellarg(__DIR__ . '/../docs/gravitee/build_export.py') . ' ' . escapeshellarg(self::INPUT) . ' '
                . escapeshellarg($out) . ' --gateway ' . escapeshellarg($gw) . ' 2>&1', $msg, $code);
            $this->assertSame(2, $code, $gw);
        }
        unlink($out);
    }

    public function test_gateway_argument_is_required_and_sets_the_token_service(): void
    {
        $out = tempnam(sys_get_temp_dir(), 'navgw');
        $cmd = 'python3 -I ' . escapeshellarg(__DIR__ . '/../docs/gravitee/build_export.py') . ' ' . escapeshellarg(self::INPUT) . ' ' . escapeshellarg($out);
        exec($cmd . ' 2>&1', $msg, $code);
        $this->assertSame(2, $code, implode("\n", $msg));
        exec($cmd . ' --gateway https://gw-annen.intark.uh-it.no/ 2>&1', $msg, $code);
        $this->assertSame(0, $code, implode("\n", $msg));
        $this->assertStringContainsString('"url": "https://gw-annen.intark.uh-it.no/maskinporten"', file_get_contents($out));
        unlink($out);
    }

    // 1.1 existed in two shapes (old callout to /maskinporten-systembruker was deployed by mistake), so the
    // version that calls /maskinporten is 1.2.
    public function test_version_is_1_2(): void
    {
        $this->assertSame('1.2', $this->api()['version']);
    }

    public function test_no_committed_gravitee_file_holds_a_private_key(): void
    {
        $files = array_merge(glob(__DIR__ . '/../docs/gravitee/eksempel/*.json'), glob(__DIR__ . '/fixtures/gravitee/*.json'));
        $this->assertGreaterThanOrEqual(6, count($files));
        foreach ($files as $f) {
            $this->assertStringNotContainsString('PRIVATE KEY', file_get_contents($f), basename($f));
        }
    }

    public function test_every_route_has_a_flow_with_its_own_scope(): void
    {
        $api = json_decode(file_get_contents(self::EXPORT), true, 512, JSON_THROW_ON_ERROR);
        $scopes = [];
        foreach ($api['flows'] as $flow) {
            $assign = array_values(array_filter($flow['pre'], fn($p) => $p['policy'] === 'policy-assign-attributes'));
            $scopes[$flow['path-operator']['path']] = $assign[0]['configuration']['attributes'][0]['value'];
        }

        $this->assertSame([
            '/sykepenger/'      => 'nav:helseytelser/sykepenger',
            '/fp/'              => 'nav:inntektsmelding/foreldrepenger',
            '/k9/'              => 'nav:inntektsmelding/sif',
            '/test/sykepenger/' => 'nav:helseytelser/sykepenger',
            '/test/fp/'         => 'nav:inntektsmelding/foreldrepenger',
            '/test/k9/'         => 'nav:inntektsmelding/sif',
        ], $scopes);
    }
}
