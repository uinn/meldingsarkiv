<?php

declare(strict_types=1);

namespace App\Source;

use App\Storage\StateStore;

interface Source
{
    public function id(): string;

    /**
     * Fetch new documents for $orgnr, using $state for cursor persistence.
     * Calls $onDoc(RawDoc) for each document found. Before the documents of a non-empty list page,
     * calls $onPage with that page's national IDs, so names can be looked up in one batch.
     *
     * @param callable(RawDoc): void          $onDoc
     * @param (callable(list<string>): void)|null $onPage
     */
    public function fetchNew(string $orgnr, StateStore $state, callable $onDoc, ?callable $onPage = null): void;
}
