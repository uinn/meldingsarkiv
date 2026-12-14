<?php

declare(strict_types=1);

namespace App\Tests;

use PHPUnit\Framework\TestCase;

/**
 * deploy/run-archiver.sh, the nightly cron job (docs/oppsett.md, avsnitt 10): runs only with the share mounted, one at a
 * time, never on an empty state DB; keeps the archiver's exit code and output (cron mails output); backs up
 * the state DB after every run. php, flock and findmnt are fakes (tests/fixtures/fake-run).
 */
final class RunArchiverScriptTest extends TestCase
{
    private const SH = __DIR__ . '/../deploy/run-archiver.sh';
    private const FAKES = __DIR__ . '/fixtures/fake-run';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/run-archiver-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/base/current/bin', 0700, true);
        mkdir($this->dir . '/share');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @return array{int, string, list<string>} exit code, output, fake call log */
    private function runWrapper(array $env = [], string $args = ''): array
    {
        $env += [
            'PATH' => self::FAKES . ':' . getenv('PATH'),
            'FAKE_LOG' => $this->dir . '/calls.log',
            'ARCHIVER_BASE' => $this->dir . '/base',
            'ARCHIVER_SHARE' => $this->dir . '/share',
        ];
        $prefix = implode(' ', array_map(fn($k, $v) => $k . '=' . escapeshellarg((string) $v), array_keys($env), $env));
        exec("env {$prefix} bash " . escapeshellarg(self::SH) . " {$args} 2>&1", $out, $code);
        $calls = is_file($this->dir . '/calls.log') ? file($this->dir . '/calls.log', FILE_IGNORE_NEW_LINES) : [];

        return [$code, implode("\n", $out), $calls];
    }

    private static function phpCalls(array $calls): array
    {
        return array_values(array_filter($calls, fn(string $c) => str_starts_with($c, 'XDEBUG_MODE=')));
    }

    public function testStopsWhenTheShareIsNotConfigured(): void
    {
        $env = ['PATH' => self::FAKES . ':' . getenv('PATH'), 'FAKE_LOG' => $this->dir . '/calls.log', 'ARCHIVER_BASE' => $this->dir . '/base'];
        $prefix = implode(' ', array_map(fn($k, $v) => $k . '=' . escapeshellarg($v), array_keys($env), $env));
        exec("env -u ARCHIVER_SHARE {$prefix} bash " . escapeshellarg(self::SH) . ' 2>&1', $out, $code);

        self::assertSame(3, $code);
        self::assertStringContainsString('[ERROR] ARCHIVER_SHARE is not set', implode("\n", $out));
    }

    public function testShareFilesystemTypeIsConfigurable(): void
    {
        [, , $calls] = $this->runWrapper(['ARCHIVER_SHARE_FSTYPE' => 'nfs4']);
        self::assertStringContainsString('-t nfs4', implode("\n", $calls));

        @unlink($this->dir . '/calls.log');
        [, , $calls] = $this->runWrapper();
        self::assertStringContainsString('-t cifs', implode("\n", $calls));
    }

    public function testStopsWhenTheShareIsNotMounted(): void
    {
        [$code, $out, $calls] = $this->runWrapper(['FAKE_MOUNTED' => 0]);

        self::assertSame(3, $code);
        self::assertStringContainsString('not mounted', $out);
        self::assertSame([], self::phpCalls($calls));
    }

    // Real flock: a background process holds the wrapper's lock file (in var/, which only root can write).
    public function testSecondRunExitsWhileFirstHoldsTheLock(): void
    {
        mkdir($this->dir . '/base/var', 0700);
        $holder = proc_open(['flock', $this->dir . '/base/var/run.lock', 'sleep', '5'], [], $pipes);
        usleep(300000);
        try {
            [$code, $out, $calls] = $this->runWrapper();
        } finally {
            proc_terminate($holder);
        }

        self::assertSame(4, $code);
        self::assertStringContainsString('already running', $out);
        self::assertSame([], self::phpCalls($calls));
    }

    public function testRefusesAnEmptyStateWithoutTheFlag(): void
    {
        [$code, $out, $calls] = $this->runWrapper(['FAKE_STATE_COUNT' => 0]);
        self::assertSame(5, $code);
        self::assertStringContainsString('Restore the newest copy', $out);
        self::assertStringContainsString('Do not use --allow-empty-state on an archive that already has files', $out);
        self::assertSame(['XDEBUG_MODE=off state-count.php'], self::phpCalls($calls));

        [$code] = $this->runWrapper(['FAKE_STATE_COUNT' => 0], '--allow-empty-state');
        self::assertSame(0, $code);
    }

    // A PHP warning on stdout next to the count must not slip past the guard.
    public function testAnUnreadableCountIsTreatedAsUnreadable(): void
    {
        [$code, $out] = $this->runWrapper(['FAKE_STATE_COUNT' => "PHP Warning: x\n0"]);

        self::assertSame(5, $code);
        self::assertStringContainsString('cannot read the state DB', $out);
    }

    /**
     * Runs the real bin/state-count.php (the fake php hands it to PHP_BINARY) with the given .env in the
     * release folder; vendor/ is the repo's.
     *
     * @return array{int, string}
     */
    private function runWithRealStateCount(string $env): array
    {
        $current = $this->dir . '/base/current';
        copy(__DIR__ . '/../bin/state-count.php', $current . '/bin/state-count.php');
        symlink(realpath(__DIR__ . '/../vendor'), $current . '/vendor');
        file_put_contents($current . '/.env', $env);
        [$code, $out] = $this->runWrapper(['REAL_PHP' => PHP_BINARY]);

        return [$code, $out];
    }

    private function validEnv(): string
    {
        return "GATEWAY_BASE_URL=https://gw.example/nav
GATEWAY_API_KEY=k
ORG_NUMBERS=999999999
"
            . "STORAGE_ROOT={$this->dir}/share
STATE_DB_PATH={$this->dir}/state.sqlite3
ARCHIVE_FROM=2026-01-01
";
    }

    // A stale .env stops the run with the real reason, not as an unreadable state DB.
    public function testAStaleEnvIsAConfigurationErrorWithTheRealMessage(): void
    {
        [$code, $out] = $this->runWithRealStateCount($this->validEnv() . "INN_API_URL=https://api.example/x
");

        self::assertSame(6, $code, $out);
        self::assertStringContainsString('[ERROR] configuration error; nothing archived', $out);
        self::assertStringContainsString('INN_API_URL is no longer used: renamed to NAME_API_URL', $out);
        self::assertStringNotContainsString('state DB', $out);
        self::assertStringContainsString('INN_API_URL is no longer used', (string) file_get_contents($this->dir . '/base/var/log/run.log'));
    }

    public function testAnUnquotedOrgNamesIsAConfigurationErrorWithTheRealMessage(): void
    {
        [$code, $out] = $this->runWithRealStateCount(
            $this->validEnv() . "ORG_NAMES=999999999=UNIVERSITETET I EKSEMPEL;888888888=EKSEMPEL CAMPUS NORD
",
        );

        self::assertSame(6, $code, $out);
        self::assertStringContainsString('[ERROR] configuration error; nothing archived', $out);
        self::assertStringContainsString('unexpected whitespace', $out);
        self::assertStringContainsString('ORG_NAMES', $out);
    }

    public function testAMissingSettingIsAConfigurationError(): void
    {
        [$code, $out] = $this->runWithRealStateCount(str_replace("ARCHIVE_FROM=2026-01-01\n", '', $this->validEnv()));

        self::assertSame(6, $code, $out);
        self::assertStringContainsString('Missing required environment variable: ARCHIVE_FROM', $out);
    }

    // A state DB that is there but cannot be read stays exit 5, now with the reason.
    public function testABrokenStateDbStaysExit5WithTheReason(): void
    {
        file_put_contents($this->dir . '/state.sqlite3', str_repeat('not a database ', 100));
        [$code, $out] = $this->runWithRealStateCount($this->validEnv());

        self::assertSame(5, $code, $out);
        self::assertStringContainsString('[ERROR] cannot read the state DB; nothing archived', $out);
        self::assertStringContainsString('not a database', $out);
    }

    public function testAValidEnvAndNoStateDbCountsZero(): void
    {
        [$code, $out] = $this->runWithRealStateCount($this->validEnv());

        self::assertSame(5, $code, $out);
        self::assertStringContainsString('the state DB is empty', $out);
    }

    public function testRunsWithXdebugOffAndKeepsTheArchiverExitCode(): void
    {
        [$code, $out, $calls] = $this->runWrapper(['FAKE_RUN_EXIT' => 1, 'FAKE_RUN_OUT' => '[ERROR] x']);

        self::assertSame(1, $code);
        self::assertStringContainsString('[ERROR] x', $out);
        self::assertStringContainsString('[ERROR] x', (string) file_get_contents($this->dir . '/base/var/log/run.log'));
        self::assertContains('XDEBUG_MODE=off run.php', $calls);
    }

    public function testBacksUpStateEvenAfterAFailedRun(): void
    {
        [, , $calls] = $this->runWrapper(['FAKE_RUN_EXIT' => 1]);

        self::assertSame(
            ['XDEBUG_MODE=off state-count.php', 'XDEBUG_MODE=off run.php', 'XDEBUG_MODE=off backup-state.php'],
            self::phpCalls($calls),
        );
    }

    // A normal night prints nothing, so cron sends no mail, but the log shows the run happened.
    public function testQuietNightPrintsNothingButIsLogged(): void
    {
        [$code, $out] = $this->runWrapper();

        self::assertSame(0, $code);
        self::assertSame('', $out);
        $log = (string) file_get_contents($this->dir . '/base/var/log/run.log');
        self::assertStringContainsString('start', $log);
        self::assertStringContainsString('end rc=0', $log);
    }

    public function testEarlyExitsAreLoggedToo(): void
    {
        $this->runWrapper(['FAKE_MOUNTED' => 0]);

        self::assertStringContainsString('not mounted', (string) file_get_contents($this->dir . '/base/var/log/run.log'));
    }

    public function testCronLineRunsAt0100AsRootAndSetsMailtoAndShare(): void
    {
        $cron = (string) file_get_contents(__DIR__ . '/../deploy/cron.d/inntektsmelding');

        self::assertMatchesRegularExpression('/^MAILTO=drift@institusjon\.example$/m', $cron);
        self::assertMatchesRegularExpression('~^0 1 \* \* \* root /opt/inntektsmelding/current/deploy/run-archiver\.sh$~m', $cron);
        self::assertMatchesRegularExpression('~^ARCHIVER_SHARE=/mnt/nav-arkiv$~m', $cron);
        self::assertTrue(is_executable(self::SH), 'git archive keeps the mode: the script must be executable');
    }

    public function testLogrotateCoversTheRunLog(): void
    {
        $conf = (string) file_get_contents(__DIR__ . '/../deploy/logrotate.d/inntektsmelding');

        self::assertStringContainsString('/opt/inntektsmelding/var/log/run.log {', $conf);
        self::assertMatchesRegularExpression('/^\s*rotate 12$/m', $conf);
        self::assertMatchesRegularExpression('/^\s*compress$/m', $conf);
    }
}
