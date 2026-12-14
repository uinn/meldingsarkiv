<?php

declare(strict_types=1);

namespace App\Tests\Domain;

use App\Domain\PersonName;
use PHPUnit\Framework\TestCase;

final class PersonNameTest extends TestCase
{
    public function testFileOrderIsSurnameFirstAndDisplayOrderIsGivenNameFirst(): void
    {
        $name = PersonName::of('Nordmann', 'Kari Anne');

        self::assertSame('Nordmann Kari Anne', $name->surnameFirst());
        self::assertSame('Kari Anne Nordmann', $name->givenFirst());
    }

    public function testPartsAreTrimmedAndInnerWhitespaceCollapsed(): void
    {
        $name = PersonName::of("  Van  der Berg ", " Ole\tMarius ");

        self::assertSame('Van der Berg Ole Marius', $name->surnameFirst());
        self::assertSame('Ole Marius Van der Berg', $name->givenFirst());
    }

    public function testAnEmptyPartLeavesTheOther(): void
    {
        self::assertSame('Ole', PersonName::of('', 'Ole')->surnameFirst());
        self::assertSame('Ole', PersonName::of(null, 'Ole')->givenFirst());
        self::assertSame('Hansen', PersonName::of('Hansen', ' ')->givenFirst());
    }

    public function testNoNameAtAllIsNull(): void
    {
        self::assertNull(PersonName::of('', ''));
        self::assertNull(PersonName::of(null, " \t"));
    }
}
