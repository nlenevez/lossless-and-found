<?php use function Laf\Http\e; use Laf\Auth\Session; $title = 'Shares · Lossless and Found'; if (empty($inShell)) { require __DIR__ . '/_head.php'; echo '<body class="page">'; } $csrf = Session::csrf(); $admin = ($s['role'] ?? '') === 'admin'; ?>
<?php $tab = 'shares'; require __DIR__ . '/_settings_nav.php'; ?>
<div class="content settings wide">
  <h1>Share links</h1>
  <p class="hint">Anyone with a link can listen, without an account. Plays count against <?= $admin ? 'the owner’s' : 'your' ?> limits. Create links with “Share link” on an album or playlist.</p>
  <?php if (!$shares): ?><p class="hint">No share links yet.</p><?php else: ?>
  <table class="shares">
    <thead><tr><th>Shared</th><?php if ($admin): ?><th>Owner</th><?php endif; ?><th>Link</th><th>Created</th><th>Expires</th><th>Visits</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($shares as $sh): $live = !$sh['revoked_at'] && !$sh['expired']; ?>
      <tr<?= $live ? '' : ' class="dead"' ?>>
        <td><?= e($sh['title']) ?> <span class="hint"><?= e(['folder' => 'folder', 'lib_album' => 'album', 'playlist' => 'playlist'][$sh['kind']] ?? '') ?></span></td>
        <?php if ($admin): ?><td><?= e($sh['owner']) ?></td><?php endif; ?>
        <td><?php if ($live && $sh['url']): ?><input class="sharelink" readonly value="<?= e($sh['url']) ?>" aria-label="Share link"><?php else: ?><?= $sh['revoked_at'] ? 'revoked' : 'expired' ?><?php endif; ?></td>
        <td><?= e(substr((string) $sh['created_at'], 0, 10)) ?></td>
        <td><?= e($sh['expires_at'] ? substr((string) $sh['expires_at'], 0, 10) : 'never') ?></td>
        <td><?= (int) $sh['visits'] ?><?= $sh['last_visited_at'] ? ' <span class="hint">last ' . e(substr((string) $sh['last_visited_at'], 0, 10)) . '</span>' : '' ?></td>
        <td><?php if (!$sh['revoked_at']): ?><form method="post" action="/settings/shares/<?= (int) $sh['id'] ?>/revoke"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><button class="small">Revoke</button></form><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php if (empty($inShell)) { echo '</body></html>'; } ?>
