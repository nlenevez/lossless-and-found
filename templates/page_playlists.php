<?php use function Laf\Http\e; $fmt = static fn (int $s) => $s >= 3600 ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60) : sprintf('%d:%02d', intdiv($s, 60), $s % 60); ?>
<h1 class="ph"><span class="ico gl">♫</span> Playlists</h1>
<div class="grid wide">
  <?php foreach ($lists as $p): ?>
    <a class="card" href="/playlist/<?= (int) $p['id'] ?>">
      <?php if (count($p['covers']) >= 4): ?>
        <span class="art mosaic"><?php foreach ($p['covers'] as $c): ?><img loading="lazy" src="/cover/<?= e($c) ?>/80" srcset="/cover/<?= e($c) ?>/160 2x" alt=""><?php endforeach; ?></span>
      <?php elseif ($p['covers']): ?>
        <span class="art"><img loading="lazy" src="/cover/<?= e($p['covers'][0]) ?>/300" alt=""></span>
      <?php else: ?>
        <span class="art"><span class="noart">♫</span></span>
      <?php endif; ?>
      <span class="t"><?= e($p['name']) ?><?= $p['visibility'] === 'shared' ? ' <span class="badge">Shared</span>' : '' ?></span>
      <span class="s"><?= (int) $p['track_count'] ?> songs – <?= e($fmt((int) $p['duration_s'])) ?><?= (int) $p['owner_id'] !== (int) $s['user_id'] ? ' · ' . e($p['owner']) : '' ?></span>
    </a>
  <?php endforeach; ?>
</div>
<p><button class="link" data-act="new-playlist">♫ Create new playlist</button></p>
<?php if (!$lists): ?><p class="hint">No playlists yet. Select songs on any album and use “Selected songs… → Add to playlist”, or create one here.</p><?php endif; ?>
