#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Api\JsonHttp;
use App\Archiver;
use App\Config;
use App\Domain\HttpNameLookup;
use App\Domain\InntektsmeldingPdf;
use App\Domain\NameResolver;
use App\Domain\PathResolver;
use App\Log\ImportLog;
use App\Log\StderrLogger;
use App\Source\ImHentSource;
use App\Source\SykepengerSource;
use App\Storage\ArchiveWriter;
use App\Storage\StateStore;

try {
    App\EnvFile::load(dirname(__DIR__));
    $config = Config::fromEnv($_ENV);

    // --- State DB (SQLite) ---
    $pdo = new PDO(
        'sqlite:' . $config->stateDbPath,
        null,
        null,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
    $state = new StateStore($pdo);
    $state->init();

    // --- Logger ---
    $logger = new StderrLogger();

    // --- Names by national ID: the configured name API, if any ---
    $nameLookup = $config->nameSource() === 'name-api'
        ? new HttpNameLookup(new \GuzzleHttp\Client(), (string) $config->nameApiUrl, (string) $config->nameApiToken)
        : null;
    if (($problem = $config->nameSourceProblem()) !== null) {
        throw new \RuntimeException($problem);
    }
    if ($nameLookup === null) {
        $logger->warning('No name source (NAMES_OPTIONAL=true): everyone is filed under an "Ukjent_" folder');
    }

    if (($orgNamesWarning = $config->orgNamesWarning()) !== null) {
        $logger->warning($orgNamesWarning);
    }

    foreach (Config::obsoleteKeys($_ENV) as $key) {
        $logger->warning("{$key} is no longer used; the IntArk gateway handles Maskinporten, scopes and NAV URLs");
    }

    // --- HTTP via IntArk's gateway ---
    $jsonHttp = new JsonHttp(new \GuzzleHttp\Client(), $config->gatewayApiKey);

    // --- Build one Source per enabled YtelseSource ---
    $sources = [];
    foreach ($config->enabledSources() as $cfg) {
        $sources[] = match ($cfg->kind) {
            'sykepenger' => new SykepengerSource($cfg, $jsonHttp, logger: $logger, receivedFrom: $config->archiveFrom),
            'im-hent'    => new ImHentSource($cfg, $jsonHttp, 'time', logger: $logger, receivedFrom: $config->archiveFrom),
            default      => throw new \RuntimeException("Unknown source kind: {$cfg->kind}"),
        };
    }

    // --- Domain / storage ---
    $names     = new NameResolver($state, $nameLookup, $logger);
    $paths     = new PathResolver($config->storageRoot);
    $writer    = new ArchiveWriter($config->storageRoot);
    $imPdf     = new InntektsmeldingPdf(__DIR__ . '/../templates', $logger, $config->orgNames);
    $importLog = new ImportLog($config->storageRoot);

    // --- Run ---
    $archiver = new Archiver($sources, $state, $names, $paths, $writer, $imPdf, $importLog, $logger);
    $failures = $archiver->run($config->orgNumbers);

    exit($failures > 0 ? 1 : 0);
} catch (\Throwable $e) {
    fwrite(STDERR, '[ERROR] ' . $e->getMessage() . "\n");
    exit(1);
}
