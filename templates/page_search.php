<?php use function Laf\Http\e; ?>
<h1 class="ph"><span class="ico gl">⌕</span> Search results<?= $q !== '' ? ' for “' . e($q) . '”' : '' ?></h1>
<?php if ($folders): ?>
  <h2 class="sh">Artists &amp; folders</h2>
  <div class="grid round">
    <?php foreach ($folders as $f): $a = ['url_path' => $f['url_path'], 'sha1' => $f['sha1'], 'name' => $f['name'], 'sub' => '']; require __DIR__ . '/_album_card.php'; endforeach; ?>
  </div>
<?php endif; ?>
<?php if ($albums): ?>
  <h2 class="sh">Albums</h2>
  <div class="grid">
    <?php foreach ($albums as $a) { require __DIR__ . '/_album_card.php'; } ?>
  </div>
<?php endif; ?>
<?php if ($songs): ?>
  <h2 class="sh">Songs</h2>
  <?php $rows = $songs; require __DIR__ . '/_track_table.php'; ?>
<?php endif; ?>
<?php if (!$folders && !$albums && !$songs): ?><p class="hint"><?= $q === '' ? 'Type in the search box above.' : 'Nothing found.' ?></p><?php endif; ?>
