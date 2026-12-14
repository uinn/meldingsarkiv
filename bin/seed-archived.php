#!/usr/bin/env php
<?php
/**
 * seed-archived.php: record documents already in the old archive as archived (cutover, docs/cutover.md).
 *
 * Usage: php bin/seed-archived.php <seed.tsv>   (state database: STATE_DB_PATH from .env)
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

Dotenv\Dotenv::createImmutable(dirname(__DIR__))->safeLoad();

if (($argv[1] ?? '') === '') {
    fwrite(STDERR, "Usage: php bin/seed-archived.php <seed.tsv>\n");
    exit(2);
}
try {
    $config = App\Config::fromEnv($_ENV);
    $pdo = new PDO('sqlite:' . $config->stateDbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $state = new App\Storage\StateStore($pdo);
    $state->init();
    $n = (new App\Storage\SeedImport($state))->import($argv[1]);
    fwrite(STDOUT, "{$n} documents recorded as already archived\n");
} catch (Throwable $e) {
    fwrite(STDERR, '[ERROR] ' . $e->getMessage() . "\n");
    exit(1);
}
