<?php
use function Laf\Http\e;
$fmt = static fn (int $s) => $s >= 3600 ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60) : sprintf('%d:%02d', intdiv($s, 60), $s % 60);
$total = array_sum(array_column($tracks, 'duration_s'));
$isAlbum = (bool) $tracks;
[$fnName, $fnYear, $fnFormat] = \Laf\Http\folder_name((string) ($f['parent_id'] === null ? $rootName : $f['name']));
?>
<div class="albumpage">
<div class="fhead" data-folder="<?= (int) $f['id'] ?>" data-share-kind="folder" data-share-id="<?= (int) $f['id'] ?>">
  <?php if ($artistSha): ?><img class="avatar" src="/cover/<?= e($artistSha) ?>/80" alt=""><?php endif; ?>
  <div>
    <div class="crumbs"><span class="gl">📁 </span><?php foreach ($crumbHead as $k => [$label, $href]): ?><?= $k ? ' <span class="gl">•</span> ' : '' ?><a href="<?= e($href) ?>"><?= e($label) ?></a><?php endforeach; ?>
      <?php foreach ($crumbs as $c): if ($c['parent_id'] === null) { if ($extraLib && count($extraLib['mf_ids']) > 1) { ?> <span class="gl">•</span> <a href="/<?= e($c['url_path']) ?>"><?= e($rootName) ?></a><?php } } else { ?> <span class="gl">•</span> <a href="/<?= e($c['url_path']) ?>"><?= e($c['name']) ?></a><?php } endforeach; ?></div>
    <h1 class="fname"><span><?= e($fnName) ?><?php if ($fnYear !== null): ?><span class="classic"> (<?= e($fnYear) ?>) [<?= e($fnFormat) ?>]</span><?php endif; ?></span>
      <?php if ($isAlbum): ?><button class="bigplay" data-act="play-all" aria-label="Play album" title="Play album">▶</button><?php endif; ?></h1>
    <?php if ($isAlbum): ?>
      <div class="meta"><?= implode('<span class="gl"> • </span>', array_map(static fn ($x) => '<span>' . e($x) . '</span>', array_filter([$album['year'] ?? null, ($paged = ($pageTotal ?? 0) > count($tracks)) ? number_format($pageTotal) . ' songs' : count($tracks) . ' songs', $paged ? null : $fmt($total), $album['genre'] ?? null]))) ?><?php if ($fnFormat !== null): ?><span class="fmt newlook"><?= e($fnFormat) ?></span><?php endif; ?></div>
    <?php endif; ?>
    <div class="actions">
      <button data-act="star"<?= $folderStarred ? ' class="on"' : '' ?> aria-label="Star" title="Star / unstar"><?= $folderStarred ? '★' : '☆' ?></button> <span class="gl">│</span>
      <button data-act="shuffle">Shuffle</button> <span class="gl">│</span>
      <button data-act="<?= $isAlbum ? 'add-all' : 'play-all' ?>"><?= $isAlbum ? 'Add' : 'Play all' ?></button>
      <?php if ($isAlbum && $canShare): ?> <span class="gl">│</span> <button data-act="share-link">Share link</button><?php endif; ?>
      <?php if ($isAlbum && $plays && $plays['plays']): ?><span class="played">Played <?= (int) $plays['plays'] ?> times. Last played <?= e(date('F j, Y', strtotime($plays['last'] . ' UTC'))) ?>.</span><?php endif; ?>
    </div>
  </div>
</div>

<?php if ($children): ?>
  <div class="grid">
    <?php foreach ($children as $c): $a = ['url_path' => $c['url_path'], 'sha1' => $c['sha1'], 'name' => $c['name'], 'sub' => (string) ($c['year'] ?? '')]; require __DIR__ . '/_album_card.php'; endforeach; ?>
  </div>
<?php endif; ?>

<?php if ($isAlbum): ?>
  <?php if (!empty($folderSort) && count($tracks) > 1): ?>
    <nav class="tabs sortby" aria-label="Sort songs">Sort:
      <?php foreach (\Laf\Web\Library::FOLDER_SORTS as $k => $label): ?><button class="link<?= $k === $folderSort ? ' on' : '' ?>" data-act="folder-sort" data-sort="<?= e($k) ?>"<?= $k === $folderSort ? ' aria-pressed="true"' : '' ?>><?= e($label) ?></button><?php endforeach; ?>
    </nav>
  <?php endif; ?>
  <?php $pageTotal ??= 0; if ($pageTotal > ($perPage ?? 0)): $first = ($pageNo - 1) * $perPage; ?>
    <p class="pager">
      <?php if ($pageNo > 1): ?><a href="/<?= e($f['url_path']) ?><?= $pageNo > 2 ? '/~' . ($pageNo - 1) : '' ?>">← Previous</a><?php endif; ?>
      <span>Songs <?= number_format($first + 1) ?>–<?= number_format($first + count($tracks)) ?> of <?= number_format($pageTotal) ?></span>
      <?php if ($first + count($tracks) < $pageTotal): ?><a href="/<?= e($f['url_path']) ?>/~<?= $pageNo + 1 ?>">Next →</a><?php endif; ?>
    </p>
  <?php endif; ?>
  <div class="albumwrap">
    <table class="tracks" id="tracks">
      <thead><tr><th class="acts"></th><th class="chk"><input type="checkbox" id="checkall" aria-label="Select all"></th><?php if (!empty($folderSort)): ?><th class="num">#</th><?php foreach (['title' => 'Song', 'artist' => 'Artist', 'file' => 'File'] as $k => $label): ?><th<?= $k === 'file' ? ' class="file"' : '' ?>><button class="link thsort<?= $k === $folderSort ? ' on' : '' ?>" data-act="folder-sort" data-sort="<?= $k ?>" title="Sort by <?= e(\Laf\Web\Library::FOLDER_SORTS[$k]) ?>"><?= e($label) ?><?= $k === $folderSort ? ' ▾' : '' ?></button></th><?php endforeach; else: ?><th class="num">#</th><th>Song</th><th>Artist</th><?php endif; ?><th class="dur" aria-label="Duration">◷</th></tr></thead>
      <tbody>
      <?php foreach ($tracks as $i => $t): ?>
        <tr data-i="<?= $i ?>" data-id="<?= (int) $t['id'] ?>" id="t<?= $i + 1 ?>">
          <td class="acts"><button data-act="star-track"<?= $t['starred_at'] ? ' class="on"' : '' ?> aria-label="Star" title="Star / unstar"><?= $t['starred_at'] ? '★' : '☆' ?></button><button data-act="play" aria-label="Play" title="Play">▶</button><button data-act="add" aria-label="Add to queue" title="Add to end of play queue">✚</button><button data-act="next" aria-label="Play next" title="Play next, after the current song">➜</button></td>
          <td class="chk"><input type="checkbox" aria-label="Select"></td>
          <td class="num"><?= e(preg_match('/^([A-Z]\d{1,2})\b/', $t['filename'], $m) ? $m[1] : ($t['track_no'] ?? '')) ?></td>
          <td class="song"><?= e($t['title']) ?></td>
          <td><?= e($t['artist'] ?? '') ?></td>
          <?php if (!empty($folderSort)): ?><td class="file"><?= e($t['filename']) ?></td><?php endif; ?>
          <td class="dur"><?= e($fmt((int) $t['duration_s'])) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php if ($sha): ?><img class="bigcover" src="/cover/<?= e($sha) ?>/600" alt="Cover"><?php endif; ?>
  </div>
  <?php require __DIR__ . '/_selection.php'; ?>
  <script type="application/json" id="pagetracks"><?= json_encode($player, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?></script>
</div>
  <?php if ($siblings): ?>
    <div class="grid small">
      <?php foreach ($siblings as $c): $a = ['url_path' => $c['url_path'], 'sha1' => $c['sha1'], 'name' => $c['name'], 'sub' => (string) ($c['year'] ?? '')]; require __DIR__ . '/_album_card.php'; endforeach; ?>
    </div>
  <?php endif; ?>
<?php else: ?>
</div>
<?php if (!$children): ?>
  <p class="hint">This folder is empty.</p>
<?php endif; endif; ?>
