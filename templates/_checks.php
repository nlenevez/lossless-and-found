<?php use function Laf\Http\e; ?>
<ul class="checks">
    <?php foreach ($checks as $c): ?><li class="<?= $c['ok'] ? 'ok' : 'bad' ?>"><strong><?= e($c['what']) ?></strong> <span class="state"><?= $c['ok'] ? 'OK' : 'Needs attention' ?></span><br><span><?= e($c['detail']) ?></span></li>
    <?php endforeach; ?>
  </ul>
