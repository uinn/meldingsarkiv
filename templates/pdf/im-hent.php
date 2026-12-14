<?php
/**
 * Body of the fp/svp/k9 inntektsmelding layouts: h1, then sections of label/text/bullets.
 *
 * @var array{title: string, sections: list<array{heading: ?string, blocks: list<array{label: ?string, text: ?string, bullets: list<string>}>}>} $view
 * @var callable $e  HTML escaper
 */
?>
<h1><?= $e($view['title']) ?></h1>
<?php foreach ($view['sections'] as $i => $section): ?>
<?php if ($i > 0): ?><div class="rule"></div>
<?php endif; ?>
<?php if ($section['heading'] !== null): ?><h2><?= $e($section['heading']) ?></h2>
<?php endif; ?>
<?php foreach ($section['blocks'] as $b): ?>
<div class="keep">
<?php if ($b['label'] !== null || $b['text'] !== null): ?>
<p><?php if ($b['label'] !== null): ?><span class="label"><?= $e($b['label']) ?></span><?php if ($b['text'] !== null): ?><br><?php endif; ?><?php endif; ?><?= $b['text'] !== null ? $e($b['text']) : '' ?></p>
<?php endif; ?>
<?php $first = array_slice($b['bullets'], 0, 1); $rest = array_slice($b['bullets'], 1); ?>
<?php if ($first !== []): ?>
<ul class="bullets<?= $rest !== [] ? ' joined' : '' ?>"><li><?= $e($first[0]) ?></li></ul>
<?php endif; ?>
</div>
<?php if ($rest !== []): ?>
<ul class="bullets">
<?php foreach ($rest as $bullet): ?><li><?= $e($bullet) ?></li>
<?php endforeach; ?></ul>
<?php endif; ?>
<?php endforeach; ?>
<?php endforeach; ?>
