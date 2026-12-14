<?php

declare(strict_types=1);

namespace App\Tests\Support;

trait PdfText
{
    /** HTML to plain text for assertions. NBSP is kept. */
    private static function text(string $html): string
    {
        $s = html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/[ \t\r\n\f\v]+/u', ' ', $s) ?? $s);
    }
}
