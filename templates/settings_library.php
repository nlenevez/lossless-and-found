<?php
use function Laf\Http\e;
use Laf\Auth\Session;
$off = $recent ? '' : ' disabled';
$tab = 'libraries';
require __DIR__ . '/_settings_nav.php';
?>
<div class="content settings server">
  <h1><?= e($lib['name']) ?></h1>
  <?php if ($error): ?><p class="error" role="alert"><?= e($error) ?></p><?php endif; ?>
  <?php if (!$recent): ?><p class="notice calm">To change this library, first confirm it's you on the <a href="/settings/devices?back=libraries">Devices</a> page.</p><?php endif; ?>
  <form method="post" action="/settings/libraries/<?= $lib['id'] ?>" class="stack">
    <input type="hidden" name="csrf" value="<?= e(Session::csrf()) ?>">
    <label>Name <input name="name" value="<?= e($typed['name']) ?>" maxlength="60" required<?= $off ?>></label>
    <?php foreach ($lib['folders'] as $id => $path): $first = $id === $lib['id']; ?>
    <label><?= $first ? 'Folder' : 'Another folder (empty it to take it out)' ?> <input name="folder[<?= $id ?>]" value="<?= e((string) ($typed['folders'][$id] ?? $path)) ?>" list="folders" spellcheck="false" autocapitalize="none"<?= $first ? ' required' : '' ?><?= $off ?>></label>
    <?php endforeach; ?>
    <?php if ($lib['kind'] === 'extra'): ?><label>Add another folder to it <input name="more" value="<?= e($typed['more']) ?>" list="folders" spellcheck="false" autocapitalize="none"<?= $off ?>></label><?php endif; ?>
    <button<?= $off ?>>Save</button>
  </form>
  <p class="hint">Moved the music? Change the folder. Stars, playlists and play counts are kept as long as the folders inside it are the same.</p>
  <p class="hint"><a href="/settings/libraries">← All libraries</a></p>
  <?php require __DIR__ . '/_folders.php'; ?>
</div>
