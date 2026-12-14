<?php

declare(strict_types=1);

namespace App\Tests\Source;

use App\Source\ReceivedFrom;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReceivedFromTest extends TestCase
{
    public function testDocumentsReceivedBeforeTheDateAreBefore(): void
    {
        $from = new ReceivedFrom('2026-01-01');

        $this->assertTrue($from->isBefore(['mottatTid' => '2025-12-31T23:59:59.123'], 'mottatTid'));
        $this->assertFalse($from->isBefore(['mottatTid' => '2026-01-01T00:00:00'], 'mottatTid'));
        $this->assertFalse($from->isBefore(['mottatTid' => '2026-06-15T10:38:32'], 'mottatTid'));
    }

    // Without a readable receipt time the document is archived rather than silently lost.
    public function testMissingOrUnreadableTimeIsNotBefore(): void
    {
        $from = new ReceivedFrom('2026-01-01');

        $this->assertFalse($from->isBefore([], 'innsendtTid'));
        $this->assertFalse($from->isBefore(['innsendtTid' => null], 'innsendtTid'));
        $this->assertFalse($from->isBefore(['innsendtTid' => '31.12.2025'], 'innsendtTid'));
        $this->assertFalse($from->isBefore(['innsendtTid' => ['2025-12-31']], 'innsendtTid'));
        $this->assertFalse($from->isBefore(['innsendtTid' => '2025-12-31'], null), 'document type without a receipt field');
    }

    #[DataProvider('invalidDates')]
    public function testRejectsAnythingButAnIsoDate(string $date): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ReceivedFrom($date);
    }

    public static function invalidDates(): array
    {
        return [[''], ['2026-13-01'], ['2026-02-30'], ['01.01.2026'], ['2026-1-1'], ['2026-01-01T00:00:00']];
    }
}
