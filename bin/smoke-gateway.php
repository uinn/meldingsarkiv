#!/usr/bin/env php
<?php
/**
 * smoke-gateway.php: one list call per org and enabled source through the IntArk gateway.
 * Shows whether each org's systembruker and Altinn delegations work. Prints status and row count only.
 *
 * Usage: php bin/smoke-gateway.php [orgnr ...]   (default: ORG_NUMBERS from .env)
 * Exit code 1 if any call failed, 2 on a configuration error (.env or a setting).
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Api\GatewayProbe;
use App\Api\JsonHttp;
use App\Config;

try {
    App\EnvFile::load(dirname(__DIR__));
    $config = Config::fromEnv($_ENV);
} catch (\InvalidArgumentException $e) {
    fwrite(STDERR, '[ERROR] configuration: ' . $e->getMessage() . "\n");
    exit(2);
}
$orgs   = array_slice($argv, 1) ?: $config->orgNumbers;
$probe  = new GatewayProbe(new JsonHttp(new \GuzzleHttp\Client(), $config->gatewayApiKey, 1));

$failed = 0;
foreach ($orgs as $orgnr) {
    foreach ($config->enabledSources() as $source) {
        $r = $probe->probe($orgnr, $source);
        $rows = $r['rows'] === null ? '' : " {$r['rows']} rader";
        printf("%s %-15s %3d%s  %s\n", $orgnr, $source->id, $r['status'], $rows, $r['hint']);
        $failed += $r['status'] === 200 ? 0 : 1;
    }
}

exit($failed > 0 ? 1 : 0);
