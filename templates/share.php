<?php use function Laf\Http\e; $s = null; $fmt = static fn (int $x) => $x >= 3600 ? sprintf('%d:%02d:%02d', intdiv($x, 3600), intdiv($x % 3600, 60), $x % 60) : sprintf('%d:%02d', intdiv($x, 60), $x % 60);
$heading = $title; $title .= ' · Lossless and Found'; $extraHead = '<meta name="robots" content="noindex, nofollow">' . "\n"
    . '<link rel="stylesheet" href="' . e(\Laf\Http\asset('/assets/css/share.css')) . '">' . "\n"
    . '<script type="module" src="' . e(\Laf\Http\asset('/assets/js/share.js')) . '"></script>';
require __DIR__ . '/_head.php'; ?>
<body class="sharepage">
<header class="topbar"><span class="brand"><span class="logo" aria-hidden="true"></span>Lossless &amp; Found</span></header>
<main class="share">
  <?php if (!$tracks): ?>
    <h1><?= e($heading) ?></h1>
    <p class="hint">Ask whoever sent it for a new link.</p>
  <?php else: $total = array_sum(array_column($tracks, 'duration')); ?>
  <div class="sharehead">
    <?php if ($cover): ?><img class="sharecover" src="<?= e($cover) ?>" alt=""><?php endif; ?>
    <div>
      <h1><?= e($heading) ?></h1>
      <p class="meta"><?= count($tracks) ?> song<?= count($tracks) === 1 ? '' : 's' ?> • <?= e($fmt($total)) ?></p>
      <button class="bigplay" id="splay" aria-label="Play" title="Play">▶</button>
    </div>
  </div>
  <ol class="sharelist" id="slist">
    <?php foreach ($tracks as $i => $t): ?>
      <li data-i="<?= $i ?>"><button class="link"><span class="st"><?= e($t['title']) ?></span><?php if ($t['artist'] !== ''): ?> <span class="hint">— <?= e($t['artist']) ?></span><?php endif; ?></button><span class="dur"><?= e($fmt($t['duration'])) ?></span></li>
    <?php endforeach; ?>
  </ol>
  <footer class="shareplayer">
    <div class="np"><span id="snow"></span></div>
    <audio id="saudio" controls preload="none"></audio>
  </footer>
  <script type="application/json" id="sharetracks"><?= json_encode($tracks, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?></script>
  <?php endif; ?>
</main>
</body>
</html>
