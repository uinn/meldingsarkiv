#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Domain\InntektsmeldingPdf;
use App\Log\StderrLogger;
use App\Tests\Support\ImFixtures;

// Dev only: the fixtures loader lives in tests/Support (autoload-dev), absent after composer install --no-dev.
if (!class_exists(ImFixtures::class)) {
    fwrite(STDERR, "render-samples.php is a dev tool: it needs the dev autoload (tests/Support). Run composer install without --no-dev.\n");
    exit(1);
}

if (($argv[1] ?? '') === '') {
    fwrite(STDERR, "Usage: php bin/render-samples.php <outdir>\n");
    exit(2);
}
$outDir = $argv[1];
if (!is_dir($outDir) && !mkdir($outDir, 0775, true) && !is_dir($outDir)) {
    fwrite(STDERR, "Cannot create {$outDir}\n");
    exit(1);
}

$renderer = new InntektsmeldingPdf(__DIR__ . '/../templates', new StderrLogger());
$count    = 0;
foreach (glob(__DIR__ . '/../tests/fixtures/im/*.json') ?: [] as $file) {
    $name = basename($file, '.json');
    file_put_contents($outDir . '/' . $name . '.pdf', $renderer->render(ImFixtures::doc($name), 'Ola Nordmann'));
    $count++;
}
echo "Rendered {$count} sample PDFs to {$outDir}\n";
