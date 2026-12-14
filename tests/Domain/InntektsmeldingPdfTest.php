<?php

declare(strict_types=1);

namespace App\Tests\Domain;

use App\Domain\InntektsmeldingPdf;
use App\Source\RawDoc;
use PHPUnit\Framework\TestCase;

final class InntektsmeldingPdfTest extends TestCase
{
    public function testUnknownYtelseIsAnError(): void
    {
        $renderer = new InntektsmeldingPdf(__DIR__ . '/../../templates');
        $doc      = new RawDoc('k9', 'inntektsmelding', 'NOE_NYTT', 'x-1', '01019912345', [], null, 'GODKJENT');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no PDF layout for k9/NOE_NYTT');
        $renderer->render($doc, 'Ola');
    }

    public function testUnknownSourceIsAnError(): void
    {
        $renderer = new InntektsmeldingPdf(__DIR__ . '/../../templates');
        $doc      = new RawDoc('annet', 'inntektsmelding', 'X', 'x-1', '01019912345', [], null, 'GODKJENT');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no PDF layout for annet/X');
        $renderer->render($doc, 'Ola');
    }
}
