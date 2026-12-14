#!/usr/bin/env php
<?php
/**
 * state-count.php: print how many documents the state DB records as archived; 0 when there is no state DB
 * (it is not created). deploy/run-archiver.sh refuses to run on 0 (docs/oppsett.md, avsnitt 10).
 *
 * Exit: 0 count printed, 1 the state DB cannot be read, 2 configuration error (.env cannot be parsed or a
 * setting is missing, stale or invalid). The reason goes to stderr.
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

try {
    App\EnvFile::load(dirname(__DIR__));
    $config = App\Config::fromEnv($_ENV);
} catch (Throwable $e) {
    fwrite(STDERR, '[ERROR] configuration: ' . $e->getMessage() . "\n");
    exit(2);
}

try {
    if (!is_file($config->stateDbPath)) {
        echo "0\n";
        exit(0);
    }
    $pdo = new PDO('sqlite:' . $config->stateDbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $state = new App\Storage\StateStore($pdo);
    $state->init();
    echo $state->archivedCount(), "\n";
} catch (Throwable $e) {
    fwrite(STDERR, '[ERROR] state count: ' . $e->getMessage() . "\n");
    exit(1);
}
