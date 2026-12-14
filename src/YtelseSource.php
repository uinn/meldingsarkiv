<?php

namespace App;

final readonly class YtelseSource
{
    public function __construct(
        public string $id,
        public string $baseUrl,
        public string $altinnResource,
        public string $kind,
        public array $ytelseTypes,
        public bool $enabled,
    ) {}
}
