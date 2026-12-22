<?php use function Laf\Http\e; ?>
<datalist id="folders"><?php foreach ($suggestions as $f): ?><option value="<?= e($f) ?>"></option><?php endforeach; ?></datalist>
