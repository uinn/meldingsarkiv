<?php

declare(strict_types=1);

namespace App\Storage;

final class StateStore
{
    public function __construct(private readonly \PDO $pdo)
    {
    }

    public function init(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS cursor (
                orgnr    TEXT NOT NULL,
                key      TEXT NOT NULL,
                loepenr  INTEGER NOT NULL,
                PRIMARY KEY (orgnr, key)
            )'
        );

        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS open_item (
                orgnr       TEXT NOT NULL,
                source_id   TEXT NOT NULL,
                doctype     TEXT NOT NULL,
                id          TEXT NOT NULL,
                ytelse_type TEXT NOT NULL,
                first_seen  INTEGER NOT NULL,
                PRIMARY KEY (source_id, doctype, id)
            )'
        );

        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS archived (
                source_id  TEXT NOT NULL,
                doctype    TEXT NOT NULL,
                id         TEXT NOT NULL,
                status_key TEXT NOT NULL,
                filepath   TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime(\'now\')),
                PRIMARY KEY (source_id, doctype, id, status_key)
            )'
        );
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS archived_filepath ON archived (filepath)');

        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS person_navn (
                fnr  TEXT PRIMARY KEY,
                navn TEXT NOT NULL
            )'
        );
    }

    // --- backup ---

    /** Number of documents recorded as archived (seeded or written). */
    public function archivedCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM archived')->fetchColumn();
    }

    /** A consistent copy of the whole database at $path (SQLite VACUUM INTO). Never overwrites. */
    public function backupTo(string $path): void
    {
        if (file_exists($path)) {
            throw new \RuntimeException("backup target exists: {$path}");
        }
        $stmt = $this->pdo->prepare('VACUUM INTO :path');
        $stmt->execute([':path' => $path]);
    }

    // --- cursor ---

    public function cursor(string $orgnr, string $key): ?int
    {
        $stmt = $this->pdo->prepare(
            'SELECT loepenr FROM cursor WHERE orgnr = :orgnr AND key = :key'
        );
        $stmt->execute([':orgnr' => $orgnr, ':key' => $key]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : (int) $value;
    }

    public function setCursor(string $orgnr, string $key, int $loepenr): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT OR REPLACE INTO cursor (orgnr, key, loepenr) VALUES (:orgnr, :key, :loepenr)'
        );
        $stmt->execute([':orgnr' => $orgnr, ':key' => $key, ':loepenr' => $loepenr]);
    }

    // --- open items ---
    // fp/k9 change a document's status in place without a new loepenr, so a cursor reader
    // only sees the first status. Documents still open are tracked here and re-fetched by id.

    public function markOpen(
        string $orgnr,
        string $sourceId,
        string $docType,
        string $id,
        string $ytelseType,
        int $firstSeen,
    ): void {
        // INSERT OR IGNORE keeps first_seen from the first time the item was seen open.
        $stmt = $this->pdo->prepare(
            'INSERT OR IGNORE INTO open_item (orgnr, source_id, doctype, id, ytelse_type, first_seen)
             VALUES (:orgnr, :source_id, :doctype, :id, :ytelse_type, :first_seen)'
        );
        $stmt->execute([
            ':orgnr'       => $orgnr,
            ':source_id'   => $sourceId,
            ':doctype'     => $docType,
            ':id'          => $id,
            ':ytelse_type' => $ytelseType,
            ':first_seen'  => $firstSeen,
        ]);
    }

    public function clearOpen(string $sourceId, string $docType, string $id): void
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM open_item WHERE source_id = :source_id AND doctype = :doctype AND id = :id'
        );
        $stmt->execute([':source_id' => $sourceId, ':doctype' => $docType, ':id' => $id]);
    }

    /** @return list<array{doctype: string, id: string, ytelse_type: string, first_seen: int}> */
    public function openItems(string $orgnr, string $sourceId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT doctype, id, ytelse_type, first_seen FROM open_item
             WHERE orgnr = :orgnr AND source_id = :source_id
             ORDER BY first_seen, doctype, id'
        );
        $stmt->execute([':orgnr' => $orgnr, ':source_id' => $sourceId]);

        return array_map(
            fn(array $r) => [
                'doctype'     => (string) $r['doctype'],
                'id'          => (string) $r['id'],
                'ytelse_type' => (string) $r['ytelse_type'],
                'first_seen'  => (int) $r['first_seen'],
            ],
            $stmt->fetchAll(\PDO::FETCH_ASSOC),
        );
    }

    // --- dedup ---

    /**
     * Convert null statusKey to empty-string sentinel so SQLite's composite PK
     * treats all fp/k9 records with the same (sourceId, docType, id) as one row.
     */
    private function statusKeySentinel(?string $statusKey): string
    {
        return $statusKey ?? '';
    }

    public function seen(string $sourceId, string $docType, string $id, ?string $statusKey): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM archived
             WHERE source_id = :source_id AND doctype = :doctype AND id = :id AND status_key = :status_key'
        );
        $stmt->execute([
            ':source_id'  => $sourceId,
            ':doctype'    => $docType,
            ':id'         => $id,
            ':status_key' => $this->statusKeySentinel($statusKey),
        ]);
        return (int) $stmt->fetchColumn() > 0;
    }

    public function record(string $sourceId, string $docType, string $id, ?string $statusKey, string $filepath): void
    {
        // INSERT OR IGNORE preserves created_at for rows that already exist.
        $stmt = $this->pdo->prepare(
            'INSERT OR IGNORE INTO archived (source_id, doctype, id, status_key, filepath)
             VALUES (:source_id, :doctype, :id, :status_key, :filepath)'
        );
        $stmt->execute([
            ':source_id'  => $sourceId,
            ':doctype'    => $docType,
            ':id'         => $id,
            ':status_key' => $this->statusKeySentinel($statusKey),
            ':filepath'   => $filepath,
        ]);
    }

    /** Whether a document other than $id was archived to $filepath (rows with the same ID share a file). */
    public function filepathTakenByAnother(string $filepath, string $id): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM archived WHERE filepath = :filepath AND id <> :id LIMIT 1');
        $stmt->execute([':filepath' => $filepath, ':id' => $id]);

        return $stmt->fetchColumn() !== false;
    }

    // --- name map ---

    public function putName(string $fnr, string $navn): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT OR REPLACE INTO person_navn (fnr, navn) VALUES (:fnr, :navn)'
        );
        $stmt->execute([':fnr' => $fnr, ':navn' => $navn]);
    }

    public function getName(string $fnr): ?string
    {
        $stmt = $this->pdo->prepare(
            'SELECT navn FROM person_navn WHERE fnr = :fnr'
        );
        $stmt->execute([':fnr' => $fnr]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : (string) $value;
    }
}
