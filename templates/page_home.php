<?php use function Laf\Http\e; use Laf\Web\Pages; ?>
<h1 class="ph"><span class="ico gl">⌂</span> <span class="classic">Welcome to Lossless and Found!</span><span class="newlook">Albums</span></h1>
<nav class="tabs" aria-label="Album lists">
  <?php foreach (Pages::HOME_TABS as $slug => $label): ?><a href="/home/<?= e($slug) ?>"<?= $slug === $type ? ' class="on"' : '' ?>><?= e($label) ?></a><?php endforeach; ?>
  <?php if (!empty($browseUrl)): ?><a href="<?= e($browseUrl) ?>">Browse</a><?php endif; ?>
</nav>
<p class="pager">
  <?php if ($page > 1): ?><a href="/home/<?= e($type) ?>/<?= $page - 1 ?>">← Albums <?= ($page - 2) * Pages::PER_PAGE + 1 ?>–<?= ($page - 1) * Pages::PER_PAGE ?></a><?php endif; ?>
  <span>Albums <?= ($page - 1) * Pages::PER_PAGE + 1 ?>–<?= ($page - 1) * Pages::PER_PAGE + count($albums) ?></span>
  <?php if ($more): ?><a href="/home/<?= e($type) ?>/<?= $page + 1 ?>">→</a><?php endif; ?>
  <?php if ($type === 'random'): ?><a href="/home/random">⤨ Shuffle again</a><?php endif; ?>
</p>
<div class="grid">
  <?php foreach ($albums as $a):
        if ($type === 'recently-added') { $a['extra'] = 'Added ' . date('j/n/y', strtotime($a['created_at'] . ' UTC')); }
        require __DIR__ . '/_album_card.php';
  endforeach; ?>
  <?php if (!$albums): ?><p class="hint">Nothing here yet.</p><?php endif; ?>
</div>
