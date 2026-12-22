<?php use function Laf\Http\e; $fmt = static fn (int $s) => $s >= 3600 ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60) : sprintf('%d:%02d', intdiv($s, 60), $s % 60); ?>
<div class="fhead" data-playlist="<?= (int) $p['id'] ?>" data-share-kind="playlist" data-share-id="<?= (int) $p['id'] ?>">
  <div>
    <div class="crumbs"><span class="gl">♫ </span><a href="/playlists">Playlists</a></div>
    <h1 class="fname"><span id="plname"><?= e($p['name']) ?></span>
      <?php if ($rows): ?><button class="bigplay" data-act="play-all" aria-label="Play playlist" title="Play playlist">▶</button><?php endif; ?></h1>
    <div class="meta"><span><?= count($rows) ?> songs</span><span class="gl"> • </span><span><?= e($fmt(array_sum(array_column($rows, 'duration_s')))) ?></span><span class="gl"> • </span><span><?= $p['visibility'] === 'shared' ? 'Shared' : 'Private' ?></span><span class="gl"> • </span><span>by <?= e($p['owner']) ?></span></div>
    <?php if ($p['comment']): ?><p class="hint"><?= e($p['comment']) ?></p><?php endif; ?>
    <div class="actions">
      <button data-act="shuffle">Shuffle</button> <span class="gl">│</span> <button data-act="add-all">Add</button> <span class="gl">│</span> <button data-act="pl-copy">Copy</button><?php if ($canShare && $rows): ?> <span class="gl">│</span> <button data-act="share-link">Share link</button><?php endif; ?>
      <?php if ($canEdit): ?> <span class="gl">│</span> <button data-act="pl-rename">Rename</button> <span class="gl">│</span> <button data-act="pl-visibility" data-visibility="<?= e($p['visibility']) ?>"><?= $p['visibility'] === 'shared' ? 'Make private' : 'Share' ?></button> <span class="gl">│</span> <button data-act="pl-delete">Delete</button><?php endif; ?>
    </div>
  </div>
</div>
<?php if ($rows): $editable = $canEdit; require __DIR__ . '/_track_table.php'; else: ?>
  <p class="hint">This playlist is empty. Select songs anywhere and use “Selected songs… → Add to playlist”.</p>
<?php endif; ?>
