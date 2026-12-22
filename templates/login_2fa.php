<?php use function Laf\Http\e; $title = 'Lossless and Found'; require __DIR__ . '/_head.php'; ?>
<body class="auth">
<main class="auth-box">
  <div class="brand"><span class="logo" aria-hidden="true"></span>Lossless &amp; Found</div>
  <?php if ($error): ?><p class="error" role="alert"><?= e($error) ?></p><?php endif; ?>
  <form method="post" action="/login/2fa" autocomplete="off">
    <input type="hidden" name="challenge" value="<?= e($challenge) ?>">
    <label>Code from your authenticator app
      <input name="code" inputmode="numeric" pattern="[0-9 ]{6,7}" autocomplete="one-time-code" required autofocus></label>
    <button type="submit">Verify</button>
  </form>
  <details>
    <summary>Lost your authenticator?</summary>
    <form method="post" action="/login/2fa" autocomplete="off">
      <input type="hidden" name="challenge" value="<?= e($challenge) ?>">
      <label>Recovery code <input name="recovery" autocapitalize="none" spellcheck="false" required></label>
      <button type="submit">Log in</button>
    </form>
  </details>
</main>
</body>
</html>
