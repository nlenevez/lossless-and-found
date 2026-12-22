<?php use function Laf\Http\e; ?>
<h1 class="ph"><span class="ico gl">★</span> Starred</h1>
<?php if ($folders): ?>
  <h2 class="sh">Albums &amp; folders</h2>
  <div class="grid">
    <?php foreach ($folders as $f): $a = ['url_path' => $f['url_path'], 'sha1' => $f['sha1'], 'name' => $f['name'], 'sub' => (string) ($f['artist'] ?? '')]; require __DIR__ . '/_album_card.php'; endforeach; ?>
  </div>
<?php endif; ?>
<?php if ($songs): ?>
  <h2 class="sh">Songs</h2>
  <?php $rows = $songs; require __DIR__ . '/_track_table.php'; ?>
<?php endif; ?>
<?php if (!$folders && !$songs): ?><p class="hint">Nothing starred yet. Use ☆ on an album or a song.</p><?php endif; ?>
