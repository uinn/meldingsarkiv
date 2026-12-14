<?php

namespace App\Tests;

use PHPUnit\Framework\TestCase;

/**
 * docs/gravitee/build_maskinporten.py turns an export of /maskinporten (prod) or /test/maskinporten into an update of
 * that same API: fixes F1-F9, and in prod the plan "NAV inntektsmelding plan" with the Altinn systembruker claim.
 * Runs the builder on sanitized fixtures. See docs/gravitee/README.md.
 */
final class MaskinportenExportTest extends TestCase
{
    private const BUILDER = __DIR__ . '/../docs/gravitee/build_maskinporten.py';
    private const FIXTURE = __DIR__ . '/fixtures/gravitee/Maskinporten-prod-1.sanitized.json';
    private const TEMPLATE = __DIR__ . '/../docs/gravitee/eksempel/maskinporten-prod-oppdatering.json';
    private const CLIENT_ID = '00000000-0000-4000-8000-000000000001';
    private const ORGNR = '999999999';
    private const NAV_SCOPES = 'nav:helseytelser/sykepenger|nav:inntektsmelding/foreldrepenger|nav:inntektsmelding/sif';

    private static array $out;
    private static array $src;
    private static string $raw;

    /** @return array{int, string} */
    private static function build(string $src, string $dst, array $extra = ['--client-id', self::CLIENT_ID, '--systembruker-orgnr', self::ORGNR]): array
    {
        exec('python3 -I ' . escapeshellarg(self::BUILDER) . ' ' . escapeshellarg($src) . ' ' . escapeshellarg($dst) . ' '
            . implode(' ', array_map('escapeshellarg', $extra)) . ' 2>&1', $out, $code);

        return [$code, implode("\n", $out)];
    }

    public static function setUpBeforeClass(): void
    {
        $dst = sys_get_temp_dir() . '/mpexport-' . getmypid() . '.json';
        [$code, $msg] = self::build(self::FIXTURE, $dst);
        if ($code !== 0) {
            throw new \RuntimeException("builder failed: $msg");
        }
        self::$raw = (string) file_get_contents($dst);
        unlink($dst);
        self::$out = json_decode(self::$raw, true, 512, JSON_THROW_ON_ERROR);
        self::$src = json_decode((string) file_get_contents(self::FIXTURE), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return list<array> */
    private function apiSteps(): array
    {
        self::assertCount(1, self::$out['flows'], 'one API flow: the GET override flow is gone (F2)');

        return self::$out['flows'][0]['pre'];
    }

    private function step(array $steps, string $policy): array
    {
        $found = array_values(array_filter($steps, fn ($s) => $s['policy'] === $policy));
        self::assertCount(1, $found, "exactly one $policy step");

        return $found[0];
    }

    private function plan(string $name): array
    {
        $found = array_values(array_filter(self::$out['plans'], fn ($p) => $p['name'] === $name));
        self::assertCount(1, $found, "plan $name");

        return $found[0];
    }

    public function testSigningKeyIsReusedUnchanged(): void
    {
        $jwt = $this->step($this->apiSteps(), 'policy-generate-jwt')['configuration'];
        $orig = $this->step(self::$src['flows'][0]['pre'], 'policy-generate-jwt')['configuration'];
        foreach (['content', 'kid', 'signature', 'keyResolver', 'audiences', 'expiresIn', 'expiresInUnit', 'x509CertificateChain'] as $k) {
            self::assertSame($orig[$k], $jwt[$k], $k);
        }
        self::assertSame('maskinporten-kid', $jwt['kid']);
    }

    public function testApiFlowStepsAndFixes(): void
    {
        $steps = $this->apiSteps();
        self::assertSame(
            ['ip-filtering', 'policy-request-validation', 'policy-generate-jwt', 'policy-override-request-method',
             'policy-assign-content', 'transform-queryparams', 'transform-headers'],
            array_column($steps, 'policy'),
        );
        self::assertSame(self::$src['flows'][0]['pre'][0]['configuration'], $steps[0]['configuration'], 'IP filter unchanged');

        $jwt = $steps[2]['configuration'];
        self::assertSame("{#request.headers['iss'][0]}", $jwt['issuer'], 'F1');
        self::assertSame(
            [['name' => 'scope', 'value' => "{#request.headers['scope'][0]}"],
             ['name' => 'authorization_details', 'value' => "{#context.attributes['mpRarList']}"]],
            $jwt['customClaims'],
        );

        self::assertSame('POST', $steps[3]['configuration']['method'], 'F2');

        $rule = $steps[1]['configuration']['rules'][0];
        self::assertSame('400', $steps[1]['configuration']['status']);
        foreach (['iss', 'scope'] as $h) {
            self::assertStringContainsString("#request.headers['$h'] != null && #request.headers['$h'].size() == 1", $rule['input'], 'F3');
        }
        self::assertSame(['^true$'], $rule['constraint']['parameters']);

        $th = $steps[6]['configuration'];
        self::assertEqualsCanonicalizing(['iss', 'X-Gravitee-Api-Key', 'scope'], $th['removeHeaders'], 'F7');
    }

    public function testEveryPlanCachesPerPlanClientAndScopeFor90Seconds(): void
    {
        self::assertSame(90, self::$out['resources'][0]['configuration']['timeToLiveSeconds'], 'F5 resource');
        foreach (self::$out['plans'] as $p) {
            $steps = $p['flows'][0]['pre'];
            $n = count($steps);
            // The cache computes its key when Maskinporten is called, after iss and scope are removed,
            // so the key is captured in an attribute by the step right before Cache (F4).
            self::assertSame(['policy-assign-attributes', 'cache'], array_column(array_slice($steps, $n - 2), 'policy'), $p['name']);
            self::assertSame(
                [['name' => 'mpCacheKey', 'value' => $p['name'] . "|{#request.headers['iss']}|{#request.headers['scope']}"]],
                $steps[$n - 2]['configuration']['attributes'],
                "F4 {$p['name']}",
            );
            $cache = $steps[$n - 1]['configuration'];
            self::assertSame("{#context.attributes['mpCacheKey']}", $cache['key'], "F4 {$p['name']}");
            self::assertStringNotContainsString('#request.headers', $cache['key']);
            self::assertSame(90, $cache['timeToLiveSeconds'], "F5 {$p['name']}");
            self::assertSame('APPLICATION', $cache['scope']);
            self::assertSame('token-cache', $cache['cacheName']);
            $expected = str_starts_with($p['name'], 'NAV') ? ['GET', 'POST'] : ['GET'];
            self::assertSame($expected, $cache['methods'], "F6 {$p['name']}: POST callers of the old plans keep fresh tokens");
        }
        $labels = array_map(fn ($p) => $p['name'], self::$out['plans']);
        self::assertSame($labels, array_unique($labels), 'plan names are unique, so keys never collide across plans');
    }

    public function testExistingPlansKeptAndCannotGetTheClaim(): void
    {
        foreach (['Eksisterende plan 1', 'Eksisterende plan 2', 'Eksisterende plan 3'] as $name) {
            $p = $this->plan($name);
            $steps = $p['flows'][0]['pre'];
            self::assertSame(['policy-assign-attributes', 'cache'], array_column($steps, 'policy'), "$name: only cache key + cache");
            self::assertSame(['mpCacheKey'], array_column($steps[0]['configuration']['attributes'], 'name'), "$name: no RAR attribute");
            self::assertSame('API_KEY', $p['security']);
        }
    }

    public function testNavPlanBuildsTheSystembrukerClaim(): void
    {
        $p = $this->plan('NAV inntektsmelding plan');
        self::assertSame(['API_KEY', 'MANUAL', 'PUBLISHED'], [$p['security'], $p['validation'], $p['status']]);
        $steps = $p['flows'][0]['pre'];
        self::assertSame(
            ['policy-request-validation', 'transform-headers', 'policy-assign-attributes', 'policy-assign-attributes',
             'policy-assign-attributes', 'policy-assign-attributes', 'cache'],
            array_column($steps, 'policy'),
        );
        $input = $steps[0]['configuration']['rules'][0]['input'];
        self::assertStringContainsString("matches('^(" . self::NAV_SCOPES . ")$')", $input);
        self::assertStringContainsString("#request.headers['scope'].size() == 1", $input);

        self::assertSame([['name' => 'iss', 'value' => "{#properties['nav_client_id']}"]], $steps[1]['configuration']['addHeaders']);
        self::assertSame('REQUEST', $steps[1]['configuration']['scope']);

        $attrs = array_merge(...array_map(fn ($s) => $s['configuration']['attributes'], array_slice($steps, 2, 3)));
        self::assertSame(
            [
                ['name' => 'mpSysOrg', 'value' => "{({'authority':'iso6523-actorid-upis','ID':'0192:' + #properties['systembruker_orgnr']})}"],
                ['name' => 'mpRar', 'value' => "{({'type':'urn:altinn:systemuser','systemuser_org':#context.attributes['mpSysOrg']})}"],
                ['name' => 'mpRarList', 'value' => "{({true ? #context.attributes['mpRar'] : null})}"],
            ],
            $attrs,
        );

        $props = array_column(self::$out['properties'], 'value', 'key');
        self::assertSame(self::CLIENT_ID, $props['nav_client_id']);
        self::assertSame(self::ORGNR, $props['systembruker_orgnr']);
        self::assertStringContainsString('(' . self::ORGNR . ')', $p['description']);
    }

    public function testEndpointVerifiesHostnameAndLoggingIsOff(): void
    {
        self::assertTrue(self::$out['proxy']['groups'][0]['ssl']['hostnameVerifier'], 'F8');
        self::assertFalse(self::$out['proxy']['groups'][0]['ssl']['trustAll']);
        self::assertSame(['mode' => 'NONE'], self::$out['proxy']['logging'], 'F9');
        self::assertSame('https://maskinporten.no/token', self::$out['proxy']['groups'][0]['endpoints'][0]['target']);
    }

    /** The prod update: existing plan ids (and so subscriptions and API keys) must survive. */
    private static function buildProd(): array
    {
        $dst = sys_get_temp_dir() . '/mpprod-' . getmypid() . '.json';
        [$code, $msg] = self::build(self::FIXTURE, $dst);
        self::assertSame(0, $code, $msg);
        $raw = (string) file_get_contents($dst);
        unlink($dst);

        return [$raw, json_decode($raw, true, 512, JSON_THROW_ON_ERROR)];
    }

    public function testUpdateKeepsApiAndPlanIdentity(): void
    {
        [, $o] = self::buildProd();
        $src = self::$src;
        foreach (['id', 'crossId', 'name', 'version', 'description', 'pages', 'execution_mode'] as $k) {
            self::assertSame($src[$k], $o[$k], $k);
        }
        self::assertSame($src['proxy']['virtual_hosts'], $o['proxy']['virtual_hosts']);
        foreach ($src['plans'] as $old) {
            $new = array_values(array_filter($o['plans'], fn ($p) => $p['name'] === $old['name']))[0];
            foreach (['id', 'crossId', 'hrid', 'api', 'security', 'securityDefinition', 'validation', 'status', 'order', 'description'] as $k) {
                self::assertSame($old[$k] ?? null, $new[$k] ?? null, "{$old['name']}.$k");
            }
        }
        $nav = array_values(array_filter($o['plans'], fn ($p) => $p['name'] === 'NAV inntektsmelding plan'));
        self::assertCount(1, $nav);
        self::assertSame($src['id'], $nav[0]['api']);
        self::assertNotContains($nav[0]['id'], array_column($src['plans'], 'id'));
        self::assertSame('90fdb35e-f08a-51b8-8111-9cc44edbd7f2', $nav[0]['id'], 'the NAV plan id is derived from the id seed, so a rebuild keeps it');
    }

    private const TEST_FIXTURE = __DIR__ . '/fixtures/gravitee/Maskinporten-test-1.sanitized.json';

    /** @return array{string, array} */
    private static function buildTestEnv(): array
    {
        $dst = sys_get_temp_dir() . '/mptest-' . getmypid() . '.json';
        [$code, $msg] = self::build(self::TEST_FIXTURE, $dst, []);
        self::assertSame(0, $code, $msg);
        $raw = (string) file_get_contents($dst);
        unlink($dst);

        return [$raw, json_decode($raw, true, 512, JSON_THROW_ON_ERROR)];
    }

    public function testTestApiUpdateKeepsIdentityAndTestMaskinporten(): void
    {
        [, $o] = self::buildTestEnv();
        $src = json_decode((string) file_get_contents(self::TEST_FIXTURE), true);
        foreach (['id', 'crossId', 'name', 'version', 'description', 'pages', 'execution_mode'] as $k) {
            self::assertSame($src[$k], $o[$k], $k);
        }
        self::assertSame('Maskinporten test', $o['name']);
        self::assertSame([['path' => '/test/maskinporten/']], $o['proxy']['virtual_hosts']);
        self::assertSame(array_column($src['plans'], 'id'), array_column($o['plans'], 'id'), 'same plans, same ids, no NAV plan');
        self::assertSame([], $o['properties']);

        $jwt = $this->step($o['flows'][0]['pre'], 'policy-generate-jwt')['configuration'];
        $orig = $this->step($src['flows'][0]['pre'], 'policy-generate-jwt')['configuration'];
        self::assertSame($orig['kid'], $jwt['kid']);
        self::assertSame(['https://test.maskinporten.no/'], $jwt['audiences']);
        self::assertSame($orig['content'], $jwt['content']);
        self::assertSame("{#request.headers['iss'][0]}", $jwt['issuer'], 'F1');
        self::assertSame('https://test.maskinporten.no/token', $o['proxy']['groups'][0]['endpoints'][0]['target']);
        self::assertTrue($o['proxy']['groups'][0]['ssl']['hostnameVerifier'], 'F8');
        self::assertSame(['mode' => 'NONE'], $o['proxy']['logging'], 'F9');
        self::assertSame(90, $o['resources'][0]['configuration']['timeToLiveSeconds'], 'F5 resource (was 3599)');
        self::assertSame($src['flows'][0]['pre'][0]['configuration'], $o['flows'][0]['pre'][0]['configuration'], 'own IP filter kept');
        foreach ($o['plans'] as $p) {
            $steps = $p['flows'][0]['pre'];
            self::assertSame(['policy-assign-attributes', 'cache'], array_column($steps, 'policy'), $p['name']);
            self::assertSame(90, $steps[1]['configuration']['timeToLiveSeconds'], "F5 {$p['name']}");
            self::assertSame(['GET'], $steps[1]['configuration']['methods'], "F6 {$p['name']}");
        }
    }

    public function testApiFlowIsTheSameInProdAndTestApartFromEnvironment(): void
    {
        [, $test] = self::buildTestEnv();
        [, $prod] = self::buildProd();
        $env = function (array $steps): array {
            foreach ($steps as &$s) {
                unset($s['configuration']['kid'], $s['configuration']['audiences']);
                if ($s['policy'] === 'ip-filtering') {
                    unset($s['configuration']['whitelistIps']);
                }
            }

            return $steps;
        };
        self::assertEquals($env($prod['flows'][0]['pre']), $env($test['flows'][0]['pre']));
    }

    public function testCommittedTemplateMatchesAFreshBuild(): void
    {
        self::assertSame(self::$raw, (string) file_get_contents(self::TEMPLATE));
    }

    /** Fixture with a fake (non-placeholder) key, written to a temp file. */
    private function keyedSource(): string
    {
        $src = json_decode((string) file_get_contents(self::FIXTURE), true);
        foreach ($src['flows'][0]['pre'] as &$s) {
            if ($s['policy'] === 'policy-generate-jwt') {
                $s['configuration']['content'] = "-----BEGIN RSA PRIVATE KEY-----\nfake\n-----END RSA PRIVATE KEY-----";
            }
        }
        unset($s);
        $path = sys_get_temp_dir() . '/mpexport-keyed-src-' . getmypid() . '.json';
        file_put_contents($path, json_encode($src));

        return $path;
    }

    public function testKeyedBuildCopiesKeyAndIsOwnerOnlyEvenWhenOverwriting(): void
    {
        $src = $this->keyedSource();
        $dst = sys_get_temp_dir() . '/mpexport-keyed-out-' . getmypid() . '.json';
        file_put_contents($dst, 'old');
        chmod($dst, 0644);
        [$code, $msg] = self::build($src, $dst);
        unlink($src);
        self::assertSame(0, $code, $msg);
        clearstatcache();
        self::assertSame(0600, fileperms($dst) & 0777);
        $out = json_decode((string) file_get_contents($dst), true);
        unlink($dst);
        self::assertStringContainsString('fake', $this->step($out['flows'][0]['pre'], 'policy-generate-jwt')['configuration']['content']);
    }

    public function testNavPlanNeedsClientIdAndOrgnrAndNoArgsGivesUsage(): void
    {
        $dst = sys_get_temp_dir() . '/mpexport-noargs-' . getmypid() . '.json';
        [$code, $msg] = self::build(self::FIXTURE, $dst, []);
        self::assertSame(2, $code, $msg);
        self::assertStringContainsString('--client-id', $msg);
        self::assertFileDoesNotExist($dst);

        [$code] = self::build(self::FIXTURE, $dst, ['--client-id', self::CLIENT_ID]);
        self::assertSame(2, $code, 'orgnr missing');
        [$code] = self::build(self::FIXTURE, $dst, ['--client-id', 'not-a-uuid', '--systembruker-orgnr', self::ORGNR]);
        self::assertSame(2, $code, 'client id must be a UUID');
        [$code] = self::build(self::FIXTURE, $dst, ['--client-id', self::CLIENT_ID, '--systembruker-orgnr', '12345']);
        self::assertSame(2, $code, 'orgnr must be 9 digits');

        exec('python3 -I ' . escapeshellarg(self::BUILDER) . ' 2>&1', $out, $code);
        self::assertSame(2, $code, 'no arguments at all: ' . implode("\n", $out));
    }

    public function testRefusesASymlinkPointingIntoTheRepo(): void
    {
        $src = $this->keyedSource();
        $target = __DIR__ . '/../docs/gravitee/should-not-exist-link-target.json';
        $link = sys_get_temp_dir() . '/mpexport-link-' . getmypid() . '.json';
        @unlink($link);
        symlink($target, $link);
        [$code, $msg] = self::build($src, $link);
        unlink($src);
        unlink($link);
        self::assertNotSame(0, $code, $msg);
        self::assertFileDoesNotExist($target);
    }

    public function testRefusesToWriteARealKeyInsideTheRepo(): void
    {
        $src = json_decode((string) file_get_contents(self::FIXTURE), true);
        foreach ($src['flows'][0]['pre'] as &$s) {
            if ($s['policy'] === 'policy-generate-jwt') {
                $s['configuration']['content'] = "-----BEGIN RSA PRIVATE KEY-----\nfake\n-----END RSA PRIVATE KEY-----";
            }
        }
        unset($s);
        $tmpSrc = sys_get_temp_dir() . '/mpexport-keyed-' . getmypid() . '.json';
        file_put_contents($tmpSrc, json_encode($src));
        $dst = __DIR__ . '/../docs/gravitee/should-not-exist.json';
        [$code, $msg] = self::build($tmpSrc, $dst);
        unlink($tmpSrc);
        self::assertNotSame(0, $code, $msg);
        self::assertFileDoesNotExist($dst);
        self::assertStringContainsString('git checkout', $msg);
    }
}
