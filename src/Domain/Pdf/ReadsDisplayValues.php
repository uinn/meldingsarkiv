<?php

declare(strict_types=1);

namespace App\Domain\Pdf;

/**
 * Reads JSON values into display strings for the PDF views. An odd value is printed as it is and
 * reported through the view's warn() by path, never by value.
 */
trait ReadsDisplayValues
{
    abstract private function warn(string $w): void;

    /** Amount with two decimals; a non-numeric value is printed as it is, with a warning. Null when absent. */
    private function amount(mixed $v, string $path): ?string
    {
        if ($v === null) {
            return null;
        }
        $f = Format::amount($v);
        if ($f !== null) {
            return $f;
        }
        $this->warn($path . ' is not a number');

        return is_scalar($v) ? (string) $v : '';
    }

    /**
     * dd.mm.åååå; a value that is not a date is printed as it is, with a warning. '' when absent, with a
     * "<path> missing" warning when the shown section needs the date ($required).
     */
    private function date(mixed $v, string $path, bool $required = false): string
    {
        $s = $this->str($v);
        if ($s === null) {
            if ($required) {
                $this->warn($path . ' missing');
            }

            return '';
        }
        $f = Format::date($s);
        if ($f === '') {
            $this->warn($path . ' is not a date');

            return $s;
        }

        return $f;
    }

    /** A non-empty string, or a number as a string; null otherwise. */
    private function str(mixed $v): ?string
    {
        return is_string($v) && $v !== '' ? $v : (is_int($v) || is_float($v) ? (string) $v : null);
    }
}
