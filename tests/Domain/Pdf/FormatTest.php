<?php

declare(strict_types=1);

namespace App\Tests\Domain\Pdf;

use App\Domain\Pdf\Format;
use PHPUnit\Framework\TestCase;

final class FormatTest extends TestCase
{
    public function testAmountsAlwaysHaveTwoDecimals(): void
    {
        self::assertSame("45\u{a0}000,00", Format::amount(45000));
        self::assertSame("45\u{a0}000,00", Format::amount(45000.0));
        self::assertSame("45\u{a0}000,50", Format::amount('45000.5'));
        self::assertSame("1\u{a0}234\u{a0}567,89", Format::amount(1234567.891));
        self::assertSame('0,00', Format::amount(0));
        self::assertNull(Format::amount(null));
        self::assertNull(Format::amount('mye'));
    }

    public function testOtherNumbersDropTrailingZeros(): void
    {
        self::assertSame('3,5', Format::number(3.5));
        self::assertSame('50', Format::number(50.0));
        self::assertSame('37,5', Format::number('37.50'));
        self::assertNull(Format::number(null));
    }

    public function testInnsendtIgnoresFractionAndOffset(): void
    {
        foreach (['2026-11-05T14:16:20.123', '2026-11-05T14:16:20.12', '2026-11-05T14:16:20', '2026-11-05T14:16:20+01:00'] as $t) {
            self::assertSame('5. november 2026 14:16:20', Format::innsendt($t), $t);
        }
        self::assertSame('', Format::innsendt('i går'));
        self::assertSame('', Format::innsendt(null));
    }

    public function testDates(): void
    {
        self::assertSame('01.05.2026', Format::date('2026-05-01'));
        self::assertSame('01.05.2026', Format::date('2026-05-01T00:00:00'));
        self::assertSame('', Format::date('31.12'));
        self::assertSame('Fredag 27. november 2026', Format::longDate('2026-11-27'));
        self::assertSame('Mandag 28. september 2026', Format::longDate('2026-09-28'));
    }

    public function testFnrIsGroupedSixAndFive(): void
    {
        self::assertSame('010199 12345', Format::fnr('01019912345'));
        self::assertSame('123', Format::fnr('123'));
    }

    public function testLongDateWeekdayDoesNotDependOnTheServerTimezone(): void
    {
        $tz = date_default_timezone_get();
        try {
            foreach (['Pacific/Kiritimati', 'Pacific/Pago_Pago', 'Europe/Oslo'] as $zone) { // UTC+14, UTC-11
                date_default_timezone_set($zone);
                self::assertSame('Fredag 27. november 2026', Format::longDate('2026-11-27'), $zone);
            }
        } finally {
            date_default_timezone_set($tz);
        }
    }
}
