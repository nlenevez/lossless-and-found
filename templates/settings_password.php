<?php use function Laf\Http\e; use Laf\Auth\Session; use Laf\Auth\Users; $title = 'Password · Lossless and Found'; if (empty($inShell)) { require __DIR__ . '/_head.php'; echo '<body class="page">'; } $forced = (bool) $s['must_change_password']; ?>
<?php $tab = 'password'; if ($forced) { ?>
<header class="topbar"><span class="brand"><span class="logo" aria-hidden="true"></span>Lossless &amp; Found</span>
  <form method="post" action="/logout" class="logout"><input type="hidden" name="csrf" value="<?= e(Session::csrf()) ?>"><button>Log out <?= e($s['username']) ?></button></form></header>
<?php } else { require __DIR__ . '/_settings_nav.php'; } ?>
<div class="content settings">
  <h1><?= $forced ? 'Choose a new password' : 'Change password' ?></h1>
  <?php if ($forced): ?><p class="secret">You need to set a new password before continuing.</p><?php endif; ?>
  <?php if ($error): ?><p class="error" role="alert"><?= e($error) ?></p><?php endif; ?>
  <?php if ($done): ?><p class="secret">Password changed. Your other browser sessions were signed out.</p><?php endif; ?>
  <form method="post" action="/settings/password" class="stack" autocomplete="on">
    <input type="hidden" name="csrf" value="<?= e(Session::csrf()) ?>">
    <input type="hidden" name="username" value="<?= e($s['username']) ?>" autocomplete="username">
    <label>Current password <input type="password" name="current" autocomplete="current-password" required></label>
    <label>New password (at least <?= Users::MIN_PASSWORD ?> characters) <input type="password" name="new" minlength="<?= Users::MIN_PASSWORD ?>" autocomplete="new-password" required></label>
    <label>New password again <input type="password" name="again" minlength="<?= Users::MIN_PASSWORD ?>" autocomplete="new-password" required></label>
    <label class="check"><input type="checkbox" name="revoke_apps"> Also revoke all app passwords (Subsonic apps will need new ones)</label>
    <button>Change password</button>
  </form>
  <p class="hint">App passwords for Subsonic apps are separate and keep working unless you revoke them.</p>
</div>
<?php if (empty($inShell)) { echo '</body></html>'; } ?>
