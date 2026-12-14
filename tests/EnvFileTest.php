<?php

declare(strict_types=1);

namespace App\Tests;

use App\EnvFile;
use PHPUnit\Framework\TestCase;

/** EnvFile loads .env; a parse error names the setting, never its value (cron mails the message). */
final class EnvFileTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/envfile-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testAnUnquotedValueWithSpacesNamesTheSettingButNotTheValue(): void
    {
        file_put_contents($this->dir . '/.env', "ENVFILE_TEST_A=x\nENVFILE_TEST_KEY=secret part two\n");

        try {
            EnvFile::load($this->dir);
            self::fail('expected an exception');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('.env', $e->getMessage());
            self::assertStringContainsString('unexpected whitespace', $e->getMessage());
            self::assertStringContainsString('ENVFILE_TEST_KEY', $e->getMessage());
            self::assertStringContainsString('quote', $e->getMessage());
            self::assertStringNotContainsString('secret', $e->getMessage());
        }
    }

    // The template must load as it stands, so copying it never gives a parse error.
    public function testTheTemplateParsesWithOrgNamesQuoted(): void
    {
        $env = \Dotenv\Dotenv::parse((string) file_get_contents(__DIR__ . '/../.env.example'));
        self::assertSame('999999999=UNIVERSITETET I EKSEMPEL;888888888=EKSEMPEL CAMPUS NORD', $env['ORG_NAMES']);
        \App\Domain\Pdf\OrgNames::parse($env['ORG_NAMES']);
    }

    public function testAMissingFileIsNotAnError(): void
    {
        EnvFile::load($this->dir);
        $this->addToAssertionCount(1);
    }
}
