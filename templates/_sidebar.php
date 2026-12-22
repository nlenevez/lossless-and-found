<?php
use function Laf\Http\e;
/** Left column below the menu: library switcher, artists/folders toggle, index. Redrawn
 *  in place (GET /sidebar) when the library or view changes, so playback never stops. */
?>
  <?php if (count($libraries) > 1): ?>
  <form class="libswitch" method="post" aria-label="Library">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <?php foreach ($libraries as $l): $on = $library && $library['id'] === $l['id']; ?><button formaction="/library/<?= (int) $l['id'] ?>"<?= $on ? ' class="on" aria-pressed="true"' : ' aria-pressed="false"' ?>><?= e($l['name']) ?></button><?php endforeach; ?>
  </form>
  <?php endif; ?>
  <?php if ($library && $library['kind'] === 'extra' && $hasFolders): ?><nav class="menu"><?php if ($sidebarFolders): ?><a href="/lib/<?= e($library['slug']) ?>" data-sidebar="artists" class="mi mi-artists"><span class="gl">♪</span> Browse artists</a><?php else: ?><a href="/lib/<?= e($library['slug']) ?>/folders" data-sidebar="folders" class="mi mi-folders"><span class="gl">📁</span> Browse folders</a><?php endif; ?></nav><?php endif; ?>
  <?php if ($index): ?>
  <div class="sideindex" id="sideindex">
    <?php foreach ($index as $letter => $items): ?>
      <div class="lethead" id="side-<?= e($letter === '#' ? 'num' : ($letter === '📁' ? 'files' : $letter)) ?>"><?= e($letter) ?><a href="#left" class="up" aria-label="Top">↑</a></div>
      <?php foreach ($items as $it): ?><a href="/<?= e($it['url_path']) ?>"><?= e($it['name']) ?></a><?php endforeach; ?>
    <?php endforeach; ?>
  </div>
  <nav class="letters" aria-label="Jump to letter">
    <?php foreach (array_keys($index) as $letter): ?><a href="#side-<?= e($letter === '#' ? 'num' : ($letter === '📁' ? 'files' : $letter)) ?>"><?= e($letter) ?></a><?php endforeach; ?>
  </nav>
  <?php endif; ?>
