<?php
use function Laf\Http\e;
$fmt = static fn (int $s) => $s >= 3600 ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60) : sprintf('%d:%02d', intdiv($s, 60), $s % 60);
$total = array_sum(array_column($rows, 'duration_s'));
?>
<div class="albumpage">
<div class="fhead" data-share-kind="lib_album" data-share-id="<?= (int) $album['id'] ?>">
  <?php if ($artist['sha1']): ?><img class="avatar" src="/cover/<?= e($artist['sha1']) ?>/80" alt=""><?php endif; ?>
  <div>
    <div class="crumbs"><span class="gl">♪ </span><a href="/lib/<?= e($lib['slug']) ?>"><?= e($lib['name']) ?></a> <span class="gl">•</span> <a href="/<?= e($artist['url_path']) ?>"><?= e($artist['name']) ?></a></div>
    <h1 class="fname"><?= e($album['name']) ?>
      <?php if ($rows): ?><button class="bigplay" data-act="play-all" aria-label="Play album" title="Play album">▶</button><?php endif; ?></h1>
    <div class="meta"><?= implode('<span class="gl"> • </span>', array_map(static fn ($x) => '<span>' . e($x) . '</span>', array_filter([$album['year'] ?? null, count($rows) . ' songs', $fmt($total), $album['genre'] ?? null]))) ?></div>
    <div class="actions">
      <button data-act="shuffle">Shuffle</button> <span class="gl">│</span> <button data-act="add-all">Add</button>
      <?php if ($canShare): ?> <span class="gl">│</span> <button data-act="share-link">Share link</button><?php endif; ?>
    </div>
  </div>
</div>
<div class="albumwrap">
  <table class="tracks" id="tracks">
    <thead><tr><th class="acts"></th><th class="chk"><input type="checkbox" id="checkall" aria-label="Select all"></th><th class="num">#</th><th>Song</th><th>Artist</th><th class="dur" aria-label="Duration">◷</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $i => $t): ?>
      <tr data-i="<?= $i ?>" data-id="<?= (int) $t['id'] ?>" id="t<?= $i + 1 ?>">
        <td class="acts"><button data-act="star-track"<?= $t['starred_at'] ? ' class="on"' : '' ?> aria-label="Star" title="Star / unstar"><?= $t['starred_at'] ? '★' : '☆' ?></button><button data-act="play" aria-label="Play" title="Play">▶</button><button data-act="add" aria-label="Add to queue" title="Add to end of play queue">✚</button><button data-act="next" aria-label="Play next" title="Play next, after the current song">➜</button></td>
        <td class="chk"><input type="checkbox" aria-label="Select"></td>
        <td class="num"><?= e(($multiDisc && $t['disc_no'] ? $t['disc_no'] . '-' : '') . ($t['track_no'] ?? '')) ?></td>
        <td class="song"><?= e($t['title']) ?></td>
        <td><?= e($t['artist'] ?? '') ?></td>
        <td class="dur"><?= e($fmt((int) $t['duration_s'])) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php if ($album['sha1']): ?><img class="bigcover" src="/cover/<?= e($album['sha1']) ?>/600" alt="Cover"><?php endif; ?>
</div>
<?php require __DIR__ . '/_selection.php'; ?>
<script type="application/json" id="pagetracks"><?= json_encode($player, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?></script>
</div>
<?php if ($others): ?>
  <h2 class="sh">More by <?= e($artist['name']) ?></h2>
  <div class="grid small">
    <?php foreach ($others as $al): $a = ['url_path' => $al['url_path'], 'sha1' => $al['sha1'], 'name' => $al['name'], 'sub' => (string) ($al['year'] ?? '')]; require __DIR__ . '/_album_card.php'; endforeach; ?>
  </div>
<?php endif; ?>
