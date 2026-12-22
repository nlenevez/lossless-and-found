<?php
use function Laf\Http\e;
use Laf\Web\AuditPage;
$base = '/settings/audit';
$here = $base . ($filter ? "/$filter" : '');
$local = static fn (string $utc, string $f): string => date($f, (int) strtotime("$utc UTC"));
require __DIR__ . '/_settings_nav.php';
?>
<div class="content settings wide">
  <h1>Audit</h1>
  <?php if ($problem): ?><p class="notice" role="alert"><?= e($problem) ?></p><?php endif; ?>
  <p class="hint"><?php if ($scan && !$problem): ?>Last scan finished <?= e($local((string) $scan['finished_at'], 'j M, H:i')) ?>. <?php endif; ?>Times are <?= e(date_default_timezone_get()) ?>.</p>

  <nav class="chips" aria-label="Show">
    <a href="<?= e($base) ?>"<?= $filter === null ? ' class="on"' : '' ?>>All</a>
    <?php foreach (AuditPage::TABS as $slug => [$label]): ?><a href="<?= e("$base/$slug") ?>"<?= $filter === $slug ? ' class="on"' : '' ?>><?= e($label) ?></a><?php endforeach; ?>
  </nav>

  <?php if (!$rows): ?><p class="hint">Nothing here yet.</p><?php else: ?>
  <table class="audit">
    <thead><tr><th>When</th><th>User</th><th>What</th><th>Address</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr<?= $r['bad'] ? ' class="bad"' : '' ?>>
        <td class="when"><?= e($local((string) $r['at'], 'j M Y, H:i:s')) ?></td>
        <td class="who"><?= e($r['username'] ?? ($r['user_id'] ? '#' . $r['user_id'] : '')) ?></td>
        <td class="what"><?= nl2br(e($r['text']), false) ?></td>
        <td class="ip"><?= e($r['ip'] === 'cli' ? 'the server' : (string) $r['ip']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>

  <?php if ($pages > 1): ?>
    <nav class="pager">
      <?php if ($page > 1): ?><a href="<?= e($here . ($page > 2 ? '/' . ($page - 1) : '')) ?>">← Newer</a><?php endif; ?>
      <span>Page <?= $page ?> of <?= $pages ?></span>
      <?php if ($page < $pages): ?><a href="<?= e("$here/" . ($page + 1)) ?>">Older →</a><?php endif; ?>
    </nav>
  <?php endif; ?>
</div>
