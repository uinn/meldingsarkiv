<?php

declare(strict_types=1);

namespace App\Domain;

interface NameLookup
{
    /**
     * The legal name, or null if not found.
     */
    public function forFnr(string $fnr): ?PersonName;
}
