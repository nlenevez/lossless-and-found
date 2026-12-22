<?php use function Laf\Http\e; $title = 'Lossless and Found'; require __DIR__ . '/_head.php'; ?>
<body class="page">
<?php $tab = ''; require __DIR__ . '/_settings_nav.php'; ?>
<main class="content">
  <h1>Welcome, <?= e($s['username']) ?></h1>
  <p>The Subsonic-style library UI arrives in phase 4. For now: <a href="/settings/devices">Devices</a> · <a href="/settings/security">Security</a>.</p>
</main>
</body>
</html>
