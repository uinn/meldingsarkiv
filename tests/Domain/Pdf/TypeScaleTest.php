<?php

declare(strict_types=1);

namespace App\Tests\Domain\Pdf;

use App\Domain\InntektsmeldingPdf;
use App\Tests\Support\ImFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every layout uses the font sizes of NAV's own inntektsmelding PDF (fp/k9 style.css, measured in
 * HR's NAV PDF): text 11px = 8.25pt, section headings 13px = 9.75pt, title 16px = 12pt, page numbers
 * 10px = 7.5pt. HR asked for this so more inntektsmeldinger fit on one page.
 */
final class TypeScaleTest extends TestCase
{
    private const TEXT = 8.25;
    private const SCALE = [7.5, 8.25, 9.75, 12.0];

    /** @return array<string, array{string}> */
    public static function fixtures(): array
    {
        $out = [];
        foreach (glob(__DIR__ . '/../../fixtures/im/*.json') ?: [] as $f) {
            $out[basename($f, '.json')] = [basename($f, '.json')];
        }

        return $out;
    }

    #[DataProvider('fixtures')]
    public function testTextUsesNavsFontSizes(string $fixture): void
    {
        $sizes = [];
        foreach (self::fontSizes($this->render($fixture)) as $size => $runs) {
            $sizes[(string) self::onScale((float) $size)] = $runs;
        }

        arsort($sizes);
        self::assertSame((string) self::TEXT, (string) array_key_first($sizes), 'most text is body text');
        self::assertArrayHasKey((string) 7.5, $sizes, 'page numbers');
    }

    #[DataProvider('fixtures')]
    public function testTheExampleInntektsmeldingerFitOnOnePage(string $fixture): void
    {
        self::assertSame(1, preg_match_all('~/Type\s*/Page[^s]~', $this->render($fixture)));
    }

    /** The size on NAV's scale; dompdf writes sizes to one decimal (8.25pt is drawn as "8.2 Tf"). */
    private static function onScale(float $size): float
    {
        foreach (self::SCALE as $step) {
            if (abs($size - $step) < 0.06) {
                return $step;
            }
        }
        self::fail("font size {$size}pt is not on NAV's scale");
    }

    private function render(string $fixture): string
    {
        return (new InntektsmeldingPdf(__DIR__ . '/../../../templates'))->render(ImFixtures::doc($fixture), 'Kari Nordmann');
    }

    /**
     * Font size of each text run dompdf drew ("/F1 8.25 Tf"), counted per size.
     *
     * @return array<string, int>
     */
    private static function fontSizes(string $pdf): array
    {
        preg_match_all('/stream\r?\n(.*?)endstream/s', $pdf, $m);
        $sizes = [];
        foreach ($m[1] as $stream) {
            $content = @gzuncompress($stream);
            preg_match_all('~/F\d+\s+([\d.]+)\s+Tf~', $content === false ? $stream : $content, $tf);
            foreach ($tf[1] as $size) {
                $sizes[$size] = ($sizes[$size] ?? 0) + 1;
            }
        }

        return $sizes;
    }
}
