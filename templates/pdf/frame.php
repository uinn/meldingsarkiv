<?php
/**
 * The frame every inntektsmelding PDF is wrapped in.
 *
 * @var string $innsendt  already formatted, e.g. "5. november 2026 14:16:20", or ''
 * @var string $body      finished HTML for the layout
 * @var string $fontDir   absolute path to the fonts directory
 * @var string $logoUri   data: URI of the NAV logo
 * @var callable $e       HTML escaper
 *
 * Font sizes are those of NAV's own inntektsmelding PDF (fp/k9 style.css; HR asked for them):
 * text 11px = 8.25pt on 16px = 12pt lines, section headings 13px = 9.75pt, title 16px = 12pt.
 * dompdf multiplies line-height by the font's ascender-descender height (about 1.46 for Source
 * Sans 3), so line-height 1 gives NAV's 12pt lines and 0.85 its heading lines. The sykepenger layout
 * keeps its web page's tighter line ratio (about 11pt lines; see sykepenger.php).
 */
?>
<!DOCTYPE html>
<html lang="nb">
<head>
<meta charset="utf-8">
<style>
@font-face { font-family: 'Source Sans 3'; font-weight: 400; font-style: normal; src: url('<?= $e($fontDir) ?>/SourceSans3-Regular.ttf') format('truetype'); }
@font-face { font-family: 'Source Sans 3'; font-weight: 600; font-style: normal; src: url('<?= $e($fontDir) ?>/SourceSans3-Semibold.ttf') format('truetype'); }
@page { margin: 15mm 15mm 18mm 15mm; }
body { font-family: 'Source Sans 3', sans-serif; font-size: 8.25pt; line-height: 1; color: #202733; margin: 0; }
h1, h2, h3 { font-size: 9.75pt; line-height: 0.85; font-weight: 600; margin: 0 0 2.5mm 0; page-break-after: avoid; }
h1 { font-size: 12pt; margin-bottom: 4mm; }
.keep { page-break-inside: avoid; }
ul.bullets.joined { margin-bottom: 0; }
p { margin: 0 0 3mm 0; }
.label { font-weight: 600; }
.rule { border-top: 1px solid #808080; margin-top: 5mm; margin-bottom: 5mm; }
.box { border: 1px solid #000; border-radius: 5px; padding: 10px; }
.banner-bar { border-top: 3px solid #bad5fb; }
.cols { width: 100%; table-layout: fixed; border-collapse: collapse; }
.cols td { vertical-align: top; padding: 0 2mm 0 0; }
ul.bullets { margin: 0 0 3mm 0; padding-left: 4mm; }
.frame-head { width: 100%; border-collapse: collapse; margin-bottom: 5mm; }
.frame-head td { vertical-align: top; padding: 0; }
.innsendt { text-align: right; }
</style>
</head>
<body>
<table class="frame-head"><tr>
<td><img src="<?= $e($logoUri) ?>" width="64" height="20" alt="NAV"></td>
<td class="innsendt"><?= $innsendt === '' ? '' : 'Innsendt: ' . $e($innsendt) ?></td>
</tr></table>
<?= $body ?>
</body>
</html>
