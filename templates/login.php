<?php use function Laf\Http\e; $title = 'Lossless and Found'; require __DIR__ . '/_head.php'; ?>
<body class="auth">
<main class="auth-box">
  <div class="brand"><span class="logo" aria-hidden="true"></span>Lossless &amp; Found</div>
  <?php if ($error): ?><p class="error" role="alert"><?= e($error) ?></p><?php endif; ?>
  <form method="post" action="/login" autocomplete="on">
    <label>Username <input name="username" value="<?= e($username) ?>" autocomplete="username" autocapitalize="none" required autofocus></label>
    <label>Password <input type="password" name="password" autocomplete="current-password" required></label>
    <button type="submit">Log in</button>
  </form>
</main>
</body>
</html>
