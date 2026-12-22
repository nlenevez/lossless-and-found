<?php
use function Laf\Http\e;
/** @var list<array> $rows from Library::trackRows; $player matching objects; $editable playlist edit mode */
$fmt = static fn (int $s) => $s >= 3600 ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60) : sprintf('%d:%02d', intdiv($s, 60), $s % 60);
$editable ??= false;
?>
<table class="tracks" id="tracks"<?= $editable ? ' data-editable="1"' : '' ?>>
  <thead><tr><th class="acts"></th><th class="chk"><input type="checkbox" id="checkall" aria-label="Select all"></th><th class="num">#</th><th>Song</th><th>Artist</th><th>Album</th><th class="dur" aria-label="Duration">◷</th><?= $editable ? '<th class="edit"></th>' : '' ?></tr></thead>
  <tbody>
  <?php foreach ($rows as $i => $t): ?>
    <tr data-i="<?= $i ?>" data-id="<?= (int) $t['id'] ?>"<?= $editable ? ' draggable="true"' : '' ?>>
      <td class="acts"><button data-act="star-track"<?= $t['starred_at'] ? ' class="on"' : '' ?> aria-label="Star" title="Star / unstar"><?= $t['starred_at'] ? '★' : '☆' ?></button><button data-act="play" aria-label="Play" title="Play">▶</button><button data-act="add" aria-label="Add to queue" title="Add to end of play queue">✚</button><button data-act="next" aria-label="Play next" title="Play next, after the current song">➜</button></td>
      <td class="chk"><input type="checkbox" aria-label="Select"></td>
      <td class="num"><?= $i + 1 ?></td>
      <td class="song"><?= e($t['title']) ?></td>
      <td><?= e($t['artist'] ?? '') ?></td>
      <td><a href="/<?= e($t['url_path']) ?>"><?= e($t['album'] ?? $t['folder_name']) ?></a></td>
      <td class="dur"><?= e($fmt((int) $t['duration_s'])) ?></td>
      <?php if ($editable): ?><td class="edit"><button data-act="pl-remove" aria-label="Remove from playlist" title="Remove">✕</button><span class="grip" title="Drag to reorder">⠿</span></td><?php endif; ?>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
<?php require __DIR__ . '/_selection.php'; ?>
<script type="application/json" id="pagetracks"><?= json_encode($player, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?></script>
