<?php

declare(strict_types=1);

namespace App\Domain\Pdf;

/** Virksomhet names by org number, shown in the PDFs. NAV's documents carry only the number. */
final readonly class OrgNames
{
    /** @param array<string, string> $names */
    public function __construct(private array $names) {}

    /** Parses ORG_NAMES: "orgnr=Navn" entries separated by ";". */
    public static function parse(string $value): self
    {
        $names = [];
        foreach (explode(';', $value) as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            $parts = explode('=', $entry, 2);
            $orgnr = trim($parts[0]);
            $name  = trim($parts[1] ?? '');
            if (!preg_match('/^\d{9}$/', $orgnr) || $name === '') {
                throw new \InvalidArgumentException("ORG_NAMES: bad entry '{$entry}', expected 9-digit orgnr=Name");
            }
            if (isset($names[$orgnr])) {
                throw new \InvalidArgumentException("ORG_NAMES: duplicate org number in entry '{$entry}'");
            }
            $names[$orgnr] = $name;
        }

        return new self($names);
    }

    public function name(string $orgnr): ?string
    {
        return $this->names[$orgnr] ?? null;
    }
}
