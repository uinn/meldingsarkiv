<?php

declare(strict_types=1);

namespace App\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * tools/publish.sh copies one release tag to the public repo's `main` as one commit, after a leak scan
 * (denylist, 11-digit numbers, gitleaks) over every file and the commit/tag message. It never touches
 * `altinn2` and pushes only with --push.
 *
 * Runs against temp repos only: an internal repo (holding a copy of the script), a bare "public" repo
 * with an `altinn2` branch, and a clone of it as the public checkout. No network.
 */
final class PublishScriptTest extends TestCase
{
    private const SH = __DIR__ . '/../tools/publish.sh';
    private const DENIED = 'secret-host.example';

    private string $tmp;
    private string $internal;
    private string $bare;
    private string $pub;
    private string $denylist;
    private string $fakeBin;
    private string $altinn2;
    private string $bareRefs;
    private bool $pushed = false;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/publish-' . bin2hex(random_bytes(4));
        mkdir($this->tmp);
        file_put_contents($this->tmp . '/gitconfig', "[user]\n\tname = Test\n\temail = test@example.org\n"
            . "[init]\n\tdefaultBranch = dev\n[commit]\n\tgpgSign = false\n[tag]\n\tgpgSign = false\n");

        $this->internal = $this->tmp . '/internal';
        $this->bare = $this->tmp . '/public.git';
        $this->pub = $this->tmp . '/public';

        mkdir($this->internal . '/tools', 0777, true);
        copy(self::SH, $this->internal . '/tools/publish.sh');
        chmod($this->internal . '/tools/publish.sh', 0755);
        file_put_contents($this->internal . '/tools/fnr-allowlist.txt', "# synthetic\n01019912345\n");
        file_put_contents($this->internal . '/README.md', "# app\n");
        file_put_contents($this->internal . '/old.txt', "removed in the next release\n");
        $this->git($this->internal, 'init -q');
        $this->commitAndTag('v9.9.9');

        $old = $this->tmp . '/old';
        mkdir($old);
        file_put_contents($old . '/README.md', "# Altinn 2 app\n");
        $this->git($old, 'init -q -b altinn2');
        $this->git($old, 'add -A');
        $this->git($old, 'commit -q -m old-app');
        $this->git($this->tmp, 'init -q --bare ' . escapeshellarg($this->bare));
        $this->git($this->bare, 'symbolic-ref HEAD refs/heads/altinn2');
        $this->git($old, 'push -q ' . escapeshellarg($this->bare) . ' altinn2');
        $this->git($this->tmp, 'clone -q ' . escapeshellarg($this->bare) . ' ' . escapeshellarg($this->pub));

        $this->altinn2 = $this->git($this->bare, 'rev-parse refs/heads/altinn2');
        $this->bareRefs = $this->git($this->bare, 'for-each-ref');

        $this->denylist = $this->tmp . '/denylist.txt';
        file_put_contents($this->denylist, "# INN's operational strings\n\n" . strtoupper(self::DENIED) . "\n10.99.88.\n");

        $this->fakeBin = $this->tmp . '/bin';
        mkdir($this->fakeBin);
        file_put_contents($this->fakeBin . '/gitleaks', "#!/usr/bin/env bash\n"
            . "echo \"\$*\" >> \"\$FAKE_GITLEAKS_LOG\"\nexit \"\${FAKE_GITLEAKS_EXIT:-0}\"\n");
        chmod($this->fakeBin . '/gitleaks', 0755);
    }

    protected function assertPostConditions(): void
    {
        self::assertSame($this->altinn2, $this->git($this->bare, 'rev-parse refs/heads/altinn2'), 'altinn2 in the bare repo');
        self::assertSame($this->altinn2, $this->git($this->pub, 'rev-parse refs/heads/altinn2'), 'altinn2 in the checkout');
        if (!$this->pushed) {
            self::assertSame($this->bareRefs, $this->git($this->bare, 'for-each-ref'), 'nothing pushed without --push');
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    private function env(): array
    {
        return [
            'GIT_CONFIG_GLOBAL' => $this->tmp . '/gitconfig',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'HOME' => $this->tmp,
        ];
    }

    private function git(string $dir, string $args, ?int &$code = null): string
    {
        $prefix = '';
        foreach ($this->env() as $k => $v) {
            $prefix .= $k . '=' . escapeshellarg($v) . ' ';
        }
        $out = [];
        exec("env {$prefix}git -C " . escapeshellarg($dir) . " {$args} 2>&1", $out, $code);
        if (func_num_args() < 3) {
            self::assertSame(0, $code, "git {$args}: " . implode("\n", $out));
        }

        return trim(implode("\n", $out));
    }

    private function commitAndTag(string $tag, string $message = ''): void
    {
        $this->git($this->internal, 'add -A');
        $this->git($this->internal, 'commit -q --allow-empty -m ' . escapeshellarg('work for ' . $tag));
        $this->git($this->internal, $message === ''
            ? 'tag ' . escapeshellarg($tag)
            : 'tag -a -m ' . escapeshellarg($message) . ' ' . escapeshellarg($tag));
    }

    /**
     * Runs the script copied into the internal repo, from an unrelated working directory.
     *
     * @return array{int, string}
     */
    private function publish(string $args, array $env = [], ?string $path = null): array
    {
        $log = $this->tmp . '/gitleaks.log';
        $env += $this->env() + [
            'PATH' => $path ?? $this->fakeBin . ':' . getenv('PATH'),
            'FAKE_GITLEAKS_LOG' => $log,
        ];
        $prefix = '';
        foreach ($env as $k => $v) {
            $prefix .= $k . '=' . escapeshellarg((string) $v) . ' ';
        }
        $cmd = 'cd ' . escapeshellarg($this->tmp) . " && env {$prefix}bash "
            . escapeshellarg($this->internal . '/tools/publish.sh') . " {$args} 2>&1";
        exec($cmd, $out, $code);

        return [$code, implode("\n", $out)];
    }

    private function std(string $tag, string $extra = ''): string
    {
        return '--tag ' . escapeshellarg($tag) . ' --public ' . escapeshellarg($this->pub)
            . ' --denylist ' . escapeshellarg($this->denylist) . ($extra === '' ? '' : ' ' . $extra);
    }

    private function init(): void
    {
        [$code, $out] = $this->publish($this->std('v9.9.9', '--init'));
        self::assertSame(0, $code, $out);
    }

    private function mainCount(): int
    {
        $out = $this->git($this->pub, 'rev-list --count refs/heads/main', $code);

        return $code === 0 ? (int) $out : 0;
    }

    /** A global git config for one publish run: the test identity replaced by $user (null: none). */
    private function gitconfig(?string $email): string
    {
        $file = $this->tmp . '/gitconfig-' . bin2hex(random_bytes(3));
        file_put_contents($file, ($email === null ? '' : "[user]\n\tname = Test\n\temail = {$email}\n")
            . "[commit]\n\tgpgSign = false\n[tag]\n\tgpgSign = false\n");

        return $file;
    }

    /** Branch, refs and files of the public checkout, to compare before and after a failed run. */
    private function pubState(): string
    {
        return $this->git($this->pub, 'branch --show-current') . "\n"
            . $this->git($this->pub, "for-each-ref --format='%(refname) %(objectname)' refs/heads refs/tags") . "\n"
            . $this->git($this->pub, 'status --porcelain --ignored') . "\n"
            . shell_exec('cd ' . escapeshellarg($this->pub) . " && find . -path ./.git -prune -o -print0 | sort -z | xargs -0 md5sum 2>&1");
    }

    /** A synthetic 11-digit number not on the allowlist, built at runtime so this file holds none. */
    private static function stray(): string
    {
        return str_repeat('42', 5) . '4';
    }

    // ---- happy paths

    public function testInitCreatesOrphanMainWithOneRootCommitUnrelatedToAltinn2(): void
    {
        [$code, $out] = $this->publish($this->std('v9.9.9', '--init'));

        self::assertSame(0, $code, $out);
        self::assertSame(1, $this->mainCount());
        self::assertSame('', $this->git($this->pub, 'log --format=%P -1 main'), 'root commit');
        $this->git($this->pub, 'merge-base main altinn2', $mb);
        self::assertNotSame(0, $mb, 'main shares no history with altinn2');
        self::assertSame('Release v9.9.9', $this->git($this->pub, 'log --format=%B -1 main'));
        self::assertSame($this->git($this->internal, 'rev-parse v9.9.9^{tree}'), $this->git($this->pub, 'rev-parse main^{tree}'));
        self::assertSame($this->git($this->pub, 'rev-parse main'), $this->git($this->pub, 'rev-parse v9.9.9^{commit}'));
        self::assertSame('', $this->git($this->pub, 'status --porcelain --ignored'));
        self::assertStringContainsString('push origin', $out, 'prints what it would push');
        self::assertStringContainsString('not pushed', $out);
    }

    public function testASecondTagAddsOneCommitThatReplacesTheTree(): void
    {
        $this->init();
        $first = $this->git($this->pub, 'rev-parse main');
        unlink($this->internal . '/old.txt');
        file_put_contents($this->internal . '/new.txt', "new\n");
        $this->commitAndTag('v9.9.10', 'Release notes for v9.9.10');

        [$code, $out] = $this->publish($this->std('v9.9.10'));

        self::assertSame(0, $code, $out);
        self::assertSame(2, $this->mainCount());
        self::assertSame($first, $this->git($this->pub, 'rev-parse main~1'));
        self::assertSame('Release v9.9.10', $this->git($this->pub, 'log --format=%B -1 main'));
        self::assertSame($this->git($this->internal, 'rev-parse v9.9.10^{tree}'), $this->git($this->pub, 'rev-parse main^{tree}'));
        self::assertFileDoesNotExist($this->pub . '/old.txt');
        self::assertSame('tag', $this->git($this->pub, 'cat-file -t v9.9.10'), 'annotated source tag → annotated public tag');
        self::assertSame('Release notes for v9.9.10', $this->git($this->pub, "tag -l --format='%(contents:subject)' v9.9.10"));
        self::assertSame($this->git($this->pub, 'rev-parse main'), $this->git($this->pub, 'rev-parse v9.9.10^{commit}'));
    }

    public function testPushSendsMainAndTheTagOnly(): void
    {
        $this->pushed = true;
        [$code, $out] = $this->publish($this->std('v9.9.9', '--init --push'));

        self::assertSame(0, $code, $out);
        self::assertSame($this->git($this->pub, 'rev-parse main'), $this->git($this->bare, 'rev-parse refs/heads/main'));
        self::assertSame($this->git($this->pub, 'rev-parse v9.9.9'), $this->git($this->bare, 'rev-parse refs/tags/v9.9.9'));
        self::assertSame(
            "refs/heads/altinn2\nrefs/heads/main\nrefs/tags/v9.9.9",
            $this->git($this->bare, "for-each-ref --format='%(refname)'"),
        );
    }

    public function testWorksWhenTheCheckoutIsOnMainAlready(): void
    {
        $this->init();
        file_put_contents($this->internal . '/new.txt', "new\n");
        $this->commitAndTag('v9.9.10');
        self::assertSame('main', $this->git($this->pub, 'branch --show-current'));

        [$code, $out] = $this->publish($this->std('v9.9.10'));

        self::assertSame(0, $code, $out);
        self::assertSame(2, $this->mainCount());
    }

    // ---- leak scan: nothing is committed on a hit

    /** @return iterable<string, array{string, string}> */
    public static function leakyFiles(): iterable
    {
        yield 'text, other case' => ['docs/drift.md', 'host: ' . self::DENIED . "\n"];
        yield 'json' => ['config/x.json', '{"url": "https://' . self::DENIED . '/a"}'];
        yield 'svg' => ['img/x.svg', '<svg><text>' . self::DENIED . '</text></svg>'];
        yield 'lock' => ['composer.lock', '{"dist": {"url": "https://' . self::DENIED . '"}}'];
        yield 'binary' => ['fonts/x.ttf', "\x00\x01\x02\xffPK\x03\x04" . self::DENIED . "\x00\x00\xfe"];
        yield 'ip prefix' => ['deploy/hosts', "allow 10.99.88.17\n"];
        yield 'dotfile' => ['.env.example', 'HOST=' . self::DENIED . "\n"];
    }

    #[DataProvider('leakyFiles')]
    public function testADenylistHitAnywhereInTheTreeStopsTheInit(string $file, string $content): void
    {
        @mkdir(dirname($this->internal . '/' . $file), 0777, true);
        file_put_contents($this->internal . '/' . $file, $content);
        $this->commitAndTag('v9.9.11');

        [$code, $out] = $this->publish($this->std('v9.9.11', '--init'));

        self::assertSame(1, $code, $out);
        self::assertStringContainsString($file, $out);
        self::assertStringContainsString('nothing committed', $out);
        self::assertSame(0, $this->mainCount());
        self::assertSame('altinn2', $this->git($this->pub, 'branch --show-current'));
        self::assertSame('', $this->git($this->pub, 'status --porcelain --ignored'));
        self::assertSame('', $this->git($this->pub, 'tag -l'));
    }

    // Leading and trailing spaces are part of an entry, so " CAT" finds the word but not "concatenate".
    public function testSpacesAroundADenylistEntryAreKept(): void
    {
        file_put_contents($this->denylist, " WORDX\nWORDX \n", FILE_APPEND);
        file_put_contents($this->internal . '/notes.md', "stays unwordxed and (wordx)\n");
        $this->commitAndTag('v9.9.11');

        [$code, $out] = $this->publish($this->std('v9.9.11', '--init'));
        self::assertSame(0, $code, $out);

        file_put_contents($this->internal . '/notes.md', "runs in wordx\n");
        $this->commitAndTag('v9.9.12');

        [$code, $out] = $this->publish($this->std('v9.9.12'));
        self::assertSame(1, $code, $out);
        self::assertStringContainsString('notes.md', $out);
    }

    public function testADenylistHitInALaterReleaseAddsNoCommit(): void
    {
        $this->init();
        $head = $this->git($this->pub, 'rev-parse main');
        file_put_contents($this->internal . '/notes.md', 'see ' . self::DENIED . "\n");
        $this->commitAndTag('v9.9.10');

        [$code, $out] = $this->publish($this->std('v9.9.10'));

        self::assertSame(1, $code, $out);
        self::assertSame($head, $this->git($this->pub, 'rev-parse main'));
        self::assertSame('', $this->git($this->pub, 'tag -l v9.9.10'));
        self::assertSame('', $this->git($this->pub, 'status --porcelain --ignored'));
    }

    public function testADenylistHitInTheTagMessageFails(): void
    {
        $this->commitAndTag('v9.9.12', 'Deployed to ' . self::DENIED);

        [$code, $out] = $this->publish($this->std('v9.9.12', '--init'));

        self::assertSame(1, $code, $out);
        self::assertStringContainsString('tag message', $out);
        self::assertSame(0, $this->mainCount());
    }

    public function testADenylistHitInTheCommitMessageFails(): void
    {
        $this->commitAndTag(self::DENIED);

        [$code, $out] = $this->publish($this->std(self::DENIED, '--init'));

        self::assertSame(1, $code, $out);
        self::assertStringContainsString('commit message', $out);
        self::assertSame(0, $this->mainCount());
    }

    /** @return iterable<string, array{string}> */
    public static function strayNumbers(): iterable
    {
        yield 'alone' => ['%s'];
        yield 'in json' => ['{"fnr":"%s"}'];
        yield 'after another allowed number' => ['01019912345,%s'];
        yield 'at line start' => ["%s is a person\n"];
    }

    #[DataProvider('strayNumbers')]
    public function testAnElevenDigitNumberNotOnTheAllowlistFails(string $format): void
    {
        file_put_contents($this->internal . '/data.json', sprintf($format, self::stray()));
        $this->commitAndTag('v9.9.13');

        [$code, $out] = $this->publish($this->std('v9.9.13', '--init'));

        self::assertSame(1, $code, $out);
        self::assertStringContainsString('data.json', $out);
        self::assertStringContainsString(self::stray(), $out);
        self::assertSame(0, $this->mainCount());
    }

    public function testAnElevenDigitNumberInABinaryFileFails(): void
    {
        file_put_contents($this->internal . '/x.pdf', "%PDF\x00\xff(" . self::stray() . ")\x00");
        $this->commitAndTag('v9.9.13');

        [$code, $out] = $this->publish($this->std('v9.9.13', '--init'));

        self::assertSame(1, $code, $out);
        self::assertStringContainsString('x.pdf', $out);
    }

    public function testAnElevenDigitNumberInTheTagMessageFails(): void
    {
        $this->commitAndTag('v9.9.13', 'Fixed archive for ' . self::stray());

        [$code, $out] = $this->publish($this->std('v9.9.13', '--init'));

        self::assertSame(1, $code, $out);
        self::assertStringContainsString('tag message', $out);
    }

    public function testAllowlistedAndLongerNumbersPass(): void
    {
        file_put_contents($this->internal . '/data.json', '{"fnr":"01019912345","ts":1765400000000,"id":"' . self::stray() . '9"}');
        $this->commitAndTag('v9.9.14', 'Synthetic 01019912345 is fine');

        [$code, $out] = $this->publish($this->std('v9.9.14', '--init'));

        self::assertSame(0, $code, $out);
        self::assertSame(1, $this->mainCount());
    }

    // ---- leak scan: names, symlinks, identity, encoded content

    public function testADenylistStringInAFileNameFails(): void
    {
        mkdir($this->internal . '/docs');
        file_put_contents($this->internal . '/docs/' . self::DENIED . '.md', "harmless\n");
        $this->commitAndTag('v9.9.15');

        [$code, $out] = $this->publish($this->std('v9.9.15', '--init'));

        self::assertSame(1, $code, $out);
        self::assertStringContainsString('(file names)', $out);
        self::assertSame(0, $this->mainCount());
    }

    public function testADenylistStringInASymlinkTargetFails(): void
    {
        symlink('/srv/' . self::DENIED . '/share', $this->internal . '/share');
        $this->commitAndTag('v9.9.15');

        [$code, $out] = $this->publish($this->std('v9.9.15', '--init'));

        self::assertSame(1, $code, $out);
        self::assertStringContainsString('(file names)', $out);
        self::assertSame(0, $this->mainCount());
    }

    public function testADenylistStringInTheAuthorIdentityFails(): void
    {
        [$code, $out] = $this->publish($this->std('v9.9.9', '--init'), ['GIT_CONFIG_GLOBAL' => $this->gitconfig('ops@' . self::DENIED)]);

        self::assertSame(1, $code, $out);
        self::assertStringContainsString('(identity)', $out);
        self::assertSame(0, $this->mainCount());
    }

    /** @return iterable<string, array{string, string}> */
    public static function encoded(): iterable
    {
        $text = 'host = ' . self::DENIED . "\n";
        yield 'utf-16le with bom' => ['notes.txt', "\xff\xfe" . mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')];
        yield 'utf-16be with bom' => ['notes.txt', "\xfe\xff" . mb_convert_encoding($text, 'UTF-16BE', 'UTF-8')];
        yield 'utf-16le without bom' => ['notes.txt', mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')];
        yield 'utf-16 string inside a binary' => ['fonts/x.ttf', "\x00\x01\xff\xfe" . mb_convert_encoding($text, 'UTF-16BE', 'UTF-8') . "\x00\xff"];
        $long = str_repeat('nothing to see here, ', 5) . $text;
        yield 'base64' => ['config.json', '{"blob":"' . base64_encode($long) . '"}'];
        yield 'base64 url-safe, unpadded' => ['config.json', '{"blob":"' . rtrim(strtr(base64_encode("\xfb\xff" . $long), '+/', '-_'), '=') . '"}'];
    }

    #[DataProvider('encoded')]
    public function testADenylistStringInEncodedContentFails(string $file, string $content): void
    {
        @mkdir(dirname($this->internal . '/' . $file), 0777, true);
        file_put_contents($this->internal . '/' . $file, $content);
        $this->commitAndTag('v9.9.16');

        [$code, $out] = $this->publish($this->std('v9.9.16', '--init'));

        self::assertSame(1, $code, $out);
        self::assertStringContainsString($file . ' (decoded', $out);
        self::assertSame(0, $this->mainCount());
    }

    public function testAnElevenDigitNumberInEncodedContentFails(): void
    {
        file_put_contents($this->internal . '/a.txt', "\xff\xfe" . mb_convert_encoding('fnr ' . self::stray(), 'UTF-16LE', 'UTF-8'));
        file_put_contents($this->internal . '/b.json', base64_encode(str_repeat('x', 80) . ' fnr ' . self::stray()));
        $this->commitAndTag('v9.9.16');

        [$code, $out] = $this->publish($this->std('v9.9.16', '--init'));

        self::assertSame(1, $code, $out);
        self::assertStringContainsString('a.txt (decoded utf-16)', $out);
        self::assertStringContainsString('b.json (decoded base64', $out);
    }

    public function testShortBase64AndPlainBinaryPass(): void
    {
        file_put_contents($this->internal . '/c.json', '{"k":"' . base64_encode('short ' . self::DENIED) . '"}');
        file_put_contents($this->internal . '/d.bin', random_bytes(64));
        $this->commitAndTag('v9.9.17');

        [$code, $out] = $this->publish($this->std('v9.9.17', '--init'));

        self::assertSame(0, $code, $out);
    }

    // ---- gitleaks

    public function testGitleaksRunsOverTheSnapshotAndItsFindingStopsThePublish(): void
    {
        [$code, $out] = $this->publish($this->std('v9.9.9', '--init'), ['FAKE_GITLEAKS_EXIT' => 1]);

        self::assertSame(1, $code, $out);
        self::assertStringContainsString('gitleaks', $out);
        self::assertSame(0, $this->mainCount());
        $log = (string) file_get_contents($this->tmp . '/gitleaks.log');
        self::assertStringStartsWith('dir ', $log);
        self::assertStringContainsString('--redact', $log);
        self::assertStringNotContainsString($this->internal, $log, 'scans the snapshot, not the working tree');
    }

    public function testGitleaksCleanPasses(): void
    {
        [$code, $out] = $this->publish($this->std('v9.9.9', '--init'));

        self::assertSame(0, $code, $out);
        self::assertFileExists($this->tmp . '/gitleaks.log');
        self::assertStringNotContainsString('gitleaks not installed', $out);
    }

    public function testMissingGitleaksIsAWarningNotAFailure(): void
    {
        $dirs = array_filter(
            explode(':', (string) getenv('PATH')),
            fn(string $d) => $d !== '' && !is_executable($d . '/gitleaks'),
        );

        [$code, $out] = $this->publish($this->std('v9.9.9', '--init'), [], implode(':', $dirs));

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('WARNING: gitleaks not installed', $out);
        self::assertFileDoesNotExist($this->tmp . '/gitleaks.log');
        self::assertSame(1, $this->mainCount());
    }

    // ---- usage and state errors: exit 2, nothing done

    public function testInitRefusesWhenMainExists(): void
    {
        $this->init();
        $head = $this->git($this->pub, 'rev-parse main');
        file_put_contents($this->internal . '/new.txt', "new\n");
        $this->commitAndTag('v9.9.10');

        [$code, $out] = $this->publish($this->std('v9.9.10', '--init'));

        self::assertSame(2, $code, $out);
        self::assertStringContainsString('main already exists', $out);
        self::assertSame($head, $this->git($this->pub, 'rev-parse main'));
    }

    public function testInitRefusesWhenTheRemoteHasMain(): void
    {
        $this->pushed = true;
        self::assertSame(0, $this->publish($this->std('v9.9.9', '--init --push'))[0]);
        $clone = $this->tmp . '/public2';
        $this->git($this->tmp, 'clone -q -b altinn2 ' . escapeshellarg($this->bare) . ' ' . escapeshellarg($clone));
        $this->commitAndTag('v9.9.10');

        [$code, $out] = $this->publish('--tag v9.9.10 --public ' . escapeshellarg($clone)
            . ' --denylist ' . escapeshellarg($this->denylist) . ' --init');

        self::assertSame(2, $code, $out);
        self::assertStringContainsString('main already exists', $out);
    }

    public function testWithoutInitMainMustExist(): void
    {
        [$code, $out] = $this->publish($this->std('v9.9.9'));

        self::assertSame(2, $code, $out);
        self::assertStringContainsString('--init', $out);
        self::assertSame(0, $this->mainCount());
    }

    /** @return iterable<string, array{string, string}> */
    public static function badArgs(): iterable
    {
        yield 'no args' => ['', 'usage'];
        yield 'no tag' => ['--public P --denylist D', '--tag'];
        yield 'no public' => ['--tag v9.9.9 --denylist D', '--public'];
        yield 'no denylist' => ['--tag v9.9.9 --public P', '--denylist'];
        yield 'unknown option' => ['--tag v9.9.9 --public P --denylist D --force', 'unknown option'];
        yield 'unknown tag' => ['--tag v0.0.0 --public P --denylist D', 'tag not found'];
        yield 'denylist missing' => ['--tag v9.9.9 --public P --denylist /nonexistent/deny.txt', 'denylist'];
        yield 'public not a checkout' => ['--tag v9.9.9 --public /nonexistent --denylist D', 'not a git checkout'];
    }

    #[DataProvider('badArgs')]
    public function testUsageErrorsExitTwo(string $args, string $message): void
    {
        $args = str_replace(['P', 'D'], [escapeshellarg($this->pub), escapeshellarg($this->denylist)], $args);

        [$code, $out] = $this->publish($args);

        self::assertSame(2, $code, $out);
        self::assertStringContainsString($message, $out);
        self::assertSame(0, $this->mainCount());
    }

    public function testADenylistWithoutEntriesIsAnError(): void
    {
        file_put_contents($this->denylist, "# only a comment\n\n");

        [$code, $out] = $this->publish($this->std('v9.9.9', '--init'));

        self::assertSame(2, $code, $out);
        self::assertStringContainsString('no entries', $out);
    }

    /** @return iterable<string, array{string}> */
    public static function dirt(): iterable
    {
        yield 'untracked' => ['untracked'];
        yield 'modified' => ['modified'];
        yield 'ignored' => ['ignored'];
    }

    #[DataProvider('dirt')]
    public function testADirtyPublicCheckoutIsRefused(string $kind): void
    {
        match ($kind) {
            'untracked' => file_put_contents($this->pub . '/stray.txt', 'x'),
            'modified' => file_put_contents($this->pub . '/README.md', 'changed'),
            'ignored' => file_put_contents($this->pub . '/.git/info/exclude', "vendor/\n") && mkdir($this->pub . '/vendor')
                && file_put_contents($this->pub . '/vendor/x', 'x'),
        };

        [$code, $out] = $this->publish($this->std('v9.9.9', '--init'));

        self::assertSame(2, $code, $out);
        self::assertStringContainsString('not clean', $out);
        self::assertSame(0, $this->mainCount());
    }

    // With status.showUntrackedFiles=no a plain status hides them, and restore's clean would delete them.
    public function testUntrackedFilesCountEvenWhenStatusHidesThem(): void
    {
        $this->git($this->pub, 'config status.showUntrackedFiles no');
        mkdir($this->pub . '/notes');
        file_put_contents($this->pub . '/notes/stray.txt', 'x');

        [$code, $out] = $this->publish($this->std('v9.9.9', '--init'));

        self::assertSame(2, $code, $out);
        self::assertStringContainsString('not clean', $out);
        self::assertFileExists($this->pub . '/notes/stray.txt');
        self::assertSame(0, $this->mainCount());
    }

    public function testAMissingIdentityIsRefusedBeforeAnythingChanges(): void
    {
        $before = $this->pubState();

        [$code, $out] = $this->publish($this->std('v9.9.9', '--init'), ['GIT_CONFIG_GLOBAL' => $this->gitconfig(null), 'EMAIL' => '']);

        self::assertSame(2, $code, $out);
        self::assertStringContainsString('no git identity', $out);
        self::assertSame($before, $this->pubState());
        self::assertSame(0, $this->mainCount());
    }

    public function testMainCheckedOutInAnotherWorktreeIsRefused(): void
    {
        $this->init();
        $this->git($this->pub, 'checkout -q altinn2');
        $this->git($this->pub, 'worktree add -q ' . escapeshellarg($this->tmp . '/wt') . ' main');
        file_put_contents($this->internal . '/new.txt', "new\n");
        $this->commitAndTag('v9.9.10');
        $before = $this->pubState();

        [$code, $out] = $this->publish($this->std('v9.9.10'));

        self::assertSame(2, $code, $out);
        self::assertStringContainsString('another worktree', $out);
        self::assertSame($before, $this->pubState());
    }

    public function testPublicMustBeTheTopOfACheckout(): void
    {
        mkdir($this->pub . '/sub');

        [$code, $out] = $this->publish('--tag v9.9.9 --public ' . escapeshellarg($this->pub . '/sub')
            . ' --denylist ' . escapeshellarg($this->denylist) . ' --init');

        self::assertSame(2, $code, $out);
        self::assertStringContainsString('top of a checkout', $out);
        rmdir($this->pub . '/sub');
    }

    public function testPublicMustNotBeTheInternalRepo(): void
    {
        [$code, $out] = $this->publish('--tag v9.9.9 --public ' . escapeshellarg($this->internal)
            . ' --denylist ' . escapeshellarg($this->denylist) . ' --init');

        self::assertSame(2, $code, $out);
        self::assertStringContainsString('is this repo', $out);
        self::assertSame('', $this->git($this->internal, 'branch --list main'));
    }

    public function testAPublicCheckoutHoldingTheInternalCommitIsRefused(): void
    {
        $this->git($this->pub, 'fetch -q ' . escapeshellarg($this->internal) . ' v9.9.9');

        [$code, $out] = $this->publish($this->std('v9.9.9', '--init'));

        self::assertSame(2, $code, $out);
        self::assertStringContainsString('internal history', $out);
        self::assertSame(0, $this->mainCount());
    }

    // ---- failures after the scan: exit 2 and the checkout is put back

    public function testAFailedInitCommitRestoresTheCheckout(): void
    {
        $this->hook('pre-commit', 'exit 1');
        $before = $this->pubState();

        [$code, $out] = $this->publish($this->std('v9.9.9', '--init'));

        self::assertSame(2, $code, $out);
        self::assertStringContainsString('restored to altinn2', $out);
        self::assertSame($before, $this->pubState());
        self::assertSame(0, $this->mainCount());
        self::assertStringEqualsFile($this->pub . '/README.md', "# Altinn 2 app\n");
    }

    public function testAFailedCommitOnMainRestoresMain(): void
    {
        $this->init();
        unlink($this->internal . '/old.txt');
        file_put_contents($this->internal . '/new.txt', "new\n");
        $this->commitAndTag('v9.9.10');
        $this->hook('pre-commit', 'exit 1');
        $before = $this->pubState();

        [$code, $out] = $this->publish($this->std('v9.9.10'));

        self::assertSame(2, $code, $out);
        self::assertSame($before, $this->pubState());
        self::assertFileExists($this->pub . '/old.txt');
        self::assertFileDoesNotExist($this->pub . '/new.txt');
    }

    public function testAnUnexpectedFailureExitsTwoAndRestores(): void
    {
        $this->init();
        $this->git($this->pub, 'checkout -q altinn2');
        file_put_contents($this->internal . '/new.txt', "new\n");
        $this->commitAndTag('v9.9.10');
        // post-checkout's exit status becomes checkout's: switching to main fails, switching back works.
        $this->hook('post-checkout', '[ "$(git symbolic-ref -q --short HEAD)" != main ]');
        $before = $this->pubState();

        [$code, $out] = $this->publish($this->std('v9.9.10'));

        self::assertSame(2, $code, $out);
        self::assertStringContainsString('unexpected failure', $out);
        self::assertSame($before, $this->pubState());
    }

    private function hook(string $name, string $body): void
    {
        file_put_contents($this->pub . '/.git/hooks/' . $name, "#!/bin/sh\n{$body}\n");
        chmod($this->pub . '/.git/hooks/' . $name, 0755);
    }

    public function testATagAlreadyInThePublicCheckoutIsRefused(): void
    {
        $this->init();

        [$code, $out] = $this->publish($this->std('v9.9.9'));

        self::assertSame(2, $code, $out);
        self::assertStringContainsString('already', $out);
        self::assertSame(1, $this->mainCount());
    }
}
