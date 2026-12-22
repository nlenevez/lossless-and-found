<?php use function Laf\Http\e; use Laf\Auth\Session; $title = 'Devices · Lossless and Found'; if (empty($inShell)) { require __DIR__ . '/_head.php'; echo '<body class="page">'; } $csrf = Session::csrf(); ?>
<?php $tab = 'devices'; require __DIR__ . '/_settings_nav.php'; ?>
<div class="content settings">
  <h1>Devices</h1>
  <?php if ($error): ?><p class="error" role="alert"><?= e($error) ?></p><?php endif; ?>

  <h2>App passwords</h2>
  <p class="hint">For Subsonic apps (AVSub, Amperfy, play:Sub). Each device gets its own; revoke one without touching the others. Your account password never works in apps.<?php if ($canDownload): ?> Choose “Stream + download” for a device that syncs music for offline listening.<?php endif; ?></p>
  <?php if ($newPassword): ?>
    <p class="secret">New app password (shown once): <code><?= e($newPassword) ?></code></p>
  <?php endif; ?>
  <table>
    <thead><tr><th>Name</th><th>Access</th><th>Created</th><th>Last used</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($apps as $a): ?>
      <tr><td><?= e($a['name']) ?></td><td><?= e($a['scope'] === 'stream' ? 'Stream' : 'Stream + download') ?></td>
        <td><?= e($a['created_at']) ?> UTC</td><td><?= e($a['last_used_at'] ? $a['last_used_at'] . ' UTC from ' . $a['last_used_ip'] : 'never') ?></td>
        <td><form method="post" action="/settings/devices/app-password/<?= (int) $a['id'] ?>/revoke"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><button>Revoke</button></form></td></tr>
    <?php endforeach; if (!$apps): ?><tr><td colspan="5" class="hint">None yet.</td></tr><?php endif; ?>
    </tbody>
  </table>
  <?php if ($recent): ?>
    <form method="post" action="/settings/devices/app-password" class="inline">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
      <label>Device name <input name="name" placeholder="iPhone – AVSub" maxlength="100" required></label>
      <?php if ($canDownload): ?>
        <label>Access <select name="scope"><option value="stream">Stream only</option><option value="stream_download">Stream + download (offline sync)</option></select></label>
      <?php endif; ?>
      <button>Create app password</button>
    </form>
  <?php else: ?>
    <form method="post" action="/settings/reauth" class="inline">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="back" value="<?= e($back) ?>">
      <?php if ($s['totp_enabled']): ?>
        <label>Two-factor code<?= $back === 'devices' ? ' to manage app passwords' : '' ?> <input name="code" inputmode="numeric" autocomplete="one-time-code" required></label>
      <?php else: ?>
        <label>Your password<?= $back === 'devices' ? ' to manage app passwords' : '' ?> <input type="password" name="password" autocomplete="current-password" required></label>
      <?php endif; ?>
      <button>Confirm</button>
    </form>
  <?php endif; ?>

  <h2>Browsers</h2>
  <table>
    <thead><tr><th>Device</th><th>IP</th><th>Signed in</th><th>Last seen</th><th>Expires</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($sessions as $x): ?>
      <tr><td><?= e($x['label']) ?><?= $x['current'] ? ' <em>(this one)</em>' : '' ?></td><td><?= e($x['ip']) ?></td>
        <td><?= e($x['created_at']) ?> UTC</td><td><?= e($x['last_seen_at']) ?> UTC</td><td><?= e($x['expires_at']) ?> UTC</td>
        <td><?php if (!$x['current']): ?><form method="post" action="/settings/devices/session/<?= e(strtolower($x['hex'])) ?>/revoke"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><button>Sign out</button></form><?php endif; ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php if (empty($inShell)) { echo '</body></html>'; } ?>
