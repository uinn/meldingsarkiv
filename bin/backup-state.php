#!/usr/bin/env php
<?php
/**
 * backup-state.php: copy the state DB to <dir of STATE_DB_PATH>/backup/state-<Ymd-His>.sqlite3 and keep the
 * 14 newest. Run by deploy/run-archiver.sh after every run (docs/oppsett.md, avsnitt 10).
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

Dotenv\Dotenv::createImmutable(dirname(__DIR__))->safeLoad();

try {
    $config = App\Config::fromEnv($_ENV);
    if (!is_file($config->stateDbPath)) {
        throw new RuntimeException("no state DB at {$config->stateDbPath}");
    }
    $pdo = new PDO('sqlite:' . $config->stateDbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $backups = new App\Storage\StateBackups(dirname($config->stateDbPath) . '/backup');
    $backups->create(new App\Storage\StateStore($pdo), new DateTimeImmutable('now', new DateTimeZone('Europe/Oslo')));
    $backups->prune(14);
} catch (Throwable $e) {
    fwrite(STDERR, '[ERROR] state backup: ' . $e->getMessage() . "\n");
    exit(1);
}
