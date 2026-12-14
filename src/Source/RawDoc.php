<?php

declare(strict_types=1);

namespace App\Source;

final readonly class RawDoc
{
    public function __construct(
        public string $sourceId,
        public string $docType,
        public string $ytelse,
        public string $id,
        public string $fnr,
        public array $json,
        public ?string $pdfBytes,
        public ?string $statusKey,
        public ?array $sykmeldingsperioder = null,
    ) {}
}
