<?php

declare(strict_types=1);

namespace App\Source;

/**
 * ARCHIVE_FROM: the first date (YYYY-MM-DD) whose documents this app archives. Documents NAV received
 * earlier are in the old Altinn 2 archive and are skipped before their PDF is fetched.
 *
 * Compared on the date part of NAV's receipt time (mottatTid, innsendtTid, opprettetTid), which NAV
 * gives as Norwegian local time without an offset.
 */
final readonly class ReceivedFrom
{
    public function __construct(public string $date)
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new \InvalidArgumentException("Not a date (YYYY-MM-DD): '{$date}'");
        }
    }

    /**
     * True when $item[$field] says the document was received before the date. A missing or unreadable
     * time, or a document type without a receipt field (null), is never "before": better archived than lost.
     */
    public function isBefore(array $item, ?string $field): bool
    {
        $time = $field === null ? null : ($item[$field] ?? null);
        if (!is_string($time) || preg_match('/^\d{4}-\d{2}-\d{2}/', $time) !== 1) {
            return false;
        }

        return substr($time, 0, 10) < $this->date;
    }
}
