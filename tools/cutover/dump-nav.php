<?php

declare(strict_types=1);

/**
 * Read-only: list every søknad and inntektsmelding NAV has for ORG_NUMBERS, for match_legacy.py
 * (docs/cutover.md). Writes only what matching needs (source, doctype, id, org, national ID, receipt time)
 * to a 0600 file; keep it outside the repo and delete it after the cutover.
 *
 * Usage: php tools/cutover/dump-nav.php <out.json>
 */

require __DIR__ . '/../../vendor/autoload.php';

use App\Api\JsonHttp;
use App\Config;
use App\Source\ImHentSource;

if ($argc !== 2) {
    fwrite(STDERR, "Usage: php tools/cutover/dump-nav.php <out.json>\n");
    exit(2);
}

Dotenv\Dotenv::createImmutable(__DIR__ . '/../..')->safeLoad();
$config = Config::fromEnv($_ENV);
$http   = new JsonHttp(new GuzzleHttp\Client(), $config->gatewayApiKey);

/** All rows of a loepenr-paged list (NAV returns rows strictly above fraLoepenr, at most 1000 per call). */
$drain = function (string $url, string $org, array $body) use ($http): array {
    $rows = [];
    $from = null;
    while (true) {
        $page = $http->postJson($url, $org, $body + ($from === null ? [] : ['fraLoepenr' => $from]));
        if ($page === []) {
            return $rows;
        }
        $loepenrs = array_map(fn(array $r) => (int) $r['loepenr'], $page);
        $sorted   = $loepenrs;
        sort($sorted);
        if (count($page) >= ImHentSource::PAGE_LIMIT && $sorted !== $loepenrs) {
            throw new RuntimeException("{$url} org {$org}: full page not sorted by loepenr; the dump would be incomplete");
        }
        if ($from !== null && max($loepenrs) <= $from) {
            throw new RuntimeException("{$url} org {$org}: page did not advance past fraLoepenr {$from}");
        }
        array_push($rows, ...$page);
        $from = max($loepenrs);
    }
};

$out = [];
foreach ($config->enabledSources() as $s) {
    foreach ($config->orgNumbers as $org) {
        if ($s->kind === 'sykepenger') {
            foreach ($drain("{$s->baseUrl}/v1/sykepengesoeknader", $org, ['orgnr' => $org]) as $r) {
                $out[] = ['source' => $s->id, 'doctype' => 'sykepengesoeknad', 'id' => $r['soeknadId'],
                    'org' => $org, 'fnr' => $r['fnr'] ?? '', 'received' => $r['mottatTid'] ?? ''];
            }
            foreach ($drain("{$s->baseUrl}/v1/inntektsmeldinger", $org, ['orgnr' => $org]) as $r) {
                $out[] = ['source' => $s->id, 'doctype' => 'inntektsmelding', 'id' => $r['id'],
                    'org' => $org, 'fnr' => $r['sykmeldtFnr'] ?? '', 'received' => $r['innsendtTid'] ?? ''];
            }
            continue;
        }
        foreach ($s->ytelseTypes as $yt) {
            $url = "{$s->baseUrl}/v1/inntektsmelding/hent/inntektsmeldinger";
            foreach ($drain($url, $org, ['orgnr' => $org, 'ytelseType' => $yt]) as $r) {
                $out[] = ['source' => $s->id, 'doctype' => 'inntektsmelding', 'id' => $r['inntektsmeldingId'],
                    'org' => $org, 'fnr' => $r['soekerFnr'] ?? '', 'received' => $r['innsendtTid'] ?? ''];
            }
        }
    }
}

umask(0077);
file_put_contents($argv[1], json_encode($out, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
fwrite(STDERR, count($out) . " documents\n");
