<?php

namespace App;

use App\Domain\Pdf\OrgNames;
use App\Source\ReceivedFrom;

final readonly class Config
{
    /**
     * Settings from before the app went through IntArk's gateway. Gravitee now holds the Maskinporten
     * client, the scopes and the NAV URLs.
     */
    private const OBSOLETE_KEYS = [
        'MASKINPORTEN_WELL_KNOWN_URL',
        'MASKINPORTEN_CLIENT_ID',
        'MASKINPORTEN_KEY_PATH',
        'K9_SCOPE',
        'SYKEPENGER_BASE_URL',
        'FORELDREPENGER_BASE_URL',
        'K9_BASE_URL',
        'SYSTEMBRUKER_MAP',
    ];

    /** Settings that were renamed or removed: still set means the .env is stale, so the run stops. */
    private const RENAMED_KEYS = [
        'INN_API_URL'   => 'renamed to NAME_API_URL (now the full endpoint URL, not a base URL)',
        'INN_API_TOKEN' => 'renamed to NAME_API_TOKEN',
        'BAM_ENABLED'   => 'removed: names come from the name API (NAME_API_URL, NAME_API_TOKEN)',
        'BAM_DSN'       => 'removed: names come from the name API (NAME_API_URL, NAME_API_TOKEN)',
        'BAM_USER'      => 'removed: names come from the name API (NAME_API_URL, NAME_API_TOKEN)',
        'BAM_PASS'      => 'removed: names come from the name API (NAME_API_URL, NAME_API_TOKEN)',
    ];

    /** @param YtelseSource[] $sources */
    public function __construct(
        public string $gatewayApiKey,
        public array $orgNumbers,
        public string $storageRoot,
        public string $stateDbPath,
        public array $sources,
        public ReceivedFrom $archiveFrom,
        public ?string $nameApiToken = null,
        public ?string $nameApiUrl = null,
        public bool $namesOptional = false,
        public OrgNames $orgNames = new OrgNames([]),
    ) {}

    /**
     * NAV's documents carry only the national ID, so without a name source their folders become
     * "Ukjent_…" for good. Returns why the run should not start, or null. NAMES_OPTIONAL=true accepts it.
     */
    public function nameSourceProblem(): ?string
    {
        // Every source needs it: sykmeldinger, which carried names, are no longer fetched.
        $needsNames = array_filter($this->sources, fn(YtelseSource $s) => $s->enabled);
        if ($needsNames === [] || $this->nameSource() !== 'none' || $this->namesOptional) {
            return null;
        }

        return 'No name source: set NAME_API_URL and NAME_API_TOKEN (see docs/navne-api.md), '
            . 'or NAMES_OPTIONAL=true to file everyone under "Ukjent_" folders';
    }

    /** A start warning naming the ORG_NUMBERS entries that ORG_NAMES has no name for, or null. */
    public function orgNamesWarning(): ?string
    {
        $missing = array_values(array_filter($this->orgNumbers, fn(string $o) => $this->orgNames->name($o) === null));
        if ($missing === []) {
            return null;
        }

        return 'ORG_NAMES has no name for ' . implode(', ', $missing) . ': their PDFs show only the org number';
    }

    /** Where names by national ID come from: the configured name API, or nowhere (placeholders). */
    public function nameSource(): string
    {
        return $this->nameApiToken !== null ? 'name-api' : 'none';
    }

    public static function fromEnv(array $env): self
    {
        foreach (self::RENAMED_KEYS as $old => $what) {
            if (trim((string) ($env[$old] ?? '')) !== '') {
                throw new \InvalidArgumentException("{$old} is no longer used: {$what}");
            }
        }

        $required = [
            'GATEWAY_BASE_URL',
            'GATEWAY_API_KEY',
            'STORAGE_ROOT',
            'STATE_DB_PATH',
            'ARCHIVE_FROM',
        ];

        foreach ($required as $key) {
            if (trim((string) ($env[$key] ?? '')) === '') {
                throw new \InvalidArgumentException("Missing required environment variable: {$key}");
            }
        }

        // The API key goes in a header on every call.
        if (!str_starts_with($env['GATEWAY_BASE_URL'], 'https://')) {
            throw new \InvalidArgumentException('GATEWAY_BASE_URL must use https');
        }

        $orgNumbers = array_values(array_filter(
            array_map('trim', explode(',', $env['ORG_NUMBERS'] ?? '')),
            fn(string $v) => $v !== ''
        ));

        $sources = self::buildSources(rtrim($env['GATEWAY_BASE_URL'], '/'), $env);

        $nameApiToken = trim((string) ($env['NAME_API_TOKEN'] ?? '')) ?: null;
        $nameApiUrl   = rtrim(trim((string) ($env['NAME_API_URL'] ?? '')), '/') ?: null;
        if ($nameApiToken !== null) {
            if ($nameApiUrl === null) {
                throw new \InvalidArgumentException('NAME_API_URL is required when NAME_API_TOKEN is set');
            }
            // The token goes in a header on every call.
            if (!str_starts_with($nameApiUrl, 'https://')) {
                throw new \InvalidArgumentException('NAME_API_URL must use https');
            }
        }

        $archiveFrom = trim($env['ARCHIVE_FROM']);
        try {
            $archiveFrom = new ReceivedFrom($archiveFrom);
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException("ARCHIVE_FROM: {$e->getMessage()}", 0, $e);
        }

        return new self(
            gatewayApiKey: $env['GATEWAY_API_KEY'],
            orgNumbers: $orgNumbers,
            storageRoot: $env['STORAGE_ROOT'],
            stateDbPath: $env['STATE_DB_PATH'],
            sources: $sources,
            nameApiToken: $nameApiToken,
            nameApiUrl: $nameApiUrl,
            namesOptional: filter_var($env['NAMES_OPTIONAL'] ?? 'false', FILTER_VALIDATE_BOOLEAN),
            archiveFrom: $archiveFrom,
            orgNames: OrgNames::parse((string) ($env['ORG_NAMES'] ?? '')),
        );
    }

    /**
     * Obsolete settings that are still set, so the caller can warn about them.
     *
     * @return string[]
     */
    public static function obsoleteKeys(array $env): array
    {
        return array_values(array_filter(
            self::OBSOLETE_KEYS,
            fn(string $k) => ($env[$k] ?? '') !== '',
        ));
    }

    /** @return YtelseSource[] */
    public function enabledSources(): array
    {
        return array_values(array_filter($this->sources, fn(YtelseSource $s) => $s->enabled));
    }

    /** @return YtelseSource[] */
    private static function buildSources(string $gateway, array $env): array
    {
        return [
            new YtelseSource(
                id: 'sykepenger',
                baseUrl: "{$gateway}/sykepenger",
                altinnResource: 'nav_sykepenger_inntektsmelding',
                kind: 'sykepenger',
                ytelseTypes: [],
                enabled: filter_var($env['SYKEPENGER_ENABLED'] ?? 'true', FILTER_VALIDATE_BOOLEAN),
            ),
            new YtelseSource(
                id: 'foreldrepenger',
                baseUrl: "{$gateway}/fp",
                altinnResource: 'nav_foreldrepenger_inntektsmelding',
                kind: 'im-hent',
                ytelseTypes: ['FORELDREPENGER', 'SVANGERSKAPSPENGER'],
                enabled: filter_var($env['FORELDREPENGER_ENABLED'] ?? 'true', FILTER_VALIDATE_BOOLEAN),
            ),
            new YtelseSource(
                id: 'k9',
                baseUrl: "{$gateway}/k9",
                altinnResource: 'nav_sykdom-i-familien_inntektsmelding',
                kind: 'im-hent',
                ytelseTypes: [
                    'PLEIEPENGER_SYKT_BARN',
                    'PLEIEPENGER_I_LIVETS_SLUTTFASE',
                    'OMSORGSPENGER',
                    'OPPLÆRINGSPENGER',
                ],
                enabled: filter_var($env['K9_ENABLED'] ?? 'true', FILTER_VALIDATE_BOOLEAN),
            ),
        ];
    }
}
