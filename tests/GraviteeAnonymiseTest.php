<?php

namespace App\Tests;

use PHPUnit\Framework\TestCase;

/**
 * docs/gravitee/anonymise.py turns a Gravitee export into something that can be published: ids, owners, e-mail
 * addresses, the gateway host, listed orgnrs and secrets are replaced, and the same input always gives the same output.
 */
final class GraviteeAnonymiseTest extends TestCase
{
    private const SCRIPT = __DIR__ . '/../docs/gravitee/anonymise.py';
    private const UUID_RE = '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/gravanon-' . getmypid() . '-' . bin2hex(random_bytes(3));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    /** @return array{int, string} */
    private function script(array $args): array
    {
        exec('python3 -I ' . escapeshellarg(self::SCRIPT) . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $out, $code);

        return [$code, implode("\n", $out)];
    }

    private function sample(): array
    {
        $id = '11111111-2222-4333-8444-555555555555';

        return [
            'id' => $id,
            'crossId' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
            'plans' => [['id' => 'AAAAAAAA-BBBB-4CCC-8DDD-EEEEEEEEEEEE', 'api' => $id, 'created_at' => 1684752000801, 'updated_at' => 1, 'deployed_at' => 2]],
            'primaryOwner' => ['id' => '99999999-2222-4333-8444-555555555555', 'email' => 'someone@uni.example', 'displayName' => 'Some One'],
            'members' => [['sourceId' => 'feide:someone@uni.example']],
            'owner' => 'x',
            'metadata' => [['defaultValue' => 'support@uni.example']],
            'description' => 'Mail support@uni.example about 123456785 at https://gw-uni.intark.uh-it.no/maskinporten',
            'properties' => [['key' => 'nav_client_id', 'value' => '77777777-2222-4333-8444-555555555555'], ['key' => 'x_api_token', 'value' => 'hemmelig']],
            'flows' => [['pre' => [['policy' => 'policy-generate-jwt', 'configuration' => [
                'kid' => 'min-nokkel', 'keyResolver' => 'INLINE', 'content' => "-----BEGIN RSA PRIVATE KEY-----\nabc\n-----END RSA PRIVATE KEY-----",
                'whitelistIps' => ['10.20.30.0/24', '10.20.40.5/23', '2001:db8:abcd:7e57::/64', 'fd00:1234::7'],
            ]]]]],
            'note' => 'Allowed from 10.20.30.7 and 2001:db8:abcd:7e57::5 only',
            'createdAt' => '2023-02-21T14:48:08.54Z', 'updatedAt' => 'x', 'deployedAt' => 'x', 'publishedAt' => 'x',
            'export' => ['date' => '2026-11-06T14:43:51Z', 'format' => 'v4'],
            'plans2' => [],
        ];
    }

    /** @return array{int, string, array} */
    private function anonymise(array $input, array $extra = ['--orgnr', '123456785']): array
    {
        $in = $this->dir . '/in.json';
        $out = $this->dir . '/out.json';
        file_put_contents($in, json_encode($input));
        [$code, $msg] = $this->script(array_merge($extra, [$in, $out]));

        return [$code, $msg, is_file($out) ? (string) file_get_contents($out) : ''];
    }

    public function testRemovesIdentifyingValuesAndKeepsJsonValid(): void
    {
        [$code, $msg, $raw] = $this->anonymise($this->sample());
        self::assertSame(0, $code, $msg);
        $out = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        foreach (['11111111-2222-4333-8444-555555555555', 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', '99999999-2222', '77777777-2222',
                  'someone@uni.example', 'support@uni.example', 'gw-uni.', '123456785', 'created_at', 'updated_at', 'deployed_at',
                  'primaryOwner', 'members', '"owner"', 'metadata', 'PRIVATE KEY', 'hemmelig', 'min-nokkel', '10.20.30.0', 'Some One'] as $gone) {
            self::assertStringNotContainsStringIgnoringCase($gone, $raw, $gone);
        }
        self::assertStringContainsString('api-eier@institusjon.example', $raw);
        self::assertStringContainsString('gw-INSTITUSJON.intark.uh-it.no/maskinporten', $raw);
        self::assertStringContainsString('999999999', $out['description']);
        self::assertSame('SETT_INN', $out['flows'][0]['pre'][0]['configuration']['content']);
        self::assertSame('SETT_INN', $out['properties'][1]['value']);
    }

    public function testIpAddressesAreMovedIntoTheDocumentationRangesEverywhere(): void
    {
        [, , $raw] = $this->anonymise($this->sample());
        foreach (['10.20.30', '10.20.40', 'abcd:7e57', 'fd00:1234'] as $gone) {
            self::assertStringNotContainsString($gone, $raw, $gone);
        }
        $out = json_decode($raw, true);
        $ips = $out['flows'][0]['pre'][0]['configuration']['whitelistIps'];
        foreach ($ips as $ip) {
            self::assertMatchesRegularExpression('#^(192\.0\.2|198\.51\.100|203\.0\.113)\.\d+/(2[4-9]|3[0-2])$|^2001:db8:[0-9a-f:]*(/(3[2-9]|[4-9]\d|1[01]\d|12[0-8]))?$#', $ip);
        }
        self::assertMatchesRegularExpression('#/24$#', $ips[1], 'a /23 is capped at /24');
        self::assertMatchesRegularExpression('#^Allowed from 192\.0\.2\.\d+ and 2001:db8:\S+ only$#', $out['note'], 'inside a longer string');
    }

    public function testCamelCaseTimestampsAndExportDateAreGone(): void
    {
        [, , $raw] = $this->anonymise($this->sample());
        foreach (['createdAt', 'updatedAt', 'deployedAt', 'publishedAt', '2026-11-06', '2023-02-21'] as $gone) {
            self::assertStringNotContainsString($gone, $raw, $gone);
        }
        self::assertSame('v4', json_decode($raw, true)['export']['format']);
    }

    public function testPlansExceptTheNavPlanAreRenamedAndLoseTheirDescriptions(): void
    {
        $in = ['name' => 'Maskinporten prod', 'description' => 'Kopi av vaare APIer', 'plans' => [
            ['name' => 'Alfa plan', 'description' => 'Brukes av Alfa-direktoratet',
             'flows' => [['name' => 'Alfa plan', 'pre' => [['configuration' => ['value' => 'Alfa plan|{#request.headers[\'iss\']}']]]]]],
            ['name' => 'Beta plan', 'description' => 'For Beta-etaten'],
            ['name' => 'NAV inntektsmelding plan', 'description' => 'Token for NAV'],
        ], 'flows' => [['pre' => [['policy' => 'ip-filtering', 'description' => 'Bare fra vaart skynett', 'configuration' => []]]]]];
        [$code, $msg, $raw] = $this->anonymise($in);
        self::assertSame(0, $code, $msg);
        foreach (['Alfa', 'Beta', 'skynett', 'Kopi av'] as $gone) {
            self::assertStringNotContainsString($gone, $raw, $gone);
        }
        $out = json_decode($raw, true);
        self::assertSame(['Eksisterende plan 1', 'Eksisterende plan 2', 'NAV inntektsmelding plan'], array_column($out['plans'], 'name'));
        self::assertSame('Token for NAV', $out['plans'][2]['description']);
        self::assertSame('Eksisterende plan 1', $out['plans'][0]['flows'][0]['name']);
        self::assertStringStartsWith('Eksisterende plan 1|', $out['plans'][0]['flows'][0]['pre'][0]['configuration']['value']);
        self::assertSame('IP-filter', $out['flows'][0]['pre'][0]['description']);
    }

    public function testCredentialHeadersAndEncryptableValuesAreRedacted(): void
    {
        $in = ['steps' => [
            ['name' => 'Authorization', 'value' => 'Bearer abcdef0123456789'],
            ['name' => 'X-Gravitee-Api-Key', 'value' => 'k-1234567890'],
            ['name' => 'Cookie', 'value' => 'sid=12345678'],
            ['name' => 'x-token', 'value' => 'tok-12345678'],
            ['key' => 'plain', 'value' => 'enc-secret-value', 'encryptable' => true],
            ['name' => 'Content-type', 'value' => 'application/json'],
            ['name' => 'Authorization', 'value' => "Bearer {#context.attributes['token']}"],
        ]];
        [$code, $msg, $raw] = $this->anonymise($in);
        self::assertSame(0, $code, $msg);
        $out = json_decode($raw, true)['steps'];
        foreach ([0, 1, 2, 3, 4] as $i) {
            self::assertSame('SETT_INN', $out[$i]['value'], "step $i");
        }
        self::assertSame('application/json', $out[5]['value']);
        self::assertSame("Bearer {#context.attributes['token']}", $out[6]['value'], 'an expression is not a secret');
    }

    public function testFinalCheckFailsOnAStraySecretOrAnIpItCouldNotMap(): void
    {
        // A secret stored where no rule redacts it: a bearer token and a long opaque key in free text.
        [$code, $msg] = $this->anonymise(['text' => 'curl -H "Authorization: Bearer abcDEF123456xyz" https://x.example']);
        self::assertNotSame(0, $code, 'bearer token left in output');
        self::assertStringContainsString('Bearer', $msg);
        [$code] = $this->anonymise(['text' => 'key=AbCdEf0123456789AbCdEf0123456789AbCdEf01']);
        self::assertNotSame(0, $code, 'long opaque run left in output');
        // A redacted value that also sits in another field.
        [$code, $msg] = $this->anonymise(['properties' => [['key' => 'x_api_token', 'value' => 'hemmelig-verdi']], 'copy' => 'hemmelig-verdi']);
        self::assertNotSame(0, $code, 'redacted value still present: ' . $msg);
        // An ordinary UUID and a data URI are fine.
        [$code, $msg] = $this->anonymise(['id' => '11111111-2222-4333-8444-555555555555', 'picture' => 'data:image/png;base64,' . str_repeat('QUJD', 40)]);
        self::assertSame(0, $code, $msg);
    }

    public function testOpaqueKeysJwtsAndCredentialKeyNamesAreCaught(): void
    {
        $b64 = 'Zm9vYmFyYmF6cXV4MTIzNDU2Nzg5MEFCQ0RFRkdISUo/';
        $jwt = 'eyJhbGciOiJSUzI1NiIsImtpZCI6Im1pbiJ9.eyJzdWIiOiJ4IiwiaXNzIjoieSJ9.c2lnbmF0dXJlc2lnbmF0dXJl';
        foreach (['standard base64 with /' => "key $b64 end", 'raw JWT' => "token $jwt", 'JWT in a value' => $jwt] as $what => $text) {
            [$code] = $this->anonymise(['text' => $text]);
            self::assertNotSame(0, $code, $what);
        }
        foreach (['apiKey', 'api_key', 'accessToken', 'staticToken', 'bearerToken', 'Authorization', 'clientSecret', 'privateKey', 'password', 'token'] as $key) {
            [$code, $msg, $raw] = $this->anonymise([$key => $b64]);
            self::assertSame(0, $code, "$key: $msg");
            self::assertSame('SETT_INN', json_decode($raw, true)[$key], $key);
        }
        // Not credentials: UUIDs, URLs and long paths, plain booleans on credential-like keys.
        [$code, $msg] = $this->anonymise([
            'id' => '11111111-2222-4333-8444-555555555555',
            'url' => 'https://sykepenger-api.ekstern.dev.nav.no/swagger/documentation.yaml',
            'path' => '/v1/inntektsmelding/hent/inntektsmeldinger/forespoersel/abc/pdf',
            'propagateApiKey' => false,
        ]);
        self::assertSame(0, $code, $msg);
    }

    public function testAnExpressionIsOnlyExemptWhenTheWholeValueIsOne(): void
    {
        $in = ['h' => [
            ['name' => 'Authorization', 'value' => "Basic dXNlcjpwYXNzd29yZA== {#request.headers['x']}"],
            ['name' => 'Authorization', 'value' => "Bearer {#context.attributes['token']}"],
            ['name' => 'Authorization', 'value' => "{#properties['t']}"],
        ]];
        [$code, $msg, $raw] = $this->anonymise($in);
        self::assertSame(0, $code, $msg);
        $h = json_decode($raw, true)['h'];
        self::assertSame('SETT_INN', $h[0]['value']);
        self::assertSame("Bearer {#context.attributes['token']}", $h[1]['value']);
        self::assertSame("{#properties['t']}", $h[2]['value']);
    }

    public function testAnExpressionMustBeTheWholeValueWithNoLiteralTextBetweenExpressions(): void
    {
        $in = ['h' => [
            ['name' => 'Authorization', 'value' => '{#a} hunter2pass {#b}'],
            ['name' => 'Authorization', 'value' => 'Bearer {#a}hunter2pass'],
            ['name' => 'Authorization', 'value' => "{({'a':1})}"],
            ['name' => 'Authorization', 'value' => "Bearer {#context.attributes['token']}"],
            ['name' => 'Authorization', 'value' => '{#a}{#b}'],
        ]];
        [$code, $msg, $raw] = $this->anonymise($in);
        self::assertSame(0, $code, $msg);
        $h = json_decode($raw, true)['h'];
        self::assertSame(['SETT_INN', 'SETT_INN'], [$h[0]['value'], $h[1]['value']]);
        self::assertSame("{({'a':1})}", $h[2]['value'], 'nested braces are balanced');
        self::assertSame("Bearer {#context.attributes['token']}", $h[3]['value']);
        self::assertSame('{#a}{#b}', $h[4]['value']);
    }

    public function testKeystoreObjectsAreRedactedAsAWhole(): void
    {
        $in = ['ssl' => ['keyStore' => ['type' => 'PKCS12', 'content' => 'MIIKabc123', 'password' => 'hunter2pass']],
               'credentials' => ['user' => 'u', 'pw' => 'hunter2pass'], 'secrets' => ['a1b2c3d4e5']];
        [$code, $msg, $raw] = $this->anonymise($in);
        self::assertSame(0, $code, $msg);
        $out = json_decode($raw, true);
        self::assertSame('SETT_INN', $out['ssl']['keyStore']);
        self::assertSame('SETT_INN', $out['credentials']);
        self::assertSame('SETT_INN', $out['secrets']);
    }

    // Fail closed: a URL under a credential-like key stays only when the key names an endpoint and the URL
    // has no userinfo, query or fragment.
    public function testUrlsOnCredentialLikeKeysAreKeptOnlyForCleanEndpointUrls(): void
    {
        $in = ['tokenEndpoint' => 'https://idp.example/oauth/token', 'TOKEN_URL' => 'https://idp.example/oauth2/token',
               'credentialsUri' => 'https://idp.example/jwks', 'tokenEndpoints' => 'https://idp.example/a',
               'accessTokenUrl' => 'https://idp.example/t?x=1', 'secretUrl' => 'https://idp.example/t#frag',
               'tokenUri' => 'https://user:pw@idp.example/t',
               'withUser' => ['token' => 'https://user:pw@idp.example/t'], 'withQuery' => ['token' => 'https://idp.example/t?access_token=abc123'],
               'bare' => ['token' => 'https://idp.example/hemmelig'], 'apiKey' => 'https://idp.example/k',
               'plain' => ['token' => 'abc123def456']];
        [$code, $msg, $raw] = $this->anonymise($in);
        self::assertSame(0, $code, $msg);
        $out = json_decode($raw, true);
        self::assertSame('https://idp.example/oauth/token', $out['tokenEndpoint']);
        self::assertSame('https://idp.example/oauth2/token', $out['TOKEN_URL'], 'case-insensitive suffix');
        self::assertSame('https://idp.example/jwks', $out['credentialsUri']);
        self::assertSame('https://idp.example/a', $out['tokenEndpoints']);
        foreach (['accessTokenUrl', 'secretUrl', 'tokenUri', 'apiKey'] as $k) {
            self::assertSame('SETT_INN', $out[$k], $k);
        }
        self::assertSame('SETT_INN', $out['withUser']['token']);
        self::assertSame('SETT_INN', $out['withQuery']['token']);
        self::assertSame('SETT_INN', $out['bare']['token'], 'a bare URL on a credential key is not kept');
        self::assertSame('SETT_INN', $out['plain']['token']);
    }

    // A kept endpoint URL still goes through the leak check: a token in its path is not kept.
    public function testAKeptEndpointUrlWithATokenInItsPathIsRedacted(): void
    {
        [$code, $msg, $raw] = $this->anonymise(['tokenUrl' => 'https://idp.example/t/Q2xpZW50U2VjcmV0MTIz/x',
                                                'jwt' => ['tokenEndpoint' => 'https://idp.example/eyJhbGciOiJIUzI1.eyJzdWIiOiIx']]);
        self::assertSame(0, $code, $msg);
        $out = json_decode($raw, true);
        self::assertSame('SETT_INN', $out['tokenUrl']);
        self::assertSame('SETT_INN', $out['jwt']['tokenEndpoint']);
    }

    // A credential header's value is never kept as a plain URL; a property named like an endpoint may be.
    public function testCredentialHeaderValuesAreRedactedEvenWhenTheyAreUrls(): void
    {
        $in = ['h' => [
            ['name' => 'Authorization', 'value' => 'https://idp.example/hemmelig'],
            ['name' => 'X-Api-Key', 'value' => 'https://idp.example/k'],
        ], 'properties' => [
            ['key' => 'token_url', 'value' => 'https://idp.example/oauth2/token'],
            ['key' => 'token_url', 'value' => 'https://idp.example/t?code=1'],
            ['key' => 'client_secret', 'value' => 'https://idp.example/s'],
            ['key' => 'token_url', 'value' => 'https://idp.example/e', 'encrypted' => true],
        ]];
        [$code, $msg, $raw] = $this->anonymise($in);
        self::assertSame(0, $code, $msg);
        $out = json_decode($raw, true);
        self::assertSame(['SETT_INN', 'SETT_INN'], array_column($out['h'], 'value'));
        self::assertSame(['https://idp.example/oauth2/token', 'SETT_INN', 'SETT_INN', 'SETT_INN'], array_column($out['properties'], 'value'));
    }

    public function testOnlyAWholeDataUriSkipsAnonymisation(): void
    {
        $uri = 'data:image/png;base64,' . str_repeat('QUJD', 30);
        [, , $raw] = $this->anonymise(['ok' => $uri, 'bad' => 'data:image/png;base64,QUJD someone@uni.example 123456785']);
        $out = json_decode($raw, true);
        self::assertSame($uri, $out['ok']);
        self::assertStringNotContainsString('someone@uni.example', $out['bad']);
        self::assertStringNotContainsString('123456785', $out['bad']);
    }

    public function testPlanNamesAreNotReplacedInsideOtherStrings(): void
    {
        $in = ['name' => 'Maskinporten test', 'plans' => [['name' => 'test', 'description' => 'x', 'flows' => [['name' => 'test']]]],
               'proxy' => ['target' => 'https://test.maskinporten.no/token'], 'k' => 'test|{#request.headers[\'iss\']}', 'other' => 'a test of things'];
        [, , $raw] = $this->anonymise($in);
        $out = json_decode($raw, true);
        self::assertSame('https://test.maskinporten.no/token', $out['proxy']['target']);
        self::assertSame('a test of things', $out['other']);
        self::assertSame('Eksisterende plan 1', $out['plans'][0]['name']);
        self::assertSame('Eksisterende plan 1', $out['plans'][0]['flows'][0]['name']);
        self::assertSame("Eksisterende plan 1|{#request.headers['iss']}", $out['k'], 'cache key prefix follows the plan name');
    }

    public function testSampleIpv6FormsAreAllMapped(): void
    {
        $in = $this->sample();
        $in['more'] = ['fe80::1', '2a01::5/64', '2001:db8:1::9', 'Mail 14:43:51 at 2026-11-06T14:43:51Z'];
        [, , $raw] = $this->anonymise($in);
        self::assertStringNotContainsString('fe80', $raw);
        self::assertStringNotContainsString('2a01', $raw);
        self::assertStringContainsString('14:43:51', $raw, 'a clock time is not an address');
    }

    public function testExamplePairDescribesTheSameApiAndPlans(): void
    {
        $dir = __DIR__ . '/../docs/gravitee/eksempel/';
        $v4 = json_decode((string) file_get_contents($dir . 'maskinporten-prod.json'), true);
        $upd = json_decode((string) file_get_contents($dir . 'maskinporten-prod-oppdatering.json'), true);
        self::assertSame($v4['api']['id'], $upd['id']);
        self::assertSame($v4['api']['crossId'], $upd['crossId']);
        $old = [];
        foreach ($v4['plans'] as $p) {
            $old[$p['name']] = [$p['id'], $p['crossId']];
        }
        foreach ($upd['plans'] as $p) {
            // The NAV plan is made up by the builder from its id seed, so only the existing plans must line up.
            if (isset($old[$p['name']]) && !str_starts_with($p['name'], 'NAV')) {
                self::assertSame($old[$p['name']], [$p['id'], $p['crossId']], $p['name']);
            }
        }
        self::assertCount(3, array_filter(array_column($upd['plans'], 'name'), fn ($n) => isset($old[$n]) && !str_starts_with($n, 'NAV')));
    }

    public function testSameUuidMapsToTheSameNewUuidEverywhere(): void
    {
        [, , $raw] = $this->anonymise($this->sample());
        $out = json_decode($raw, true);
        self::assertMatchesRegularExpression(self::UUID_RE, $out['id']);
        self::assertSame($out['id'], $out['plans'][0]['api'], 'one UUID in two places');
        self::assertNotSame($out['id'], $out['crossId']);
        self::assertSame($out['crossId'], $out['plans'][0]['id'], 'case-insensitive: same UUID in upper case');
    }

    public function testOutputIsDeterministic(): void
    {
        [, , $a] = $this->anonymise($this->sample());
        [, , $b] = $this->anonymise($this->sample());
        self::assertSame($a, $b);
        self::assertStringEndsWith("\n", $a);
    }

    public function testReplaceOptionSwapsPlainText(): void
    {
        $in = $this->sample();
        $in['description'] = 'claim for Acme University';
        [$code, $msg, $raw] = $this->anonymise($in, ['--replace', 'Acme University=institusjonen']);
        self::assertSame(0, $code, $msg);
        self::assertSame('claim for institusjonen', json_decode($raw, true)['description']);
    }

    public function testMissingArgumentsGiveUsageAndExit2(): void
    {
        [$code] = $this->script([]);
        self::assertSame(2, $code);
    }

    public function testCommittedExamplesAndFixturesCarryNoInstanceIdentity(): void
    {
        $files = array_merge(glob(__DIR__ . '/../docs/gravitee/eksempel/*.json'), glob(__DIR__ . '/fixtures/gravitee/*.json'));
        self::assertGreaterThanOrEqual(6, count($files));
        foreach ($files as $f) {
            $raw = (string) file_get_contents($f);
            $n = basename($f);
            preg_match_all('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+/', $raw, $m);
            self::assertSame([], array_values(array_diff(array_unique($m[0]), ['api-eier@institusjon.example'])), "$n: e-mail addresses");
            self::assertDoesNotMatchRegularExpression('/gw-(?!INSTITUSJON)/', $raw, "$n: gateway host");
            self::assertDoesNotMatchRegularExpression('/"(primaryOwner|members|created_at|updated_at|deployed_at)"/', $raw, $n);
            self::assertDoesNotMatchRegularExpression('/\b\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}\b/', preg_replace('/\b(?:192\.0\.2|198\.51\.100|203\.0\.113)\.\d+/', '', $raw), "$n: IP addresses");
            self::assertDoesNotMatchRegularExpression('#(?:192\.0\.2|198\.51\.100|203\.0\.113)\.\d+/(?:\d|1\d|2[0-3])\b#', $raw, "$n: IPv4 range wider than /24");
            preg_match_all('/(?<![0-9A-Za-z:])[0-9A-Fa-f:]*:[0-9A-Fa-f:.]*:[0-9A-Fa-f:.]*/', $raw, $v6);
            foreach ($v6[0] as $a) {
                if (@inet_pton($a) !== false && $a !== '::') {
                    self::assertStringStartsWith('2001:db8:', strtolower($a), "$n: IPv6 $a");
                }
            }
            self::assertDoesNotMatchRegularExpression('/"(createdAt|updatedAt|deployedAt|publishedAt)"/', $raw, $n);
            self::assertDoesNotMatchRegularExpression('/forskningsr|folkeregister|DF[OØ]\b|NFR\b|\bfreg\b|Mal av/i', $raw, "$n: other integrations / network");
        }
    }
}
