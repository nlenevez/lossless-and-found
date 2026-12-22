<?php use function Laf\Http\e; ?>
<h1 class="ph"><span class="ico gl">🎧</span> Playing</h1>
<?php if (!$rows): ?><p class="hint">Nobody is playing anything right now.</p><?php endif; ?>
<div class="playing">
  <?php foreach ($rows as $r): ?>
    <a class="nowrow" href="/<?= e($r['url_path']) ?>">
      <?php if ($r['sha1']): ?><img src="/cover/<?= e($r['sha1']) ?>/80" alt=""><?php endif; ?>
      <span><strong><?= e($r['title']) ?></strong><br><span class="hint"><?= e($r['artist'] ?? '') ?> — <?= e($r['album'] ?? '') ?></span></span>
      <span class="hint who"><?= e($r['username']) ?> · <?= e($r['client']) ?> · <?= e(gmdate('H:i', strtotime($r['started_at'] . ' UTC'))) ?> UTC</span>
    </a>
  <?php endforeach; ?>
</div>
