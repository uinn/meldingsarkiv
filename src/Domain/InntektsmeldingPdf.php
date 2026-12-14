<?php

declare(strict_types=1);

namespace App\Domain;

use App\Domain\Pdf\ImHentView;
use App\Domain\Pdf\OrgNames;
use App\Domain\Pdf\SykepengerKvitteringView;
use App\Source\RawDoc;
use App\Log\Logger;
use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * PDF of an inntektsmelding. NAV's APIs give inntektsmeldinger as JSON only, so the archive copy is laid
 * out like NAV's own page for it, inside a shared frame: sykepenger like NAV's receipt page
 * (SykepengerKvitteringView, templates/pdf/sykepenger.php), fp/svp/k9 like NAV's PDFs (ImHentView,
 * templates/pdf/im-hent.php). Anything else is an error: no generic fallback.
 */
final class InntektsmeldingPdf
{
    public const PAGE_TEXT = 'Side {PAGE_NUM} av {PAGE_COUNT}';
    /** NAV's footer: 10px = 7.5pt. */
    private const PAGE_TEXT_SIZE = 7.5;

    private const FONT_FAMILY = 'Source Sans 3';

    public function __construct(
        private readonly string $templatesDir,
        private readonly ?Logger $logger = null,
        private readonly OrgNames $orgNames = new OrgNames([]),
    ) {}

    /** The full HTML document: logo and Innsendt line on page 1, then the layout's body. */
    public function frame(string $innsendt, string $bodyHtml): string
    {
        $template = $this->templatesDir . '/pdf/frame.php';
        $fontDir  = $this->projectRoot() . '/fonts';
        foreach ([$template, $fontDir . '/SourceSans3-Regular.ttf', $fontDir . '/SourceSans3-Semibold.ttf'] as $required) {
            if (!is_file($required) || !is_readable($required)) {
                throw new \RuntimeException('Missing file: ' . $required);
            }
        }
        $logoPath = $this->templatesDir . '/pdf/nav-logo.svg';
        $svg      = is_file($logoPath) ? file_get_contents($logoPath) : false;
        if ($svg === false) {
            throw new \RuntimeException('Missing file: ' . $logoPath);
        }
        $vars     = [
            'innsendt' => $innsendt,
            'body'     => $bodyHtml,
            'fontDir'  => $fontDir,
            'logoUri'  => 'data:image/svg+xml;base64,' . base64_encode($svg),
            'e'        => static fn (mixed $v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'),
        ];

        ob_start();
        try {
            (static function () use ($template, $vars): void {
                extract($vars, EXTR_SKIP);
                include $template;
            })();
        } catch (\Throwable $t) {
            ob_end_clean();
            throw $t;
        }

        return (string) ob_get_clean();
    }

    /** PDF bytes of a finished HTML document, with "Side n av m" bottom right on every page. */
    public function renderHtml(string $html): string
    {
        $fontCache = $this->fontCacheDir();

        $options = new Options();
        $options->set('chroot', $this->projectRoot());
        $options->set('fontDir', $fontCache);
        $options->set('fontCache', $fontCache);
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4');
        $dompdf->render();

        $canvas = $dompdf->getCanvas();
        $font   = $dompdf->getFontMetrics()->getFont(self::FONT_FAMILY);
        $canvas->page_text($canvas->get_width() - 90, $canvas->get_height() - 30, self::PAGE_TEXT, $font, self::PAGE_TEXT_SIZE, [0, 0, 0]);

        return (string) $dompdf->output();
    }

    /** App-owned font cache: <project root>/var/dompdf-fonts, 0700, never a symlink or another user's directory. */
    private function fontCacheDir(): string
    {
        $dir = $this->projectRoot() . '/var/dompdf-fonts';
        if (!file_exists($dir) && !is_link($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create font cache directory: ' . $dir);
        }
        if (is_link($dir) || !is_dir($dir)) {
            throw new \RuntimeException('Font cache is a symlink or not a directory: ' . $dir);
        }
        if (function_exists('posix_geteuid') && fileowner($dir) !== posix_geteuid()) {
            throw new \RuntimeException('Font cache is not owned by the current user: ' . $dir);
        }

        return $dir;
    }

    private function projectRoot(): string
    {
        return dirname((string) (realpath($this->templatesDir) ?: $this->templatesDir));
    }

    public function render(RawDoc $imDoc, string $nameDisplay): string
    {
        return $this->renderHtml($this->htmlFor($imDoc, $nameDisplay));
    }

    /** NAV's layout for the source inside the shared frame. Warnings go to the logger by path only. */
    public function htmlFor(RawDoc $d, string $name): string
    {
        if ($d->sourceId === 'sykepenger') {
            [$view, $template] = [SykepengerKvitteringView::build($d, $name, $this->orgNames), 'sykepenger.php'];
        } elseif (in_array($d->sourceId, ['foreldrepenger', 'k9'], true) && isset(ImHentView::YTELSE_WORDS[$d->ytelse])) {
            [$view, $template] = [ImHentView::build($d, $name, $this->orgNames), 'im-hent.php'];
        } else {
            throw new \RuntimeException("no PDF layout for {$d->sourceId}/{$d->ytelse}");
        }
        foreach ($view['warnings'] as $w) {
            $this->logger?->warning("{$d->sourceId} inntektsmelding {$d->id}: {$w}");
        }
        $template = $this->templatesDir . '/pdf/' . $template;
        $e        = static fn (mixed $v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');

        ob_start();
        try {
            (static function () use ($template, $view, $e): void {
                include $template;
            })();
        } catch (\Throwable $t) {
            ob_end_clean();
            throw $t;
        }

        return $this->frame($view['innsendt'], (string) ob_get_clean());
    }
}
