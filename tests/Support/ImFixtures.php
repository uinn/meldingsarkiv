<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Source\RawDoc;

final class ImFixtures
{
    /**
     * Loads tests/fixtures/im/{name}.json. $set is keyed by dot path into `json`; null sets null.
     *
     * @param array<string,mixed> $set
     */
    public static function doc(string $name, array $set = []): RawDoc
    {
        $raw = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/im/' . $name . '.json'), true, 512, JSON_THROW_ON_ERROR);
        $json = $raw['json'];
        foreach ($set as $path => $value) {
            $ref = &$json;
            foreach (explode('.', (string) $path) as $key) {
                if (!is_array($ref)) {
                    $ref = [];
                }
                $ref = &$ref[$key];
            }
            $ref = $value;
            unset($ref);
        }

        return new RawDoc($raw['sourceId'], 'inntektsmelding', $raw['ytelse'], $raw['id'], $raw['fnr'], $json, null, 'GODKJENT', $raw['sykmeldingsperioder'] ?? null);
    }
}
