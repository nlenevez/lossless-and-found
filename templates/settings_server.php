<?php
use function Laf\Http\e;
use Laf\Auth\Session;
use Laf\Config;
use Laf\Web\Page;
use Laf\Web\ServerPage;
$csrf = Session::csrf();
$off = static fn (string $k): string => !$recent || Config::inFile($k) ? ' disabled' : '';
$fixed = static fn (string $k): string => Config::inFile($k) ? '<span class="note">Set in the config file</span>' : '';
$number = static function (string $k) use ($form, $off, $fixed): void {
    [$label, $unit, $min, $max] = ServerPage::NUMBERS[$k]; ?>
    <label><?= e($label) ?> <span class="with"><input type="number" name="<?= e(ServerPage::field($k)) ?>" value="<?= e((string) $form[$k]) ?>" min="<?= $min ?>" max="<?= $max ?>" required<?= $off($k) ?>> <?= e($unit) ?></span><?= $fixed($k) ?></label>
<?php };
$choice = static function (string $k, string $label, array $options) use ($form, $off, $fixed): void { ?>
    <label><?= e($label) ?> <select name="<?= e(ServerPage::field($k)) ?>"<?= $off($k) ?>><?php foreach ($options as $v => $name): ?><option value="<?= e($v) ?>"<?= $form[$k] === $v ? ' selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?></select><?= $fixed($k) ?></label>
<?php };
$zones = \DateTimeZone::listIdentifiers();
$tab = 'server';
require __DIR__ . '/_settings_nav.php';
?>
<div class="content settings server">
  <h1>Server</h1>
  <?php foreach ($errors as $err): ?><p class="error" role="alert"><?= e($err) ?></p><?php endforeach; ?>
  <?php if ($notice): ?><p class="secret" role="status"><?= e($notice) ?></p><?php endif; ?>

  <h2>Scanning</h2>
  <?php if ($problem): ?><p class="notice" role="alert"><?= e($problem) ?></p><?php endif; ?>
  <form method="post" action="/settings/server/scan" class="row">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <button<?= $waiting || $running ? ' disabled' : '' ?>>Scan now</button>
    <span><?= $running ? 'A scan is running.' : ($waiting ? 'A scan starts within a minute.' : ($last ? 'Last scan: ' . e(date('j M, H:i', (int) strtotime("$last UTC"))) . '.' : 'No scan has finished yet.')) ?></span>
  </form>

  <h2>Server check</h2>
  <?php if ($checks !== null): require __DIR__ . '/_checks.php'; endif; ?>
  <p><a href="/settings/server/check"><?= $checks === null ? 'Check the music folders, ffmpeg, storage and address' : 'Check again' ?></a></p>

  <?php if (!$recent): ?><p class="notice calm">To change the settings below, first confirm it's you on the <a href="/settings/devices?back=server">Devices</a> page.</p><?php endif; ?>
  <form method="post" action="/settings/server" class="stack">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <h2>General</h2>
    <?php $choice('default_look', "Look of the login page, share links, and for people who haven't chosen one", Page::LOOKS); ?>
    <?php $choice('timezone', 'Time zone', array_combine($zones, array_map(static fn (string $z): string => str_replace('_', ' ', $z), $zones))); ?>
    <?php $choice('sonos.transcode', "Songs a Sonos speaker can't play are converted to", ServerPage::SONOS); ?>
    <h2>Limits and logins</h2>
    <?php foreach (['limits.tracks_per_hour', 'limits.downloads_per_hour', 'sessions.lifetime_days', 'sessions.sensitive_recheck_minutes'] as $k) { $number($k); } ?>
    <h2>Music</h2>
    <?php $number('scan.min_top_level_ratio'); ?>
    <label>Top-level folders that hold albums by many artists, one a line
      <textarea name="collection_folders" rows="6" spellcheck="false"<?= $off('collection_folders') ?>><?= e($form['collection_folders']) ?></textarea><?= $fixed('collection_folders') ?></label>
    <?php foreach ($libraries as $id => $name): ?>
    <label>Where you find <?= e($name) ?> on your own network, for Library health
      <input name="library_share_paths[<?= (int) $id ?>]" value="<?= e((string) ($form['library_share_paths'][$id] ?? '')) ?>" placeholder="\\nas\music" spellcheck="false" autocapitalize="none"<?= $off('library_share_paths') ?>><?= $fixed('library_share_paths') ?></label>
    <?php endforeach; ?>
    <button<?= $recent ? '' : ' disabled' ?>>Save</button>
  </form>
  <p class="hint">Libraries, the server's address, trusted proxies, the database and ffmpeg are set in the config file on the server.</p>
</div>
