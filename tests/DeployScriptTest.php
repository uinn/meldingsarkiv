<?php

declare(strict_types=1);

namespace App\Tests;

use PHPUnit\Framework\TestCase;

/**
 * deploy/deploy.sh --dry-run: ships one commit to the host, switches `current` only after install and
 * syntax checks, never touches shared/ (secrets) or var/ (state DB, logs, backups).
 */
final class DeployScriptTest extends TestCase
{
    private const SH = __DIR__ . '/../deploy/deploy.sh';

    /** @return list<string> the DRY: lines */
    private function dry(string $args = ''): array
    {
        $host = str_contains($args, '--host') ? '' : '--host deploy@host.example ';
        exec('bash ' . escapeshellarg(self::SH) . " --dry-run {$host}{$args} 2>&1", $out, $code);
        self::assertSame(0, $code, implode("\n", $out));

        return array_values(array_filter($out, fn(string $l) => str_starts_with($l, 'DRY: ')));
    }

    private static function head(): string
    {
        return trim((string) shell_exec('git -C ' . escapeshellarg(dirname(__DIR__)) . ' rev-parse HEAD'));
    }

    /** Index of the first line containing $needle. */
    private static function at(array $lines, string $needle): int
    {
        foreach ($lines as $i => $l) {
            if (str_contains($l, $needle)) {
                return $i;
            }
        }
        self::fail("no line with {$needle}:\n" . implode("\n", $lines));
    }

    public function testDryRunShipsTheResolvedShaAndSwitchesCurrentLast(): void
    {
        $sha = self::head();
        $lines = $this->dry('--ref HEAD');

        $ship = self::at($lines, "git archive {$sha}");
        self::assertStringContainsString("/opt/inntektsmelding/releases/{$sha}", $lines[$ship]);
        self::assertStringContainsString('ssh deploy@host.example', $lines[$ship]);
        $composer = self::at($lines, 'composer install --no-dev');
        $lint = self::at($lines, 'php -l');
        $switch = self::at($lines, "ln -sfn releases/{$sha} current");
        self::assertGreaterThan($ship, $composer);
        self::assertGreaterThan($composer, $lint);
        self::assertGreaterThan($lint, $switch);
    }

    public function testEnvIsLinkedFromSharedAndMustExist(): void
    {
        $sha = self::head();
        $all = implode("\n", $this->dry());

        self::assertStringContainsString('test -f /opt/inntektsmelding/shared/.env', $all);
        self::assertStringContainsString("ln -sfn /opt/inntektsmelding/shared/.env /opt/inntektsmelding/releases/{$sha}/.env", $all);
    }

    public function testHostAndBaseCanBeChosen(): void
    {
        $all = implode("\n", $this->dry('--host root@example.test --base /root/cutover-x/trial'));

        self::assertStringContainsString('ssh root@example.test', $all);
        self::assertStringContainsString('/root/cutover-x/trial/releases/', $all);
        self::assertStringNotContainsString('/opt/inntektsmelding', $all);
    }

    public function testHostIsRequired(): void
    {
        foreach (['--dry-run', '--dry-run rollback'] as $args) {
            exec('env -u DEPLOY_HOST bash ' . escapeshellarg(self::SH) . " {$args} 2>&1", $out, $code);

            self::assertSame(2, $code);
            self::assertStringContainsString('deploy: --host (or DEPLOY_HOST) is required', implode("\n", $out));
            $out = [];
        }
    }

    public function testHostCanComeFromTheEnvironment(): void
    {
        exec('DEPLOY_HOST=x@y bash ' . escapeshellarg(self::SH) . ' --dry-run 2>&1', $out, $code);

        self::assertSame(0, $code, implode("\n", $out));
        self::assertStringContainsString('ssh x@y', implode("\n", $out));
    }

    public function testHostFlagBeatsTheEnvironment(): void
    {
        exec('DEPLOY_HOST=x@y bash ' . escapeshellarg(self::SH) . ' --dry-run --host a@b 2>&1', $out, $code);

        self::assertSame(0, $code, implode("\n", $out));
        self::assertStringContainsString('ssh a@b', implode("\n", $out));
        self::assertStringNotContainsString('x@y', implode("\n", $out));
    }

    public function testRollbackPointsCurrentAtThePreviousRelease(): void
    {
        $all = implode("\n", $this->dry('rollback'));

        self::assertStringContainsString('readlink current', $all);
        self::assertStringContainsString('.deployed', $all);
        self::assertStringNotContainsString('git archive', $all);
    }

    public function testNeverTouchesSharedOrVar(): void
    {
        foreach ([$this->dry(), $this->dry('rollback')] as $lines) {
            foreach ($lines as $l) {
                if (preg_match('/\brm\b/', $l) === 1) {
                    self::assertDoesNotMatchRegularExpression('~/(shared|var)\b~', $l, $l);
                }
            }
        }
    }

    // ---- executed against a temp --base with a fake ssh (runs locally) and a fake composer

    /** @return array{int, string} */
    private function deploy(string $base, string $args, array $env = [], string $sh = self::SH): array
    {
        $env += ['PATH' => __DIR__ . '/fixtures/fake-deploy:' . getenv('PATH')];
        $prefix = implode(' ', array_map(fn($k, $v) => $k . '=' . escapeshellarg((string) $v), array_keys($env), $env));
        exec("env {$prefix} bash " . escapeshellarg($sh) . ' --host fake --base ' . escapeshellarg($base) . " {$args} 2>&1", $out, $code);

        return [$code, implode("\n", $out)];
    }

    private function base(): string
    {
        $base = sys_get_temp_dir() . '/deploy-' . bin2hex(random_bytes(4));
        mkdir($base . '/shared', 0700, true);
        touch($base . '/shared/.env');

        return $base;
    }

    private static function sha(string $ref, ?string $repo = null): string
    {
        return trim((string) shell_exec('git -C ' . escapeshellarg($repo ?? dirname(__DIR__)) . ' rev-parse ' . escapeshellarg($ref)));
    }

    /**
     * A throwaway repo with deploy.sh and $commits commits, for tests that deploy older commits. The checkout
     * itself may have a single commit (the public repo gets one per release) or be a shallow clone.
     */
    private static function repoWithHistory(int $commits): string
    {
        $repo = sys_get_temp_dir() . '/deploy-repo-' . bin2hex(random_bytes(4));
        mkdir($repo . '/deploy', 0700, true);
        mkdir($repo . '/src');
        mkdir($repo . '/bin');
        copy(self::SH, $repo . '/deploy/deploy.sh');
        $git = 'git -C ' . escapeshellarg($repo) . ' -c user.name=test -c user.email=test@example.invalid -c commit.gpgsign=false';
        exec($git . ' init -q');
        for ($i = 1; $i <= $commits; $i++) {
            file_put_contents($repo . '/src/Version.php', "<?php\nreturn {$i};\n");
            file_put_contents($repo . '/bin/run.php', "<?php\n");
            exec($git . ' add -A && ' . $git . ' commit -q -m ' . escapeshellarg("commit {$i}"), $out, $code);
            self::assertSame(0, $code, 'git commit in ' . $repo);
        }

        return $repo;
    }

    public function testFirstDeployExitsZeroAndPointsCurrentAtIt(): void
    {
        $base = $this->base();
        try {
            [$code, $out] = $this->deploy($base, '--ref HEAD');

            self::assertSame(0, $code, $out);
            self::assertSame('releases/' . self::sha('HEAD'), readlink($base . '/current'));
            self::assertFileExists($base . '/current/.deployed');
            self::assertSame($base . '/shared/.env', readlink($base . '/current/.env'));
        } finally {
            exec('rm -rf ' . escapeshellarg($base));
        }
    }

    public function testFailedDeployLeavesCurrentAndRollbackSkipsIt(): void
    {
        $base = $this->base();
        $repo = self::repoWithHistory(3);
        $sh = $repo . '/deploy/deploy.sh';
        try {
            self::assertSame(0, $this->deploy($base, '--ref HEAD~2', [], $sh)[0]);
            self::assertSame(0, $this->deploy($base, '--ref HEAD~1', [], $sh)[0]);
            [$code, $out] = $this->deploy($base, '--ref HEAD', ['FAKE_COMPOSER_EXIT' => 1], $sh);

            self::assertNotSame(0, $code);
            self::assertStringContainsString('current not switched', $out);
            self::assertSame('releases/' . self::sha('HEAD~1', $repo), readlink($base . '/current'));

            [$code, $out] = $this->deploy($base, 'rollback', [], $sh);
            self::assertSame(0, $code, $out);
            self::assertSame('releases/' . self::sha('HEAD~2', $repo), readlink($base . '/current'), 'never the failed release');
        } finally {
            exec('rm -rf ' . escapeshellarg($base) . ' ' . escapeshellarg($repo));
        }
    }

    public function testRollbackWithOneReleaseSaysSo(): void
    {
        $base = $this->base();
        try {
            $this->deploy($base, '--ref HEAD');
            [$code, $out] = $this->deploy($base, 'rollback');

            self::assertNotSame(0, $code);
            self::assertStringContainsString('no earlier deployed release', $out);
            self::assertSame('releases/' . self::sha('HEAD'), readlink($base . '/current'));
        } finally {
            exec('rm -rf ' . escapeshellarg($base));
        }
    }

    public function testMissingSharedEnvStopsBeforeInstall(): void
    {
        $base = $this->base();
        unlink($base . '/shared/.env');
        try {
            [$code, $out] = $this->deploy($base, '--ref HEAD');

            self::assertNotSame(0, $code);
            self::assertStringContainsString('current not switched', $out);
            self::assertFileDoesNotExist($base . '/current');
        } finally {
            exec('rm -rf ' . escapeshellarg($base));
        }
    }

    public function testUnknownRefFails(): void
    {
        exec('bash ' . escapeshellarg(self::SH) . ' --dry-run --host x@y --ref no-such-ref-xyz 2>&1', $out, $code);

        self::assertNotSame(0, $code);
    }
}
