<?php use function Laf\Http\e; use Laf\Auth\Session; $title = 'Two-factor · Lossless and Found'; if (empty($inShell)) { require __DIR__ . '/_head.php'; echo '<body class="page">'; } $csrf = Session::csrf(); $forced = Session::mustEnrol($s); ?>
<?php $tab = 'security'; if ($forced) { ?>
<header class="topbar"><span class="brand"><span class="logo" aria-hidden="true"></span>Lossless &amp; Found</span>
  <form method="post" action="/logout" class="logout"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><button>Log out <?= e($s['username']) ?></button></form></header>
<?php } else { require __DIR__ . '/_settings_nav.php'; } ?>
<div class="content settings">
  <h1><?= $forced ? 'Set up two-factor' : 'Two-factor' ?></h1>
  <?php if ($forced && !$secret): ?><p class="secret">Admins need two-factor. You will need an authenticator app.</p><?php endif; ?>
  <?php if ($error): ?><p class="error" role="alert"><?= e($error) ?></p><?php endif; ?>
  <?php if (!$forced && !$secret && empty($codes) && !Session::recentTotp()): ?><p class="hint">To change this, first confirm it's you on the <a href="/settings/devices?back=security">Devices</a> page.</p><?php endif; ?>
  <?php if (!empty($codes)): ?>
    <p>Two-factor is <strong>on</strong>.</p>
    <p class="secret">Save these recovery codes somewhere safe, not on your phone. Each one logs you in once if you lose your authenticator. They are shown only now.</p>
    <ul class="codes"><?php foreach ($codes as $c): ?><li><code><?= e($c) ?></code></li><?php endforeach; ?></ul>
    <p><a href="/">I've saved them</a></p>
  <?php elseif ($secret): ?>
    <p>Scan this with your authenticator app, then enter the code it shows.</p>
    <?= \Laf\Qr::svg($uri) ?>
    <p><a href="<?= e($uri) ?>">Open in an authenticator on this device</a></p>
    <p class="hint">Can't scan it? Type this into the app: <code><?= e(trim(chunk_split($secret, 4, ' '))) ?></code></p>
    <form method="post" action="/settings/security/totp/confirm" class="inline">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
      <label>Code <input name="code" inputmode="numeric" autocomplete="one-time-code" required autofocus></label>
      <button>Turn on two-factor</button>
    </form>
  <?php elseif ($s['totp_enabled']): ?>
    <p>Two-factor is <strong>on</strong>.</p>
    <form method="post" action="/settings/security/totp/begin"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><button>Move to a new authenticator</button></form>
    <?php $left = \Laf\Auth\Users::recoveryCodesLeft((int) $s['user_id']); ?>
    <h2>Recovery codes</h2>
    <p><?= $left ? "You have $left left. " : 'You have none. ' ?>One logs you in if you lose your authenticator.</p>
    <form method="post" action="/settings/security/recovery-codes"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><button><?= $left ? 'Replace them with new ones' : 'Create recovery codes' ?></button></form>
  <?php else: ?>
    <?php if (!$forced): ?><p>Two-factor is <strong>off</strong>.</p><?php endif; ?>
    <form method="post" action="/settings/security/totp/begin"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><button>Set up two-factor</button></form>
  <?php endif; ?>
</div>
<?php if (empty($inShell)) { echo '</body></html>'; } ?>
