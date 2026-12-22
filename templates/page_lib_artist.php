<?php use function Laf\Http\e; ?>
<div class="fhead">
  <?php if ($artist['sha1']): ?><img class="avatar" src="/cover/<?= e($artist['sha1']) ?>/80" alt=""><?php endif; ?>
  <div>
    <div class="crumbs"><span class="gl">♪ </span><a href="/lib/<?= e($lib['slug']) ?>"><?= e($lib['name']) ?></a></div>
    <h1 class="fname"><?= e($artist['name']) ?></h1>
    <div class="meta"><span><?= (int) $artist['album_count'] ?> album<?= (int) $artist['album_count'] === 1 ? '' : 's' ?></span><span class="gl"> • </span><span><?= (int) $artist['track_count'] ?> songs</span></div>
  </div>
</div>
<div class="grid">
  <?php foreach ($albums as $al): $a = ['url_path' => $al['url_path'], 'sha1' => $al['sha1'], 'name' => $al['name'], 'sub' => trim(($al['year'] ?? '') . ' · ' . $al['song_count'] . ' songs', ' ·')]; require __DIR__ . '/_album_card.php'; endforeach; ?>
</div>
