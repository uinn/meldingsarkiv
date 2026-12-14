<?php

namespace App\Tests;

use App\Config;
use App\YtelseSource;
use PHPUnit\Framework\TestCase;

final class YtelseSourceConfigTest extends TestCase
{
    private function baseEnv(): array
    {
        return [
            'GATEWAY_BASE_URL' => 'https://gw.example/nav',
            'GATEWAY_API_KEY' => 'key',
            'STORAGE_ROOT' => '/tmp/storage',
            'STATE_DB_PATH' => '/tmp/state.sqlite3',
            'ARCHIVE_FROM' => '2026-01-01',
        ];
    }

    public function test_all_three_sources_are_enabled_by_default(): void
    {
        $c = Config::fromEnv($this->baseEnv());

        $this->assertSame(['sykepenger', 'foreldrepenger', 'k9'], array_map(fn(YtelseSource $s) => $s->id, $c->enabledSources()));
    }

    public function test_sykepenger_source_has_correct_properties(): void
    {
        $c = Config::fromEnv($this->baseEnv());
        $sources = $c->sources;

        $sykepenger = $this->findSource($sources, 'sykepenger');
        $this->assertNotNull($sykepenger);
        $this->assertSame('sykepenger', $sykepenger->kind);
        $this->assertSame('nav_sykepenger_inntektsmelding', $sykepenger->altinnResource);
        $this->assertSame('https://gw.example/nav/sykepenger', $sykepenger->baseUrl);
        $this->assertSame([], $sykepenger->ytelseTypes);
        $this->assertTrue($sykepenger->enabled);
    }

    public function test_foreldrepenger_source_has_correct_properties(): void
    {
        $c = Config::fromEnv($this->baseEnv());
        $sources = $c->sources;

        $fp = $this->findSource($sources, 'foreldrepenger');
        $this->assertNotNull($fp);
        $this->assertSame('im-hent', $fp->kind);
        $this->assertSame('nav_foreldrepenger_inntektsmelding', $fp->altinnResource);
        $this->assertSame('https://gw.example/nav/fp', $fp->baseUrl);
        $this->assertSame(['FORELDREPENGER', 'SVANGERSKAPSPENGER'], $fp->ytelseTypes);
        $this->assertTrue($fp->enabled);
    }

    public function test_k9_source_is_enabled_by_default(): void
    {
        // Pleiepenger, omsorgspenger and opplæringspenger belong in "00 Annet", as in the old solution.
        $c = Config::fromEnv($this->baseEnv());
        $sources = $c->sources;

        $k9 = $this->findSource($sources, 'k9');
        $this->assertNotNull($k9);
        $this->assertTrue($k9->enabled);
        $this->assertSame('im-hent', $k9->kind);
        $this->assertSame('nav_sykdom-i-familien_inntektsmelding', $k9->altinnResource);
        $this->assertSame([
            'PLEIEPENGER_SYKT_BARN',
            'PLEIEPENGER_I_LIVETS_SLUTTFASE',
            'OMSORGSPENGER',
            'OPPLÆRINGSPENGER',
        ], $k9->ytelseTypes);
    }

    public function test_k9_enabled_via_env_appears_in_enabled_sources(): void
    {
        $c = Config::fromEnv(array_merge($this->baseEnv(), ['K9_ENABLED' => 'true']));
        $ids = array_map(fn(YtelseSource $s) => $s->id, $c->enabledSources());
        $this->assertContains('k9', $ids);
        $this->assertCount(3, $c->enabledSources());
    }

    public function test_k9_routes_through_gateway(): void
    {
        $k9 = $this->findSource(Config::fromEnv($this->baseEnv())->sources, 'k9');
        $this->assertSame('https://gw.example/nav/k9', $k9->baseUrl);
    }

    public function test_gateway_base_url_trailing_slash_is_trimmed(): void
    {
        $c = Config::fromEnv(array_merge($this->baseEnv(), ['GATEWAY_BASE_URL' => 'https://gw.example/nav/test/']));
        $this->assertSame('https://gw.example/nav/test/sykepenger', $this->findSource($c->sources, 'sykepenger')->baseUrl);
    }

    public function test_all_three_sources_present_in_sources_array(): void
    {
        $c = Config::fromEnv($this->baseEnv());
        $this->assertCount(3, $c->sources);
        $ids = array_map(fn(YtelseSource $s) => $s->id, $c->sources);
        $this->assertSame(['sykepenger', 'foreldrepenger', 'k9'], $ids);
    }

    /**
     * @param YtelseSource[] $sources
     */
    private function findSource(array $sources, string $id): ?YtelseSource
    {
        foreach ($sources as $source) {
            if ($source->id === $id) {
                return $source;
            }
        }
        return null;
    }
}
