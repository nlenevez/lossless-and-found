<?php use function Laf\Http\e; ?>
<div class="crumbs"><span class="gl">📁 </span><a href="/lib/<?= e($lib['slug']) ?>"><?= e($lib['name']) ?></a></div>
<h1 class="ph"><?= e($lib['name']) ?> folders</h1>
<div class="grid">
  <?php foreach ($roots as $r): $a = ['url_path' => $r['url_path'], 'sha1' => $r['sha1'], 'name' => basename((string) $r['path']), 'sub' => '']; require __DIR__ . '/_album_card.php'; endforeach; ?>
</div>
