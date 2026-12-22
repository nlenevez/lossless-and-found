<?php use function Laf\Http\e; ?>
<div class="indexhead"><h1 class="ph"><span class="ico gl">↓z</span> <?= e($libName ?? 'Index') ?></h1>
  <?php if (!empty($libSlug)): ?><nav class="tabs" aria-label="View"><a href="/lib/<?= e($libSlug) ?>" class="on" data-sidebar="artists">Artists</a><a href="/lib/<?= e($libSlug) ?>/folders" data-sidebar="folders">Folders</a></nav><?php endif; ?>
  <input class="filter" id="indexfilter" placeholder="Filter" aria-label="Filter artists" autocomplete="off"></div>
<div class="indexwrap">
  <div class="bigindex" id="bigindex">
    <?php foreach ($idx as $l => $items): if ($letter !== null && $l !== $letter) continue; ?>
      <section id="idx-<?= e($l === '#' ? 'num' : $l) ?>"><h2><?= e($l) ?></h2>
        <div class="cols"><?php foreach ($items as $it): ?><a href="/<?= e($it['url_path']) ?>"><?= e($it['name']) ?></a><?php endforeach; ?></div>
      </section>
    <?php endforeach; ?>
  </div>
  <nav class="rail" aria-label="Jump to letter"><a href="#main">↑</a><?php foreach (array_keys($idx) as $l): ?><a href="#idx-<?= e($l === '#' ? 'num' : $l) ?>"><?= e($l) ?></a><?php endforeach; ?></nav>
</div>
