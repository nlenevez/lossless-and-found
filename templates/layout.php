<?php
use function Laf\Http\e;
use Laf\Auth\Session;
$csrf = Session::csrf();
$isAdmin = ($s['role'] ?? '') === 'admin';
?><!doctype html>
<html lang="en" data-look="<?= e(\Laf\Web\Page::look($s ?? null)) ?>" data-theme="<?= e(\Laf\Web\Page::theme($s)) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="csrf" content="<?= e($csrf) ?>">
<title><?= e($title) ?></title>
<link rel="icon" href="<?= e(\Laf\Http\asset('/assets/icons/favicon.svg')) ?>" type="image/svg+xml">
<link rel="icon" href="<?= e(\Laf\Http\asset('/assets/icons/favicon-32.png')) ?>" sizes="32x32" type="image/png">
<link rel="apple-touch-icon" href="<?= e(\Laf\Http\asset('/assets/icons/apple-touch-icon.png')) ?>">
<meta name="apple-mobile-web-app-title" content="L&amp;F">
<meta name="theme-color" content="#000000" media="(prefers-color-scheme: dark)"><meta name="theme-color" content="#f2f2f2" media="(prefers-color-scheme: light)">
<link rel="stylesheet" href="<?= e(\Laf\Http\asset('/assets/css/app.css')) ?>">
<link rel="stylesheet" href="<?= e(\Laf\Http\asset('/assets/css/shell.css')) ?>">
<?= \Laf\Web\Page::lookStyles(\Laf\Web\Page::look($s)) ?>
<script type="module" src="<?= e(\Laf\Http\asset('/assets/js/app.js')) ?>"></script>
</head>
<body class="shell">
<header class="top">
  <button class="burger" id="burger" aria-label="Toggle menu" title="Toggle menu">≡</button>
  <nav class="topnav" aria-label="Main">
    <a href="/" data-nav="home"><span class="ico">⌂</span> <span class="lbl">Home</span></a>
    <a href="/index" data-nav="index"><span class="ico">↓z</span> <span class="lbl">Index</span></a>
    <a href="/playing" data-nav="playing"><span class="ico">🎧</span> <span class="lbl">Playing</span></a>
    <a href="/starred" data-nav="starred"><span class="ico">★</span> <span class="lbl">Starred</span></a>
    <a href="/playlists" data-nav="playlists"><span class="ico">♫</span> <span class="lbl">Playlists</span></a>
    <a href="/stats" data-nav="stats"><span class="ico">▤</span> <span class="lbl">Stats</span></a>
  </nav>
  <form class="search" action="/search" method="get" id="searchform" role="search">
    <input name="q" placeholder="Search" aria-label="Search" autocomplete="off"><button aria-label="Search" title="Search">⌕</button>
  </form>
</header>

<aside class="left" id="left">
  <a class="brand" href="/"><span class="logo" aria-hidden="true"></span>Lossless &amp; Found</a>
  <button id="pin" class="pin" type="button" aria-label="Keep menu open" title="Keep menu open" aria-pressed="false"></button>
  <nav class="menu">
    <form method="post" action="/logout"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><button class="mi mi-out"><span class="gl">⇥</span> Log out <span class="classic"><?= e($s['username'] ?? '') ?></span></button></form>
    <a class="mi mi-gear" href="/settings/personal"><span class="gl">⚙</span> Settings</a>
    <?php if ($isAdmin): ?><a class="mi mi-health" href="/settings/health"><span class="gl">✚</span> Library health</a><?php endif; ?>
  </nav>
  <div id="sidebar" class="sidebarpart"><?php require __DIR__ . '/_sidebar.php'; ?></div>
</aside>

<main class="main" id="main" data-nav="<?= e($nav) ?>"><?= $main ?></main>

<aside class="right" id="right" aria-label="Now playing">
  <div class="rhead"><span><span class="gl">🎧</span> Now playing</span><button id="rclose" aria-label="Hide panel" title="Hide">✕</button></div>
  <div id="nplist"><p class="hint">Nobody is playing anything.</p></div>
</aside>

<section class="queue" id="queue" hidden aria-label="Play queue">
  <div class="qbar"><strong>Play queue</strong>
    <button data-q="clear">Clear</button><button data-q="shuffle">Shuffle</button>
    <button data-q="close" aria-label="Close" title="Close">✕</button></div>
  <ol id="qlist"></ol>
  <p class="hint" id="qempty">Play queue is empty</p>
</section>

<section class="abpanel speedpanel" id="speedpanel" hidden aria-label="Playback speed">
  <div class="abhead"><strong>Speed</strong> <span class="hint">pitch stays the same</span>
    <button data-speed="reset">Reset to 1×</button></div>
  <div class="abrow"><label for="speed">0.5×</label><input type="range" id="speed" min="0.5" max="1.5" step="0.05" value="1"><span class="abt" id="speedt">1.00×</span><span>1.5×</span></div>
</section>
<section class="abpanel" id="abpanel" hidden aria-label="Loop A to B">
  <div class="abhead"><strong>Loop A ↔ B</strong> <span class="hint" id="abinfo"></span>
    <button data-ab="cancel">Cancel loop</button></div>
  <div class="abrow"><label for="aba">A</label><input type="range" id="aba" min="0" max="1" step="0.1" value="0"><span class="abt" id="abat">0:00</span><button data-ab="seta">Set to now</button></div>
  <div class="abrow"><label for="abb">B</label><input type="range" id="abb" min="0" max="1" step="0.1" value="1"><span class="abt" id="abbt">0:00</span><button data-ab="setb">Set to now</button></div>
</section>

<footer class="player" id="player">
  <div class="progress" id="progress"><div id="abrange" hidden></div><div id="progbar"></div></div>
  <div class="np" id="np"><img id="npcover" alt="" hidden><div><div id="nptitle"></div><div id="npartist" class="hint"></div></div></div>
  <div class="controls">
    <button id="pstar" aria-label="Star" title="Star">☆</button>
    <button id="prepeat" aria-label="Repeat" title="Repeat">⟲</button>
    <button id="pab" aria-label="Loop A to B" title="Loop A ↔ B">A↔B</button>
    <button id="pspeed" aria-label="Playback speed" title="Playback speed">1×</button>
    <button id="pshuffle" aria-label="Shuffle queue" title="Shuffle">⤨</button>
    <button id="pprev" aria-label="Previous" title="Previous">⏮</button>
    <button id="pplay" class="big" aria-label="Play" title="Play">▶</button>
    <button id="pnext" aria-label="Next" title="Next">⏭</button>
  </div>
  <div class="right">
    <span id="ptime">0:00 / 0:00</span>
    <input type="range" id="pvol" min="0" max="1" step="0.01" value="0.8" aria-label="Volume">
    <button id="pqueue" aria-label="Play queue" title="Play queue (q)">☰</button>
    <button id="pright" aria-label="Now playing panel" title="Now playing panel">🎧</button>
  </div>
</footer>
</body>
</html>
