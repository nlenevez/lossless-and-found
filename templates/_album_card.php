<?php use function Laf\Http\e; /** @var array $a */ [$cName, $cYear, $cFormat] = \Laf\Http\folder_name((string) ($a['name'] ?? $a['folder_name'] ?? '')); ?>
<a class="card" href="/<?= e($a['url_path']) ?>">
  <span class="art"><?php if (!empty($a['sha1'])): ?><img loading="lazy" src="/cover/<?= e($a['sha1']) ?>/160" srcset="/cover/<?= e($a['sha1']) ?>/300 2x" alt=""><?php else: ?><span class="noart">♪</span><?php endif; ?></span>
  <span class="t"><?= e($cName) ?><?php if ($cYear !== null): ?><span class="classic"> (<?= e($cYear) ?>) [<?= e($cFormat) ?>]</span><?php endif; ?></span>
  <span class="s"><?= e($a['sub'] ?? ($a['artist'] ?? '')) ?><?php if ($cFormat !== null): ?><span class="newlook"> <?= e($cFormat) ?></span><?php endif; ?></span>
  <?php if (!empty($a['extra'])): ?><span class="s"><?= e($a['extra']) ?></span><?php endif; ?>
</a>
