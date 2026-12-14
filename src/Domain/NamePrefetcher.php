<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * A name lookup that can ask for many national IDs at once before they are needed.
 */
interface NamePrefetcher
{
    /** @param iterable<string> $fnrs */
    public function prefetch(iterable $fnrs): void;
}
