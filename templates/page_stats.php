<?php
use function Laf\Http\e;
use Laf\Web\Stats;
$max = $series ? max(max($series), 1) : 1;
$hours = (int) round(((int) $totals['secs']) / 3600);
$base = '/stats' . ($everyone ? '/everyone' : '');
$isAdmin = ($s['role'] ?? '') === 'admin';
$label4 = static fn (string $b) => strlen($b) === 10 ? date('j M', strtotime($b)) : date('M Y', strtotime($b . '-01'));
?>
<h1 class="ph"><span class="ico gl">▤</span> Stats</h1>
<nav class="tabs" aria-label="Period">
  <?php foreach (Stats::PERIODS as $slug => [$l]): ?><a href="<?= e("$base/$slug") ?>"<?= $slug === $period ? ' class="on"' : '' ?>><?= e($l) ?></a><?php endforeach; ?>
  <?php if ($isAdmin): ?><a href="<?= e(($everyone ? '/stats' : '/stats/everyone') . "/$period") ?>"><?= $everyone ? 'Just me' : 'Everyone' ?></a><?php endif; ?>
</nav>

<div class="tiles">
  <div class="tile"><span class="v"><?= number_format((int) $totals['plays']) ?></span><span class="k">plays</span></div>
  <div class="tile"><span class="v"><?= number_format($hours) ?></span><span class="k">hours listened</span></div>
  <div class="tile"><span class="v"><?= number_format((int) $totals['albums']) ?></span><span class="k">albums</span></div>
  <div class="tile"><span class="v"><?= number_format((int) $totals['artists']) ?></span><span class="k">artists</span></div>
</div>

<?php if ($series): ?>
<figure class="chart" aria-label="Plays per <?= e($bucket) ?>, <?= e($label) ?>">
  <figcaption>Plays per <?= e($bucket) ?> · <?= e($label) ?><?= $everyone ? ' · everyone' : '' ?></figcaption>
  <div class="plot">
    <div class="ymax"><?= number_format($max) ?></div>
    <div class="bars" data-n="<?= count($series) ?>">
      <?php foreach ($series as $b => $n): ?>
        <div class="bar" tabindex="0" data-tip="<?= e($label4($b) . ': ' . number_format($n) . ' play' . ($n === 1 ? '' : 's')) ?>">
          <span data-h="<?= $n ? max(2, round($n / $max * 100, 1)) : 0 ?>"></span>
        </div>
      <?php endforeach; ?>
    </div>
    <div class="xaxis"><span><?= e($label4((string) array_key_first($series))) ?></span><span><?= e($label4((string) array_key_last($series))) ?></span></div>
  </div>
</figure>
<?php endif; ?>

<?php if (!(int) $totals['plays']): ?>
  <p class="hint">No plays in this period yet. Plays count after half a track or 4 minutes, from the browser or any Subsonic app.</p>
<?php else: ?>
<div class="statcols">
  <section><h2 class="sh">Top artists</h2>
    <table class="toplist"><tbody><?php foreach ($topArtists as $i => $r): ?><tr><td class="num"><?= $i + 1 ?></td><td><?= e($r['name']) ?></td><td class="n"><?= number_format((int) $r['n']) ?></td></tr><?php endforeach; ?></tbody></table></section>
  <section><h2 class="sh">Top tracks</h2>
    <table class="toplist"><tbody><?php foreach ($topTracks as $i => $r): ?><tr><td class="num"><?= $i + 1 ?></td><td><a href="/<?= e($r['url_path']) ?>"><?= e($r['title']) ?></a><br><span class="hint"><?= e($r['artist'] ?? '') ?></span></td><td class="n"><?= number_format((int) $r['n']) ?></td></tr><?php endforeach; ?></tbody></table></section>
</div>
<h2 class="sh">Top albums</h2>
<div class="grid">
  <?php foreach ($topAlbums as $r): $a = ['url_path' => $r['url_path'], 'sha1' => $r['sha1'], 'name' => $r['name'], 'sub' => (string) ($r['artist'] ?? ''), 'extra' => number_format((int) $r['n']) . ((int) $r['n'] === 1 ? ' play' : ' plays')]; require __DIR__ . '/_album_card.php'; endforeach; ?>
</div>
<?php endif; ?>
