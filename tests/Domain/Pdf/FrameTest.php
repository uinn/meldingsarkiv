<?php

declare(strict_types=1);

namespace App\Tests\Domain\Pdf;

use App\Domain\InntektsmeldingPdf;
use App\Tests\Support\PdfText;
use PHPUnit\Framework\TestCase;

final class FrameTest extends TestCase
{
    use PdfText;

    private InntektsmeldingPdf $pdf;

    protected function setUp(): void
    {
        $this->pdf = new InntektsmeldingPdf(__DIR__ . '/../../../templates');
    }

    public function testFrameHasLogoAndInnsendtLine(): void
    {
        $html = $this->pdf->frame('5. november 2026 14:16:20', '<p>x</p>');
        self::assertStringContainsString('<img', $html);
        self::assertStringContainsString('Innsendt: 5. november 2026 14:16:20', $this->text($html));
        self::assertStringContainsString("font-family: 'Source Sans 3'", $html);
    }

    public function testPdfEmbedsSourceSans3AndNumbersPages(): void
    {
        $one = $this->pdf->renderHtml($this->pdf->frame('', '<p>Ærlig & Sønn Áilu Ŋ</p>'));
        self::assertStringStartsWith('%PDF-', $one);
        self::assertMatchesRegularExpression('~/BaseFont\s*/[A-Z]{6}\+SourceSans3~', $one);
        self::assertSame(1, preg_match_all('~/Type\s*/Page[^s]~', $one));
        $long = $this->pdf->renderHtml($this->pdf->frame('', str_repeat('<p>linje</p>', 40)));
        self::assertSame(2, preg_match_all('~/Type\s*/Page[^s]~', $long));
    }

    public function testPageNumberTextIsSideNAvM(): void
    {
        self::assertSame('Side {PAGE_NUM} av {PAGE_COUNT}', InntektsmeldingPdf::PAGE_TEXT);
    }

    public function testPageNumbersAreDrawnOnEveryPage(): void
    {
        if (trim((string) shell_exec('command -v pdftotext')) === '') {
            self::markTestSkipped('pdftotext (poppler) is not on PATH');
        }
        $two = $this->pdfText($this->pdf->renderHtml($this->pdf->frame('', str_repeat('<p>linje</p>', 40))));
        self::assertStringContainsString('Side 1 av 2', $two);
        self::assertStringContainsString('Side 2 av 2', $two);
        $one = $this->pdfText($this->pdf->renderHtml($this->pdf->frame('', '<p>x</p>')));
        self::assertStringContainsString('Side 1 av 1', $one);
    }

    public function testMissingLogoThrowsNamingTheFile(): void
    {
        $root = sys_get_temp_dir() . '/imtpl' . bin2hex(random_bytes(4));
        mkdir($root . '/templates/pdf', 0700, true);
        mkdir($root . '/fonts');
        $real = __DIR__ . '/../../..';
        copy($real . '/templates/pdf/frame.php', $root . '/templates/pdf/frame.php');
        copy($real . '/fonts/SourceSans3-Regular.ttf', $root . '/fonts/SourceSans3-Regular.ttf');
        copy($real . '/fonts/SourceSans3-Semibold.ttf', $root . '/fonts/SourceSans3-Semibold.ttf');
        $level = ob_get_level();
        try {
            (new InntektsmeldingPdf($root . '/templates'))->frame('', '<p>x</p>');
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('nav-logo.svg', $e->getMessage());
        } finally {
            array_map('unlink', glob($root . '/{templates/pdf,fonts}/*', GLOB_BRACE) ?: []);
            foreach (['/templates/pdf', '/templates', '/fonts', ''] as $d) {
                @rmdir($root . $d);
            }
        }
        self::assertSame($level, ob_get_level());
    }

    public function testFontCacheSymlinkIsRefused(): void
    {
        $root = sys_get_temp_dir() . '/imroot' . bin2hex(random_bytes(4));
        mkdir($root . '/templates', 0700, true);
        mkdir($root . '/var', 0700);
        $target = $root . '/elsewhere';
        mkdir($target);
        symlink($target, $root . '/var/dompdf-fonts');
        try {
            (new InntektsmeldingPdf($root . '/templates'))->renderHtml('<p>x</p>');
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('symlink', $e->getMessage());
        } finally {
            unlink($root . '/var/dompdf-fonts');
            foreach (['/elsewhere', '/var', '/templates', ''] as $d) {
                @rmdir($root . $d);
            }
        }
    }

    private function pdfText(string $pdf): string
    {
        $f = tempnam(sys_get_temp_dir(), 'imfr');
        try {
            file_put_contents($f, $pdf);

            return (string) shell_exec('pdftotext -layout ' . escapeshellarg($f) . ' -');
        } finally {
            unlink($f);
        }
    }
}
