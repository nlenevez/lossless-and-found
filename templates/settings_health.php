<?php
use function Laf\Http\e;
use Laf\Auth\Session;
use Laf\Web\HealthPage;
$title = 'Library health · Lossless and Found';
if (empty($inShell)) { require __DIR__ . '/_head.php'; echo '<body class="page">'; }
$csrf = Session::csrf();
$base = '/settings/health' . ($showIgnored ? '/ignored' : '');
$here = $base . ($slug ? "/$slug" : '') . ($page > 1 ? "/$page" : '');
$openTotal = array_sum(array_column($counts, 'open'));
$ignTotal = array_sum(array_column($counts, 'ignored'));
?>
<?php $tab = 'health'; require __DIR__ . '/_settings_nav.php'; ?>
<div class="content settings wide">
  <h1>Library health</h1>
  <p class="hint">
    <?= number_format($openTotal) ?> open issue<?= $openTotal === 1 ? '' : 's' ?><?= $ignTotal ? ' · ' . number_format($ignTotal) . ' ignored' : '' ?>.
    <?php if ($lastScan): ?>Last scan <?= e($lastScan['finished_at']) ?> UTC (<?= e($lastScan['outcome']) ?>); fixed items drop off after the next scan.<?php endif; ?>
    <a href="/settings/health.csv">Export CSV</a> ·
    <?= $showIgnored ? '<a href="/settings/health">Show open</a>' : '<a href="/settings/health/ignored">Show ignored</a>' ?>
  </p>

  <nav class="chips" aria-label="Issue types">
    <a href="<?= e($base) ?>"<?= $check === null ? ' class="on"' : '' ?>>All <span><?= number_format($showIgnored ? $ignTotal : $openTotal) ?></span></a>
    <?php foreach (HealthPage::CHECKS as $c => [$s, $label]): $n = $counts[$c][$showIgnored ? 'ignored' : 'open'] ?? 0; if (!$n) continue; ?>
      <a href="<?= e("$base/$s") ?>"<?= $check === $c ? ' class="on"' : '' ?>><?= e($label) ?> <span><?= number_format($n) ?></span></a>
    <?php endforeach; ?>
  </nav>

  <?php if ($check): ?><p class="todo"><?= e(HealthPage::CHECKS[$check][2]) ?>.</p><?php endif; ?>

  <?php if (!$groups): ?>
    <p class="hint"><?= $showIgnored ? 'Nothing ignored.' : 'Nothing to fix here.' ?></p>
  <?php endif; ?>

  <?php foreach ($groups as $g): $f = $g['folder']; $nas = HealthPage::nasPath((int) $f['music_folder_id'], (string) $f['path']); ?>
    <section class="hfolder">
      <h2><a href="/<?= e($f['url_path']) ?>"><?= e($f['path'] === '' ? '(library root)' : $f['path']) ?></a></h2>
      <p class="nas"><code><?= e($nas) ?></code></p>
      <table>
        <thead><tr><th>Issue</th><th>File</th><th>From the path</th><th>From the tags / detail</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($g['issues'] as $i): [, $label] = HealthPage::CHECKS[$i['check_name']] ?? [null, $i['check_name']]; ?>
          <tr>
            <td><?= e($label) ?></td>
            <td><?= e($i['filename'] ?? '') ?></td>
            <td><?= e($i['path_value'] ?? '') ?></td>
            <td><?= e($i['check_name'] === 'missing_tags' ? 'No ' . strtr((string) $i['tag_value'], ['track_no' => 'track number', ',' => ', ']) : ($i['tag_value'] ?? '')) ?></td>
            <td><form method="post" action="/settings/health/issue/<?= (int) $i['id'] ?>/<?= $i['ignored'] ? 'unignore' : 'ignore' ?>">
              <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="back" value="<?= e($here) ?>">
              <button class="small"><?= $i['ignored'] ? 'Un-ignore' : 'Ignore' ?></button></form></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </section>
  <?php endforeach; ?>

  <?php if ($pages > 1): $pfx = $base . ($slug ? "/$slug" : ''); ?>
    <nav class="pager">
      <?php if ($page > 1): ?><a href="<?= e($pfx . ($page - 1 > 1 ? '/' . ($page - 1) : '')) ?>">← Previous</a><?php endif; ?>
      <span>Page <?= $page ?> of <?= $pages ?> · <?= number_format($totalFolders) ?> folders</span>
      <?php if ($page < $pages): ?><a href="<?= e("$pfx/" . ($page + 1)) ?>">Next →</a><?php endif; ?>
    </nav>
  <?php endif; ?>
</div>
<?php if (empty($inShell)) { echo '</body></html>'; } ?>
