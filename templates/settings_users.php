<?php use function Laf\Http\e; use Laf\Auth\Session; $title = 'Users · Lossless and Found'; if (empty($inShell)) { require __DIR__ . '/_head.php'; echo '<body class="page">'; } $csrf = Session::csrf(); ?>
<?php $tab = 'users'; require __DIR__ . '/_settings_nav.php'; ?>
<div class="content settings">
  <h1>Users</h1>
  <?php if ($notice): ?><p class="secret"><?= e($notice) ?></p><?php endif; ?>
  <?php if ($proxy): ?><p class="error" role="alert">Lossless and Found is behind a proxy (<?= e($proxy) ?>) it doesn't know about, so every visitor looks the same and a few wrong passwords can lock everyone out. Add the proxy to <code>trusted_proxies</code> in config.php.</p><?php endif; ?>
  <?php if ($temp): ?><p class="secret">Temporary password for <strong><?= e($temp['user']) ?></strong> (shown once; they must change it at next login): <code><?= e($temp['password']) ?></code></p><?php endif; ?>
  <?php if (!$recent): ?><p class="hint">To change users, first confirm it's you on the <a href="/settings/devices?back=users">Devices</a> page.</p><?php endif; ?>
  <table>
    <thead><tr><th>User</th><th>Role</th><th>2FA</th><th>Status</th><th>App passwords</th><th>Libraries</th><th>Last seen</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($users as $u): $id = (int) $u['id']; ?>
      <tr>
        <td><?= e($u['username']) ?><?= $id === (int) $s['user_id'] ? ' <em>(you)</em>' : '' ?></td>
        <td><?= e($u['role']) ?></td>
        <td><?= $u['totp_enabled'] ? 'on' : 'off' ?></td>
        <td><?= $u['disabled_at'] ? 'disabled' : ($u['must_change_password'] ? 'must change password' : 'active') ?></td>
        <td><?= (int) $u['apps'] ?><?= $u['can_download'] ? ' · downloads' : '' ?><?= $u['can_share'] ? ' · share links' : '' ?></td>
        <td>
          <form method="post" action="/settings/users/<?= $id ?>/libraries" class="libgrant">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <?php foreach ($libraries as $l): ?><label class="check"><input type="checkbox" name="lib[]" value="<?= (int) $l['id'] ?>"<?= in_array((int) $l['id'], $grants[$id] ?? [], true) ? ' checked' : '' ?><?= $recent ? '' : ' disabled' ?>> <?= e($l['name']) ?></label><?php endforeach; ?>
            <?php if (count($libraries) > 1): ?><button class="small"<?= $recent ? '' : ' disabled' ?>>Save</button><?php endif; ?>
          </form>
        </td>
        <td><?= e($u['last_seen'] ? $u['last_seen'] . ' UTC' : 'never') ?></td>
        <td class="useracts">
          <?php foreach (array_filter([
              'temp-password' => 'Temporary password',
              $u['must_change_password'] ? 'unforce-change' : 'force-change' => $u['must_change_password'] ? "Don't require change" : 'Require change at next login',
              $u['can_download'] ? 'deny-download' : 'allow-download' => $u['can_download'] ? 'Remove downloads' : 'Allow downloads',
              ($u['role'] === 'admin') ? '' : ($u['can_share'] ? 'deny-share' : 'allow-share') => $u['can_share'] ? 'Remove share links' : 'Allow share links',
              ($id === (int) $s['user_id']) ? '' : ($u['disabled_at'] ? 'enable' : 'disable') => ($id === (int) $s['user_id']) ? null : ($u['disabled_at'] ? 'Enable' : 'Disable'),
          ]) as $act => $label): if ($act === '') continue; ?>
            <form method="post" action="/settings/users/<?= $id ?>/<?= e($act) ?>"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><button class="small"<?= $recent ? '' : ' disabled' ?>><?= e($label) ?></button><?php if ($act === 'temp-password' && $u['apps']): ?> <label class="check"><input type="checkbox" name="revoke_apps"<?= $recent ? '' : ' disabled' ?>> and revoke app passwords</label><?php endif; ?></form>
          <?php endforeach; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <h2>Add a user</h2>
  <form method="post" action="/settings/users/new" class="inline">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <label>Username <input name="username" pattern="[A-Za-z0-9._\-]{2,64}" required></label>
    <label>Role <select name="role"><option value="user">user</option><option value="admin">admin</option></select></label>
    <button<?= $recent ? '' : ' disabled' ?>>Add user</button>
  </form>
  <p class="hint">New users get a temporary password, shown once, which they must change at first login. Admins also set up two-factor then.</p>
</div>
<?php if (empty($inShell)) { echo '</body></html>'; } ?>
