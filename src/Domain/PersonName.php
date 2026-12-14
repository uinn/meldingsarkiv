<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * A legal name with surname and given name kept apart: file names use surname first (as the old
 * archive did), the PDFs use given name first (as NAV's own PDFs do).
 */
final class PersonName
{
    private function __construct(
        public readonly string $surname,
        public readonly string $given,
    ) {
    }

    /**
     * Trims both parts and collapses inner ASCII whitespace (as the file names always did; other
     * spaces are left for the caller). Null when neither part has a name.
     */
    public static function of(?string $surname, ?string $given): ?self
    {
        $surname = self::clean($surname);
        $given   = self::clean($given);

        return $surname === '' && $given === '' ? null : new self($surname, $given);
    }

    /** "Nordmann Kari": an empty part leaves the other. */
    public function surnameFirst(): string
    {
        return trim("{$this->surname} {$this->given}");
    }

    /** "Kari Nordmann": an empty part leaves the other. */
    public function givenFirst(): string
    {
        return trim("{$this->given} {$this->surname}");
    }

    private static function clean(?string $part): string
    {
        $part = trim((string) $part);

        return preg_replace('/\s+/', ' ', $part) ?? $part;
    }
}
