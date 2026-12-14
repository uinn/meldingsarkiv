<?php

declare(strict_types=1);

namespace App\Domain;

/** A person's name as the archive uses it: a file-name slug and the name shown in the PDF. */
final class ResolvedName
{
    public function __construct(
        public readonly string $slug,
        public readonly string $display,
    ) {
    }
}
