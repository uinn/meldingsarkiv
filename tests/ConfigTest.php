<?php
namespace App\Tests;
use App\Config;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase {
    public function test_parses_org_numbers_and_defaults(): void {
        $c = Config::fromEnv([
            'GATEWAY_BASE_URL' => 'https://gw.example/nav',
            'GATEWAY_API_KEY' => 'key',
            'ORG_NUMBERS' => '911031981, 911032023',
            'STORAGE_ROOT' => '/tmp/a',
            'STATE_DB_PATH' => '/tmp/s.sqlite3',
            'ARCHIVE_FROM' => '2026-01-01',
        ]);
        $this->assertSame(['911031981','911032023'], $c->orgNumbers);
        $this->assertNull($c->nameApiToken);
        $this->assertNull($c->nameApiUrl);
        $this->assertSame('none', $c->nameSource());
    }

    public function test_name_api_settings_are_read(): void {
        $c = Config::fromEnv(array_merge($this->baseEnv(), [
            'NAME_API_URL' => 'https://names.institusjon.example/v1/names/',
            'NAME_API_TOKEN' => ' t ',
        ]));
        $this->assertSame('https://names.institusjon.example/v1/names', $c->nameApiUrl);
        $this->assertSame('t', $c->nameApiToken);
        $this->assertSame('name-api', $c->nameSource());
    }

    public function test_name_api_url_is_required_with_token(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('NAME_API_URL');
        Config::fromEnv(array_merge($this->baseEnv(), ['NAME_API_TOKEN' => 't', 'NAME_API_URL' => '']));
    }

    public function test_name_api_url_must_be_https(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('NAME_API_URL must use https');
        Config::fromEnv(array_merge($this->baseEnv(), ['NAME_API_TOKEN' => 't', 'NAME_API_URL' => 'http://names.institusjon.example/x']));
    }

    /** @return array<string, array{string, string}> */
    public static function renamedKeys(): array {
        return [
            'INN_API_URL' => ['INN_API_URL', 'NAME_API_URL'],
            'INN_API_TOKEN' => ['INN_API_TOKEN', 'NAME_API_TOKEN'],
            'BAM_ENABLED' => ['BAM_ENABLED', 'removed'],
            'BAM_DSN' => ['BAM_DSN', 'removed'],
            'BAM_USER' => ['BAM_USER', 'removed'],
            'BAM_PASS' => ['BAM_PASS', 'removed'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('renamedKeys')]
    public function test_renamed_settings_fail_loudly(string $old, string $replacement): void {
        try {
            Config::fromEnv(array_merge($this->baseEnv(), [$old => 'x']));
            $this->fail('expected an exception');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString($old, $e->getMessage());
            $this->assertStringContainsString($replacement, $e->getMessage());
        }
    }

    // A stale prod .env must stop at the rename message, even before required settings are checked.
    public function test_renamed_settings_are_checked_before_required_ones(): void {
        $this->expectExceptionMessage('INN_API_TOKEN');
        Config::fromEnv(['INN_API_TOKEN' => 'x']);
    }

    public function test_empty_renamed_settings_are_ignored(): void {
        $c = Config::fromEnv(array_merge($this->baseEnv(), ['INN_API_TOKEN' => '', 'BAM_ENABLED' => '']));
        $this->assertSame('none', $c->nameSource());
    }

    public function test_no_name_source_problem_message_is_neutral(): void {
        $msg = (string) Config::fromEnv($this->baseEnv())->nameSourceProblem();
        $this->assertStringContainsString('NAME_API_TOKEN', $msg);
        $this->assertStringContainsString('NAMES_OPTIONAL=true', $msg);
        $this->assertStringContainsString('docs/navne-api.md', $msg);
        $this->assertStringNotContainsString('README', $msg);
        $this->assertStringNotContainsStringIgnoringCase('inn', $msg);
    }

    // fp/k9 documents carry only the national ID: without a name source their folders would be
    // "Ukjent_" for good, so the run refuses to start unless that is chosen on purpose.
    public function test_fp_without_a_name_source_is_a_problem_unless_names_are_optional(): void {
        $this->assertStringContainsString('NAME_API_TOKEN', (string) Config::fromEnv($this->baseEnv())->nameSourceProblem());
        $this->assertNull(Config::fromEnv(array_merge($this->baseEnv(), ['NAME_API_TOKEN' => 't', 'NAME_API_URL' => 'https://n.example/x']))->nameSourceProblem());
        $this->assertNull(Config::fromEnv(array_merge($this->baseEnv(), ['NAMES_OPTIONAL' => 'true']))->nameSourceProblem());
        // Sykmeldinger are no longer fetched, so sykepenger needs the name source too.
        $this->assertNotNull(Config::fromEnv(array_merge($this->baseEnv(), ['FORELDREPENGER_ENABLED' => 'false', 'K9_ENABLED' => 'false']))->nameSourceProblem());
        $this->assertNull(Config::fromEnv(array_merge($this->baseEnv(), ['SYKEPENGER_ENABLED' => 'false', 'FORELDREPENGER_ENABLED' => 'false', 'K9_ENABLED' => 'false']))->nameSourceProblem());
    }

    private function baseEnv(): array {
        return [
            'GATEWAY_BASE_URL' => 'https://gw.example/nav',
            'GATEWAY_API_KEY' => 'key',
            'STORAGE_ROOT' => '/tmp/a',
            'STATE_DB_PATH' => '/tmp/s.sqlite3',
            'ARCHIVE_FROM' => '2026-01-01',
        ];
    }

    public function test_org_names_default_empty_and_are_parsed(): void {
        $this->assertNull(Config::fromEnv($this->baseEnv())->orgNames->name('999999999'));
        $c = Config::fromEnv(array_merge($this->baseEnv(), ['ORG_NAMES' => '999999999=EKSEMPEL AS; ']));
        $this->assertSame('EKSEMPEL AS', $c->orgNames->name('999999999'));
    }

    // run.php warns once at start, so a missing name is seen before the PDFs are made.
    public function test_org_numbers_without_a_name_give_one_start_warning(): void {
        $env = array_merge($this->baseEnv(), ['ORG_NUMBERS' => '999999999,888888888,777777777']);
        $this->assertSame(
            'ORG_NAMES has no name for 888888888, 777777777: their PDFs show only the org number',
            Config::fromEnv(array_merge($env, ['ORG_NAMES' => '999999999=EKSEMPEL AS']))->orgNamesWarning(),
        );
        $this->assertNull(Config::fromEnv(array_merge($env, [
            'ORG_NAMES' => '999999999=A;888888888=B;777777777=C',
        ]))->orgNamesWarning());
        $this->assertNull(Config::fromEnv($this->baseEnv())->orgNamesWarning());
    }

    public function test_bad_org_names_fail_at_start_quoting_the_entry(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("ORG_NAMES: bad entry '99999999=X'");
        Config::fromEnv(array_merge($this->baseEnv(), ['ORG_NAMES' => '99999999=X']));
    }

    // No default: each installation chooses the first date whose documents it archives, so a stale
    // .env can never silently start from an unintended date.
    public function test_archive_from_is_required(): void {
        $env = $this->baseEnv();
        unset($env['ARCHIVE_FROM']);
        foreach ([$env, array_merge($env, ['ARCHIVE_FROM' => ' '])] as $e) {
            try {
                Config::fromEnv($e);
                $this->fail('expected an exception');
            } catch (\InvalidArgumentException $ex) {
                $this->assertSame('Missing required environment variable: ARCHIVE_FROM', $ex->getMessage());
            }
        }
    }

    public function test_archive_from_is_configurable(): void {
        $c = Config::fromEnv(array_merge($this->baseEnv(), ['ARCHIVE_FROM' => ' 2026-06-15 ']));
        $this->assertSame('2026-06-15', $c->archiveFrom->date);
    }

    public function test_archive_from_must_be_an_iso_date(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ARCHIVE_FROM');
        Config::fromEnv(array_merge($this->baseEnv(), ['ARCHIVE_FROM' => '01.01.2026']));
    }

    public function test_org_numbers_absent_defaults_to_empty(): void {
        $c = Config::fromEnv($this->baseEnv());
        $this->assertSame([], $c->orgNumbers);
    }

    public function test_org_numbers_empty_string_defaults_to_empty(): void {
        $c = Config::fromEnv(array_merge($this->baseEnv(), ['ORG_NUMBERS' => '']));
        $this->assertSame([], $c->orgNumbers);
    }

    public function test_org_numbers_whitespace_and_trailing_comma_trimmed(): void {
        $c = Config::fromEnv(array_merge($this->baseEnv(), ['ORG_NUMBERS' => ' 911031981 , 911032023 ,']));
        $this->assertSame(['911031981', '911032023'], $c->orgNumbers);
    }

    public function test_missing_required_throws(): void {
        $this->expectException(\InvalidArgumentException::class);
        Config::fromEnv([]);
    }

    public function test_missing_gateway_base_url_throws(): void {
        $env = $this->baseEnv();
        unset($env['GATEWAY_BASE_URL']);
        $this->expectExceptionMessage('GATEWAY_BASE_URL');
        Config::fromEnv($env);
    }

    public function test_missing_gateway_api_key_throws(): void {
        $env = $this->baseEnv();
        unset($env['GATEWAY_API_KEY']);
        $this->expectExceptionMessage('GATEWAY_API_KEY');
        Config::fromEnv($env);
    }

    // The API key goes in a header on every call; plain http would send it in clear.
    public function test_gateway_base_url_must_be_https(): void {
        $this->expectExceptionMessage('https');
        Config::fromEnv(array_merge($this->baseEnv(), ['GATEWAY_BASE_URL' => 'http://gw.example/nav']));
    }

    public function test_maskinporten_settings_are_not_required(): void {
        $c = Config::fromEnv($this->baseEnv());
        $this->assertSame('key', $c->gatewayApiKey);
    }

    public function test_obsolete_keys_lists_settings_the_gateway_replaced(): void {
        $this->assertSame(
            ['MASKINPORTEN_CLIENT_ID', 'K9_SCOPE', 'SYKEPENGER_BASE_URL', 'SYSTEMBRUKER_MAP'],
            Config::obsoleteKeys(array_merge($this->baseEnv(), [
                'MASKINPORTEN_CLIENT_ID' => 'cid',
                'K9_SCOPE' => 'x',
                'SYKEPENGER_BASE_URL' => 'https://x',
                'SYSTEMBRUKER_MAP' => 'a=b',
                'MASKINPORTEN_KEY_PATH' => '',
            ])),
        );
        $this->assertSame([], Config::obsoleteKeys($this->baseEnv()));
    }
}
