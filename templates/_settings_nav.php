<?php use function Laf\Http\e; use Laf\Auth\Session; ?>
<?php if (!empty($inShell)): /* inside the player shell: tabs only (logout is in the left menu) */ ?>
<nav class="tabs settingsnav" aria-label="Settings">
    <a href="/settings/personal"<?= ($tab ?? '') === 'personal' ? ' class="on"' : '' ?>>Personal</a>
    <a href="/settings/devices"<?= ($tab ?? '') === 'devices' ? ' class="on"' : '' ?>>Devices</a>
    <a href="/settings/password"<?= ($tab ?? '') === 'password' ? ' class="on"' : '' ?>>Password</a>
    <a href="/settings/shares"<?= ($tab ?? '') === 'shares' ? ' class="on"' : '' ?>>Shares</a>
    <a href="/settings/security"<?= ($tab ?? '') === 'security' ? ' class="on"' : '' ?>>Two-factor</a>
    <?php if (($s['role'] ?? '') === 'admin'): ?><a href="/settings/users"<?= ($tab ?? '') === 'users' ? ' class="on"' : '' ?>>Users</a><a href="/settings/libraries"<?= ($tab ?? '') === 'libraries' ? ' class="on"' : '' ?>>Libraries</a><a href="/settings/server"<?= ($tab ?? '') === 'server' ? ' class="on"' : '' ?>>Server</a><?php endif; ?>
    <?php if (($s['role'] ?? '') === 'admin'): ?><a href="/settings/health"<?= ($tab ?? '') === 'health' ? ' class="on"' : '' ?>>Library health</a><a href="/settings/audit"<?= ($tab ?? '') === 'audit' ? ' class="on"' : '' ?>>Audit</a><?php endif; ?>
  </nav>
<?php else: ?>
<header class="topbar">
  <a class="brand" href="/" title="Back to the library"><span class="logo" aria-hidden="true"></span>Lossless &amp; Found</a>
  <nav class="tabs">
    <a href="/settings/personal"<?= ($tab ?? '') === 'personal' ? ' class="on"' : '' ?>>Personal</a>
    <a href="/settings/devices"<?= ($tab ?? '') === 'devices' ? ' class="on"' : '' ?>>Devices</a>
    <a href="/settings/password"<?= ($tab ?? '') === 'password' ? ' class="on"' : '' ?>>Password</a>
    <a href="/settings/shares"<?= ($tab ?? '') === 'shares' ? ' class="on"' : '' ?>>Shares</a>
    <a href="/settings/security"<?= ($tab ?? '') === 'security' ? ' class="on"' : '' ?>>Two-factor</a>
    <?php if (($s['role'] ?? '') === 'admin'): ?><a href="/settings/users"<?= ($tab ?? '') === 'users' ? ' class="on"' : '' ?>>Users</a><a href="/settings/libraries"<?= ($tab ?? '') === 'libraries' ? ' class="on"' : '' ?>>Libraries</a><a href="/settings/server"<?= ($tab ?? '') === 'server' ? ' class="on"' : '' ?>>Server</a><?php endif; ?>
    <?php if (($s['role'] ?? '') === 'admin'): ?><a href="/settings/health"<?= ($tab ?? '') === 'health' ? ' class="on"' : '' ?>>Library health</a><a href="/settings/audit"<?= ($tab ?? '') === 'audit' ? ' class="on"' : '' ?>>Audit</a><?php endif; ?>
  </nav>
  <form method="post" action="/logout" class="logout"><input type="hidden" name="csrf" value="<?= e(Session::csrf()) ?>"><button>Log out <?= e($s['username'] ?? '') ?></button></form>
</header>
<?php endif; ?>
