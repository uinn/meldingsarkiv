<?php

declare(strict_types=1);

namespace App\Tests\Domain\Pdf;

use App\Domain\Pdf\FieldAudit;
use PHPUnit\Framework\TestCase;

final class FieldAuditTest extends TestCase
{
    public function testReportsLeafPathsNotKnownWithListIndexesAsStar(): void
    {
        $json = ['a' => 1, 'b' => ['c' => 2, 'x' => 3], 'l' => [['fom' => 'd', 'ny' => 1]], 'n' => null, 'e' => []];
        self::assertSame(['b.x', 'l.*.ny'], FieldAudit::unknownPaths($json, ['a', 'b.c', 'l.*.fom', 'n.y', 'e.*.z']));
    }

    public function testNullOrEmptyIsKnownWhenAnyKnownPathStartsWithIt(): void
    {
        self::assertSame(['m'], FieldAudit::unknownPaths(['n' => null, 'e' => [], 'm' => null], ['n.y', 'e.*.z']));
    }
}
