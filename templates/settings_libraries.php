<?php
use function Laf\Http\e;
use Laf\Auth\Session;
$csrf = Session::csrf();
$off = $recent ? '' : ' disabled';
$kinds = ['main' => 'Main', 'extra' => 'Additional'];
$tab = 'libraries';
require __DIR__ . '/_settings_nav.php';
?>
<div class="content settings server">
  <h1>Libraries</h1>
  <?php if ($error): ?><p class="error" role="alert"><?= e($error) ?></p><?php endif; ?>
  <?php if ($notice): ?><p class="secret" role="status"><?= e($notice) ?></p><?php endif; ?>
  <?php if (!$fixed && $roots && !$recent): ?><p class="notice calm">To change libraries, first confirm it's you on the <a href="/settings/devices?back=libraries">Devices</a> page.</p><?php endif; ?>
  <ul class="checks libs">
    <?php foreach ($libraries as $l): ?>
    <li<?= $l['hidden'] ? ' class="hidden-lib"' : '' ?>>
      <div><strong><?= e($l['name']) ?></strong> <span class="note"><?= $kinds[$l['kind']] ?><?= $l['hidden'] ? ', hidden' : '' ?>, <?= number_format($l['songs']) ?> <?= $l['songs'] === 1 ? 'song' : 'songs' ?></span>
        <?php foreach ($l['folders'] as $f): ?><span class="path"><?= e($f) ?></span><?php endforeach; ?></div>
      <?php if (!$fixed && $roots): ?>
      <div class="row">
        <a href="/settings/libraries/<?= $l['id'] ?>">Edit</a>
        <?php if ($l['slug'] !== ''): ?><form method="post" action="/settings/libraries/<?= $l['id'] ?>/<?= $l['hidden'] ? 'show' : 'hide' ?>"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><button class="small"<?= $off ?>><?= $l['hidden'] ? 'Show' : 'Hide' ?></button></form><?php endif; ?>
      </div>
      <?php endif; ?>
    </li>
    <?php endforeach; ?>
  </ul>
  <?php if (!$libraries): ?><p class="hint">No libraries yet.</p><?php endif; ?>
  <?php if ($fixed): ?>
  <p class="hint">Libraries are set in the config file on this server.</p>
  <?php elseif (!$roots): ?>
  <p class="notice" role="alert">Add <code>media_roots</code> to the config file first. It says which folders on the server hold music.</p>
  <?php else: ?>
  <h2>Add a library</h2>
  <form method="post" action="/settings/libraries" class="stack">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <label>Name <input name="name" value="<?= e($new['name']) ?>" maxlength="60" required<?= $off ?>></label>
    <label>Folder on the server <input name="folder" value="<?= e($new['folder']) ?>" list="folders" placeholder="<?= e($roots[0]) ?>/…" spellcheck="false" autocapitalize="none" required<?= $off ?>></label>
    <label>Arranged as <select name="kind"<?= $off ?>>
      <option value="extra"<?= $new['kind'] === 'extra' ? ' selected' : '' ?>>Any way, found by its tags (web player only)</option>
      <option value="main"<?= $new['kind'] === 'main' ? ' selected' : '' ?>>Artist/Album folders (also in apps and on Sonos)</option></select></label>
    <label class="check"><input type="checkbox" name="everyone"<?= $new['everyone'] ? ' checked' : '' ?><?= $off ?>> Everyone who has an account now can use it</label>
    <button<?= $off ?>>Add library</button>
  </form>
  <p class="hint">Otherwise only you can. Choose who else in <a href="/settings/users">Users</a>.</p>
  <?php require __DIR__ . '/_folders.php'; endif; ?>
</div>
