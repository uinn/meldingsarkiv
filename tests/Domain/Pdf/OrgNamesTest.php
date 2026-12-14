<?php

declare(strict_types=1);

namespace App\Tests\Domain\Pdf;

use App\Domain\Pdf\OrgNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OrgNamesTest extends TestCase
{
    public function testParsesEntriesWithWhitespaceAndTrailingSemicolon(): void
    {
        $o = OrgNames::parse('999999999=UNIVERSITETET I EKSEMPEL; 888888888 = EKSEMPEL CAMPUS NORD;');
        self::assertSame('UNIVERSITETET I EKSEMPEL', $o->name('999999999'));
        self::assertSame('EKSEMPEL CAMPUS NORD', $o->name('888888888'));
        self::assertNull($o->name('777777777'));
    }

    public function testEmptyValueIsEmpty(): void
    {
        self::assertNull(OrgNames::parse('')->name('999999999'));
        self::assertNull(OrgNames::parse('  ;  ')->name('999999999'));
    }

    #[DataProvider('badValues')]
    public function testBadEntryFailsNamingTheEntryAndSetting(string $value, string $entry): void
    {
        try {
            OrgNames::parse($value);
            self::fail('expected exception');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('ORG_NAMES', $e->getMessage());
            self::assertStringContainsString("'{$entry}'", $e->getMessage());
        }
    }

    /** @return array<string, array{string, string}> */
    public static function badValues(): array
    {
        return [
            '8-digit orgnr' => ['99999999=X', '99999999=X'],
            'missing ='     => ['999999999', '999999999'],
            'empty name'    => ['999999999=', '999999999='],
            'non-digits'    => ['abc=X', 'abc=X'],
            'second bad'    => ['999999999=OK; 12=Y', '12=Y'],
        ];
    }

    public function testDuplicateOrgnrFails(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ORG_NAMES');
        OrgNames::parse('999999999=A;999999999=B');
    }
}
