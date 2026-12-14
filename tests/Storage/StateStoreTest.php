<?php

namespace App\Tests\Storage;

use App\Storage\StateStore;
use PHPUnit\Framework\TestCase;

class StateStoreTest extends TestCase
{
    private \PDO $pdo;
    private StateStore $store;

    protected function setUp(): void
    {
        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->store = new StateStore($this->pdo);
        $this->store->init();
    }

    // --- backup and count (deploy: the state DB must survive, docs/oppsett.md, avsnitt 10) ---

    public function testArchivedCountOfAFreshStoreIsZero(): void
    {
        $this->assertSame(0, $this->store->archivedCount());
    }

    public function testBackupToWritesAReadableCopy(): void
    {
        $this->store->record('sykepenger', 'sykepengesoeknad', 'a', null, '/x/a.pdf');
        $this->store->record('k9', 'inntektsmelding', 'b', 'GODKJENT', '/x/b.pdf');
        $path = sys_get_temp_dir() . '/state-backup-' . bin2hex(random_bytes(4)) . '.sqlite3';

        try {
            $this->store->backupTo($path);
            $copy = new StateStore(new \PDO('sqlite:' . $path));
            $this->assertSame(2, $copy->archivedCount());
            $this->assertTrue($copy->seen('k9', 'inntektsmelding', 'b', 'GODKJENT'));
        } finally {
            @unlink($path);
        }
    }

    public function testBackupToRefusesToOverwrite(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'state');

        try {
            $this->expectException(\RuntimeException::class);
            $this->store->backupTo($path);
        } finally {
            @unlink($path);
        }
    }

    // --- cursor ---

    public function testCursorReturnsNullWhenAbsent(): void
    {
        $this->assertNull($this->store->cursor('123456789', 'fraLoepenr'));
    }

    public function testCursorRoundTrip(): void
    {
        $this->store->setCursor('123456789', 'fraLoepenr', 42);
        $this->assertSame(42, $this->store->cursor('123456789', 'fraLoepenr'));
    }

    public function testCursorUpdateOverwritesPreviousValue(): void
    {
        $this->store->setCursor('123456789', 'fraLoepenr', 10);
        $this->store->setCursor('123456789', 'fraLoepenr', 99);
        $this->assertSame(99, $this->store->cursor('123456789', 'fraLoepenr'));
    }

    public function testCursorIsolatedByOrgnrAndKey(): void
    {
        $this->store->setCursor('111111111', 'fraLoepenr', 1);
        $this->store->setCursor('222222222', 'fraLoepenr', 2);
        $this->store->setCursor('111111111', 'otherKey', 3);

        $this->assertSame(1, $this->store->cursor('111111111', 'fraLoepenr'));
        $this->assertSame(2, $this->store->cursor('222222222', 'fraLoepenr'));
        $this->assertSame(3, $this->store->cursor('111111111', 'otherKey'));
    }

    // --- open items (fp/k9 documents whose status can still change) ---

    public function testOpenItemsEmptyByDefault(): void
    {
        $this->assertSame([], $this->store->openItems('123456789', 'foreldrepenger'));
    }

    public function testMarkOpenIsListed(): void
    {
        $this->store->markOpen('123456789', 'foreldrepenger', 'inntektsmelding', 'im-1', 'FORELDREPENGER', 1000);

        $this->assertSame(
            [['doctype' => 'inntektsmelding', 'id' => 'im-1', 'ytelse_type' => 'FORELDREPENGER', 'first_seen' => 1000]],
            $this->store->openItems('123456789', 'foreldrepenger'),
        );
    }

    public function testMarkOpenAgainKeepsFirstSeen(): void
    {
        $this->store->markOpen('123456789', 'foreldrepenger', 'inntektsmelding', 'im-1', 'FORELDREPENGER', 1000);
        $this->store->markOpen('123456789', 'foreldrepenger', 'inntektsmelding', 'im-1', 'FORELDREPENGER', 2000);

        $this->assertSame(1000, $this->store->openItems('123456789', 'foreldrepenger')[0]['first_seen']);
    }

    public function testClearOpenRemovesItem(): void
    {
        $this->store->markOpen('123456789', 'foreldrepenger', 'inntektsmelding', 'im-1', 'FORELDREPENGER', 1000);
        $this->store->markOpen('123456789', 'foreldrepenger', 'forespoersel', 'im-1', 'FORELDREPENGER', 1000);

        $this->store->clearOpen('foreldrepenger', 'inntektsmelding', 'im-1');

        $items = $this->store->openItems('123456789', 'foreldrepenger');
        $this->assertCount(1, $items);
        $this->assertSame('forespoersel', $items[0]['doctype']);
    }

    public function testOpenItemsIsolatedByOrgnrAndSource(): void
    {
        $this->store->markOpen('111111111', 'foreldrepenger', 'inntektsmelding', 'im-1', 'FORELDREPENGER', 1000);
        $this->store->markOpen('222222222', 'foreldrepenger', 'inntektsmelding', 'im-2', 'FORELDREPENGER', 1000);
        $this->store->markOpen('111111111', 'k9', 'inntektsmelding', 'im-3', 'OMSORGSPENGER', 1000);

        $ids = array_column($this->store->openItems('111111111', 'foreldrepenger'), 'id');
        $this->assertSame(['im-1'], $ids);
    }

    // --- seen / record ---

    public function testSeenReturnsFalseBeforeRecord(): void
    {
        $this->assertFalse($this->store->seen('sp', 'IM', 'doc-1', 'MOTTATT:2024-01-01T12:00:00Z'));
    }

    public function testSeenReturnsTrueAfterRecord(): void
    {
        $this->store->record('sp', 'IM', 'doc-1', 'MOTTATT:2024-01-01T12:00:00Z', '/archive/doc-1.pdf');
        $this->assertTrue($this->store->seen('sp', 'IM', 'doc-1', 'MOTTATT:2024-01-01T12:00:00Z'));
    }

    public function testSykepengerStatusChangeIsNotSeen(): void
    {
        // Record with first status
        $this->store->record('sp', 'IM', 'doc-1', 'MOTTATT:2024-01-01T12:00:00Z', '/archive/doc-1-v1.pdf');
        $this->assertTrue($this->store->seen('sp', 'IM', 'doc-1', 'MOTTATT:2024-01-01T12:00:00Z'));

        // Different statusKey (status transition) → not seen yet
        $this->assertFalse($this->store->seen('sp', 'IM', 'doc-1', 'GODKJENT:2024-01-02T10:00:00Z'));

        // Record the new status
        $this->store->record('sp', 'IM', 'doc-1', 'GODKJENT:2024-01-02T10:00:00Z', '/archive/doc-1-v2.pdf');
        $this->assertTrue($this->store->seen('sp', 'IM', 'doc-1', 'GODKJENT:2024-01-02T10:00:00Z'));
    }

    public function testFpNullStatusKeyDedupsOnIdAlone(): void
    {
        // fp/k9: statusKey is null → dedup purely on (sourceId, docType, id)
        $this->store->record('fp', 'IM', 'doc-2', null, '/archive/doc-2.pdf');
        $this->assertTrue($this->store->seen('fp', 'IM', 'doc-2', null));

        // Calling record again with null statusKey should not create a duplicate row
        $this->store->record('fp', 'IM', 'doc-2', null, '/archive/doc-2-again.pdf');
        $this->assertTrue($this->store->seen('fp', 'IM', 'doc-2', null));

        // Verify only one row exists in the table
        $count = $this->pdo->query(
            "SELECT COUNT(*) FROM archived WHERE source_id='fp' AND doctype='IM' AND id='doc-2'"
        )->fetchColumn();
        $this->assertSame(1, (int) $count);
    }

    public function testCreatedAtIsStableOnReRecord(): void
    {
        $this->store->record('fp', 'IM', 'doc-3', null, '/archive/doc-3.pdf');
        $first = $this->pdo->query(
            "SELECT created_at FROM archived WHERE source_id='fp' AND doctype='IM' AND id='doc-3'"
        )->fetchColumn();

        // Small sleep to ensure time could differ if created_at were reset
        usleep(100000); // 100ms
        $this->store->record('fp', 'IM', 'doc-3', null, '/archive/doc-3-new.pdf');

        $second = $this->pdo->query(
            "SELECT created_at FROM archived WHERE source_id='fp' AND doctype='IM' AND id='doc-3'"
        )->fetchColumn();

        $this->assertSame($first, $second, 'created_at must remain stable on re-record');
    }

    public function testSeenIsolatedAcrossSources(): void
    {
        $this->store->record('fp', 'IM', 'doc-x', null, '/archive/fp-doc-x.pdf');
        $this->assertTrue($this->store->seen('fp', 'IM', 'doc-x', null));
        $this->assertFalse($this->store->seen('k9', 'IM', 'doc-x', null));
    }

    // --- name map ---

    public function testGetNameReturnsNullWhenAbsent(): void
    {
        $this->assertNull($this->store->getName('12345678901'));
    }

    public function testNameMapRoundTrip(): void
    {
        $this->store->putName('12345678901', 'Ola Nordmann');
        $this->assertSame('Ola Nordmann', $this->store->getName('12345678901'));
    }

    public function testPutNameUpdatesExisting(): void
    {
        $this->store->putName('12345678901', 'Ola Nordmann');
        $this->store->putName('12345678901', 'Kari Nordmann');
        $this->assertSame('Kari Nordmann', $this->store->getName('12345678901'));
    }

    public function testNameMapIsolatedByFnr(): void
    {
        $this->store->putName('11111111111', 'Ola');
        $this->store->putName('22222222222', 'Kari');
        $this->assertSame('Ola', $this->store->getName('11111111111'));
        $this->assertSame('Kari', $this->store->getName('22222222222'));
    }

    // --- init idempotency ---

    public function testFilepathIsFreeWhenNobodyHasIt(): void
    {
        self::assertFalse($this->store->filepathTakenByAnother('/a/x.pdf', 'id-1'));
    }

    public function testFilepathOfTheSameDocumentIsNotTaken(): void
    {
        $this->store->record('sykepenger', 'inntektsmelding', 'id-1', 'A', '/a/x.pdf');

        self::assertFalse($this->store->filepathTakenByAnother('/a/x.pdf', 'id-1'));
    }

    public function testFilepathOfAnotherDocumentIsTaken(): void
    {
        $this->store->record('sykepenger', 'inntektsmelding', 'id-1', 'A', '/a/x.pdf');

        self::assertTrue($this->store->filepathTakenByAnother('/a/x.pdf', 'id-2'));
        self::assertFalse($this->store->filepathTakenByAnother('/a/y.pdf', 'id-2'));
    }

    public function testInitIsIdempotent(): void
    {
        // Calling init a second time must not throw
        $this->store->init();
        $this->store->setCursor('123456789', 'fraLoepenr', 7);
        $this->assertSame(7, $this->store->cursor('123456789', 'fraLoepenr'));
    }
}
