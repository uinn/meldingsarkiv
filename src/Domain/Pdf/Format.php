<?php

declare(strict_types=1);

namespace App\Domain\Pdf;

final class Format
{
    private const MONTHS = [
        1 => 'januar', 'februar', 'mars', 'april', 'mai', 'juni',
        'juli', 'august', 'september', 'oktober', 'november', 'desember',
    ];

    private const WEEKDAYS = [
        1 => 'mandag', 'tirsdag', 'onsdag', 'torsdag', 'fredag', 'lørdag', 'søndag',
    ];

    /** Two decimals, comma, NBSP thousands. Null for null or non-numeric. */
    public static function amount(mixed $v): ?string
    {
        if (!is_int($v) && !is_float($v) && !(is_string($v) && is_numeric($v))) {
            return null;
        }

        return number_format((float) $v, 2, ',', "\u{a0}");
    }

    /** Comma decimal mark, no trailing zeros. Null for null or non-numeric. */
    public static function number(mixed $v): ?string
    {
        if (!is_int($v) && !is_float($v) && !(is_string($v) && is_numeric($v))) {
            return null;
        }
        $s = number_format((float) $v, 10, ',', '');
        if (str_contains($s, ',')) {
            $s = rtrim(rtrim($s, '0'), ',');
        }

        return $s === '-0' ? '0' : $s;
    }

    public static function date(?string $iso): string
    {
        $d = self::parse($iso);

        return $d === null ? '' : sprintf('%02d.%02d.%04d', $d[2], $d[1], $d[0]);
    }

    public static function longDate(?string $iso): string
    {
        $d = self::parse($iso);
        if ($d === null) {
            return '';
        }
        $weekday = (int) gmdate('N', gmmktime(12, 0, 0, $d[1], $d[2], $d[0]));

        return sprintf('%s %d. %s %d', mb_convert_case(self::WEEKDAYS[$weekday], MB_CASE_TITLE), $d[2], self::MONTHS[$d[1]], $d[0]);
    }

    public static function innsendt(?string $iso): string
    {
        if ($iso === null || preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2}:\d{2})/', $iso, $m) !== 1) {
            return '';
        }
        $d = self::parse($m[1]);
        if ($d === null) {
            return '';
        }

        return sprintf('%d. %s %d %s', $d[2], self::MONTHS[$d[1]], $d[0], $m[2]);
    }

    public static function fnr(string $fnr): string
    {
        return preg_match('/^\d{11}$/', $fnr) === 1 ? substr($fnr, 0, 6) . ' ' . substr($fnr, 6) : $fnr;
    }

    /** One spelling for both APIs: lower case, ASCII (ø → oe), letters only. */
    public static function key(string $code): string
    {
        return preg_replace('/[^a-z]/', '', strtr(mb_strtolower($code), ['ø' => 'oe', 'å' => 'aa', 'æ' => 'ae'])) ?? $code;
    }

    /** @return array{int,int,int}|null year, month, day from the first 10 chars */
    private static function parse(?string $iso): ?array
    {
        if ($iso === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $iso, $m) !== 1) {
            return null;
        }
        [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];

        return checkdate($mo, $d, $y) ? [$y, $mo, $d] : null;
    }
}
