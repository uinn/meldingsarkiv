<?php
/**
 * Body of the sykepenger inntektsmelding PDF: NAV's receipt page "Kvittering - innsendt inntektsmelding"
 * (SP ref §2–3). Two-column blocks are 50/50 tables (.cols, table-layout fixed); the framed box is .box.
 * A fravær block with a long list is stacked full width instead ($f['stacked']): a table row cannot split.
 *
 * @var array<string, mixed> $view  from SykepengerKvitteringView::build()
 * @var callable $e  HTML escaper
 */
$pair = static function (string $fomLabel, string $fom, string $tomLabel, string $tom) use ($e): string {
    return '<table class="cols pair"><tr>'
        . '<td><div class="label">' . $e($fomLabel) . '</div><div>' . $e($fom) . '</div></td>'
        . '<td><div class="label">' . $e($tomLabel) . '</div><div>' . $e($tom) . '</div></td>'
        . '</tr></table>';
};
$field = static fn (string $label, string $value): string => '<div>' . $e($label) . '</div><div>' . $e($value) . '</div>';
$p = $view['person'];
$f = $view['fravaer'];
?>
<?php /*
 Line height: NAV's text is 18px on 24px lines (SP ref §3.1: 1.333). dompdf multiplies line-height by the
 font's ascender-descender height (about 1.46 for Source Sans 3), so 0.914 gives 1.333 here; BodyLong's
 1.556 (28px, .lead) becomes 1.067. Font sizes come from the frame (NAV's PDF scale); the spacing is the
 web page's, scaled by the same 8.25/13.5.
*/ ?>
<style>
body { line-height: 0.914; }
.sp-banner h1 { margin: 0 0 2.4mm 0; }
.sp-receipt { margin: 3.7mm 0 2.4mm 0; }
.sp-row2 td { padding-top: 2.4mm; }
.pair { margin-top: 1.2mm; }
.lead { margin: 0 0 1.2mm 0; line-height: 1.067; }
.sm-head { margin-top: 3.7mm; }
.agp-block { margin-top: 2.4mm; }
.box.stacked { margin-top: 3.7mm; }
.q { margin-top: 1.2mm; }
table.list { width: 100%; border-collapse: collapse; margin-top: 2.4mm; }
table.list th, table.list td { text-align: left; vertical-align: top; padding: 0 1.2mm 0 0; }
table.list th, table.endringer th { font-weight: 600; }
table.endringer { margin-top: 1.2mm; }
table.endringer th { padding-right: 2rem; }
</style>
<div class="sp-banner"><h1>Inntektsmelding sykepenger</h1></div>
<div class="banner-bar"></div>
<h2 class="sp-receipt">Kvittering - innsendt inntektsmelding</h2>

<div class="keep">
<table class="cols">
<tr>
<td>
<h3>Den ansatte</h3>
<table class="cols"><tr><td><?= $field('Navn', $p['navn']) ?></td><td><?= $field('Fødselsnummer', $p['fnr']) ?></td></tr></table>
</td>
<td>
<h3>Arbeidsgiveren</h3>
<table class="cols">
<tr><td><?= $field('Virksomhetsnavn', $p['virksomhetsnavn']) ?></td><td><?= $field('Orgnr. for underenhet', $p['orgnr']) ?></td></tr>
<tr class="sp-row2"><td><?= $field('Innsender', $p['innsender']) ?></td><td><?= $field('Telefon innsender', $p['tlf']) ?></td></tr>
</table>
</td>
</tr>
</table>
</div>
<?php if ($view['ruleAfterPerson']): ?>
<div class="rule"></div>
<?php endif; ?>

<?php if ($f !== null): ?>
<?php $box = static function () use ($f, $e, $pair): void { ?>
<?php if ($f['bfd'] !== null): ?>
<h2>Bestemmende fraværsdag</h2>
<p class="lead">Bestemmende fraværsdag angir den dato som sykelønn skal beregnes utfra.</p>
<div class="label">Dato</div>
<div><?= $e($f['bfd']) ?></div>
<?php endif; ?>
<?php if ($f['agp'] !== null): ?>
<div class="<?= $f['bfd'] !== null ? 'agp-block' : '' ?>">
<h2>Arbeidsgiverperiode</h2>
<?php if ($f['agpText'] !== null): ?><p class="lead"><?= $e($f['agpText']) ?></p>
<?php endif; ?>
<?php foreach ($f['agp'] as $per): ?><?= $pair('Fra', $per['fom'], 'Til', $per['tom']) ?>
<?php endforeach; ?>
</div>
<?php endif; ?>
<?php }; ?>
<?php $sykmelding = static function () use ($f, $e, $pair): void { ?>
<?php if ($f['sykmelding'] !== []): ?>
<h2>Fraværsperiode</h2>
<h3 class="sm-head">Sykmelding</h3>
<?php foreach ($f['sykmelding'] as $per): ?><?= $pair('Fra', $per['fom'], 'Til', $per['tom']) ?>
<?php endforeach; ?>
<?php endif; ?>
<?php }; ?>
<?php if ($f['columns'] && $f['stacked']): ?>
<?php /* A long list: full width, so it can run across pages (one table row cannot). */ ?>
<?php $sykmelding(); ?>
<div class="box<?= $f['sykmelding'] !== [] ? ' stacked' : '' ?><?= $f['keepBox'] ? ' keep' : '' ?>">
<?php $box(); ?>
</div>
<?php elseif ($f['columns']): ?>
<div class="keep">
<table class="cols">
<tr>
<td>
<?php $sykmelding(); ?>
</td>
<td>
<div class="box">
<?php $box(); ?>
</div>
</td>
</tr>
</table>
</div>
<?php else: ?>
<div class="keep">
<?php $box(); ?>
</div>
<?php endif; ?>
<?php endif; ?>

<?php if ($view['inntekt'] !== null): $i = $view['inntekt']; ?>
<div class="keep">
<div class="rule"></div>
<h2>Beregnet månedslønn</h2>
<div class="label">Registrert inntekt</div>
<div><?= $e($i['beloep']) ?></div>
<?php foreach ($i['aarsaker'] as $a): ?>
<div class="label q">Endret med årsak</div>
<div><?= $e($a['label']) ?></div>
<?php foreach ($a['details'] as $d): ?>
<?php if ($d['kind'] === 'line'): ?><div><?= $e($d['text']) ?></div>
<?php elseif ($d['kind'] === 'field'): ?><div class="label"><?= $e($d['label']) ?></div><div><?= $e($d['value']) ?></div>
<?php else: ?><?= $pair($d['fomLabel'], $d['fom'], $d['tomLabel'], $d['tom']) ?>
<?php endif; ?>
<?php endforeach; ?>
<?php endforeach; ?>
</div>
<?php endif; ?>

<?php if ($view['arbeidsforhold'] !== []): ?>
<div class="keep">
<table class="list">
<tr><th>Syk</th><th>Yrkestittel</th><th>Månedslønn</th><th>Stillingsprosent</th></tr>
<?php foreach ($view['arbeidsforhold'] as $row): ?>
<tr><td><?= $e($row['syk']) ?></td><td><?= $e($row['tittel']) ?></td><td><?= $e($row['loenn']) ?></td><td><?= $e($row['prosent']) ?></td></tr>
<?php endforeach; ?>
</table>
</div>
<?php endif; ?>

<?php if ($view['refusjon'] !== null): $r = $view['refusjon']; ?>
<div class="keep">
<div class="rule"></div>
<h2>Refusjon</h2>
<div class="label q">Betaler arbeidsgiver ut full lønn til arbeidstaker i arbeidsgiverperioden?</div>
<div><?= $e($r['fullLonn']) ?></div>
<?php if ($r['utbetalt'] !== null): ?>
<div class="label q">Utbetalt under arbeidsgiverperiode</div>
<div><?= $e($r['utbetalt']) ?></div>
<div class="label q">Begrunnelse for ingen eller redusert utbetaling</div>
<div><?= $e($r['begrunnelse']) ?></div>
<?php endif; ?>
<div class="label q">Betaler arbeidsgiver lønn og krever refusjon under sykefraværet?</div>
<div><?= $e($r['krever']) ?></div>
<?php if ($r['beloep'] !== null): ?>
<div class="label q">Refusjonsbeløp per måned (Nav vil refundere opp til 6G av årslønn)</div>
<div><?= $e($r['beloep']) ?></div>
<?php endif; ?>
<?php if ($r['endringer'] !== []): ?>
<table class="endringer">
<tr><th>Dato for endring</th><th>Endret refusjonsbeløp</th></tr>
<?php foreach ($r['endringer'] as $row): ?>
<tr><td><?= $e($row['dato']) ?></td><td><?= $e($row['beloep']) ?></td></tr>
<?php endforeach; ?>
</table>
<?php endif; ?>
</div>
<?php endif; ?>

<?php if ($view['naturalytelser'] !== null): $n = $view['naturalytelser']; ?>
<div class="keep">
<div class="rule"></div>
<h2><?= $e($n['heading']) ?></h2>
<?php if ($n['rows'] === []): ?>
<div>Ingen naturalytelser har falt bort</div>
<?php else: ?>
<table class="list">
<tr><th>Type ytelse</th><th>Bortfallsdato</th><th>Verdi</th></tr>
<?php foreach ($n['rows'] as $row): ?>
<tr><td><?= $e($row['type']) ?></td><td><?= $e($row['dato']) ?></td><td><?= $e($row['verdi']) ?></td></tr>
<?php endforeach; ?>
</table>
<?php endif; ?>
</div>
<?php endif; ?>
