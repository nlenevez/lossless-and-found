<?php use function Laf\Http\e; use Laf\Auth\Session; use Laf\Web\Pages; $title = 'Personal · Lossless and Found'; if (empty($inShell)) { require __DIR__ . '/_head.php'; echo '<body class="page">'; } ?>
<?php $tab = 'personal'; require __DIR__ . '/_settings_nav.php'; ?>
<div class="content settings">
  <h1>Personal settings for <?= e($s['username']) ?></h1>
  <?php if ($saved): ?><p class="secret">Saved.</p><?php endif; ?>
  <form method="post" action="/settings/personal" class="stack">
    <input type="hidden" name="csrf" value="<?= e(Session::csrf()) ?>">
    <label>Look
      <select name="look"><?php foreach (\Laf\Web\Page::LOOKS as $k => $v): ?><option value="<?= e($k) ?>"<?= \Laf\Web\Page::look(['settings_json' => json_encode($set)]) === $k ? ' selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?></select></label>
    <label>Light or dark
      <select name="theme"><?php foreach (\Laf\Web\Page::THEMES as $k => $v): ?><option value="<?= e($k) ?>"<?= ($set['theme'] ?? 'dark') === $k ? ' selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?></select></label>
    <label>Default album list
      <select name="default_list"><?php foreach (Pages::HOME_TABS as $k => $v): ?><option value="<?= e($k) ?>"<?= $set['default_list'] === $k ? ' selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?></select></label>
    <label class="check"><input type="checkbox" name="sidebar_index"<?= $set['sidebar_index'] ? ' checked' : '' ?>> Show index in left sidebar</label>
    <label class="check"><input type="checkbox" name="share_playing"<?= $set['share_playing'] ? ' checked' : '' ?>> Let others see what I am playing</label>
    <button>Save</button>
  </form>
  <p class="hint"><a href="/">← Back to the library</a></p>
  <p class="hint">Lossless and Found <?= e(\Laf\Version::get()) ?></p>
</div>
<?php if (empty($inShell)) { echo '</body></html>'; } ?>
