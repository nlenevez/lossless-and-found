<?php use function Laf\Http\e; use Laf\Auth\Users; $title = 'Set up · Lossless and Found'; $extraHead = '<meta name="robots" content="noindex, nofollow">' . "\n"; require __DIR__ . '/_head.php'; ?>
<body class="auth">
<main class="auth-box setup">
  <div class="brand"><span class="logo" aria-hidden="true"></span>Lossless &amp; Found</div>
<?php if ($step === 'code'): ?>
  <h1>Set up your server</h1>
  <?php if ($error): ?><p class="error" role="alert"><?= e($error) ?></p><?php endif; ?>
  <form method="post" action="/setup" autocomplete="off">
    <label>Setup code <input name="code" value="<?= e($code) ?>" autocapitalize="characters" spellcheck="false" required autofocus></label>
    <button type="submit">Continue</button>
  </form>
  <p class="hint">Run this on the server to see the code:</p>
  <p class="hint">With Docker<br><code>docker compose exec app php bin/setup-code.php</code></p>
  <p class="hint">Without Docker<br><code>sudo -u www-data php bin/setup-code.php</code></p>
<?php else: ?>
  <h1>Your server</h1>
  <ul class="checks">
    <?php foreach ($checks as $c): ?><li class="<?= $c['ok'] ? 'ok' : 'bad' ?>"><strong><?= e($c['what']) ?></strong> <span class="state"><?= $c['ok'] ? 'OK' : 'Needs attention' ?></span><br><span><?= e($c['detail']) ?></span></li>
    <?php endforeach; ?>
  </ul>
  <?php if (in_array(false, array_column($checks, 'ok'), true)): ?>
  <form method="post" action="/setup"><input type="hidden" name="code" value="<?= e($code) ?>"><button type="submit" class="plain">Check again</button></form>
  <?php endif; ?>
  <?php if (!$blocked): ?>
  <h2>Your account</h2>
  <?php if ($error): ?><p class="error" role="alert"><?= e($error) ?></p><?php endif; ?>
  <form method="post" action="/setup" autocomplete="on">
    <input type="hidden" name="code" value="<?= e($code) ?>">
    <label>Username <input name="username" value="<?= e($username) ?>" autocomplete="username" autocapitalize="none" spellcheck="false" pattern="[A-Za-z0-9._\-]{2,64}" title="2 to 64 letters, digits, dots, dashes or underscores" required></label>
    <label>Password (at least <?= Users::MIN_PASSWORD ?> characters) <input type="password" name="password" minlength="<?= Users::MIN_PASSWORD ?>" autocomplete="new-password" required></label>
    <label>Password again <input type="password" name="again" minlength="<?= Users::MIN_PASSWORD ?>" autocomplete="new-password" required></label>
    <button type="submit">Create account</button>
  </form>
  <p class="hint">You will be the admin. Next is two-factor login, so have an authenticator app ready.</p>
  <?php endif; ?>
<?php endif; ?>
</main>
</body>
</html>
