<?php
declare(strict_types=1);

namespace Laf\Scan;

use Laf\Config;
use Laf\Db;
use Laf\Settings;
use Laf\Slug;

/**
 * Incremental library scanner. Safety rules:
 *  - every music folder must pass Preflight or nothing is written;
 *  - nothing is ever deleted: gone items are marked missing (reversible: they are
 *    un-marked when they come back). There is no limit on how many: renaming folders
 *    or fixing file names is routine. The only refusal is a
 *    library that isn't there at all, which is Preflight's job.
 * One transaction per music folder; --dry-run always rolls back.
 */
final class Scanner
{
    private TagReader $tags;
    private Covers $covers;
    /** @var callable(string):void */
    private $log;

    private array $stats = ['folders_seen' => 0, 'folders_changed' => 0, 'tracks_added' => 0,
        'tracks_changed' => 0, 'tracks_missing' => 0, 'covers_generated' => 0, 'albums_without_art' => 0, 'health_issues' => 0];

    // Per music-folder working state.
    private array $folders = [];      // rel path => row
    private array $children = [];     // folder id => list of child names (present)
    private array $seenFolder = [];   // folder id => true
    private array $changed = [];      // folder id => true (listed and diffed this run)
    private array $missingTracks = []; // track ids to mark missing
    private array $created = [];      // folder id => true (new this run)
    private array $pending = [];      // changed folder ids not yet derived/committed
    private array $extraArt = [];     // folder id => list of image files that aren't the front cover / artist image
    private int $checkpoints = 0;
    private string $root = '';
    private array $mf = [];

    public function __construct(
        private bool $dryRun = false,
        private bool $verify = false,
        ?callable $log = null,
        private bool $rederive = false,
    ) {
        $this->log = $log ?? static function (string $m): void { echo $m, "\n"; };
        $this->tags = new TagReader();
        $this->covers = new Covers();
    }

    /** @return int exit code: 0 ok, 2 preflight abort, 1 error */
    public function run(): int
    {
        $lockFile = Config::varDir('scan.lock');
        @mkdir(dirname($lockFile), 0755, true);
        $lock = fopen($lockFile, 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            ($this->log)('another scan is running; this one will follow it');
            if (!$this->dryRun) {
                @touch(Config::varDir('scan.request'));
            }
            return 0;
        }
        if (!$this->dryRun) {
            @unlink(Config::varDir('scan.request'));   // a request from here on needs another scan
        }

        $redo = Settings::rederiveToken();
        $this->rederive = $this->rederive || $redo !== null;
        // One alert when scans start failing, not one an hour until it is fixed.
        $failing = Db::value("SELECT outcome FROM scan_run WHERE mode <> 'dry_run' ORDER BY id DESC LIMIT 1");
        // We hold the lock, so any run still marked 'running' was killed.
        Db::run("UPDATE scan_run SET outcome = 'failed', finished_at = ?, error = 'interrupted (process ended without finishing)' WHERE outcome = 'running'", [Db::now()]);
        $mode = $this->dryRun ? 'dry_run' : ($this->verify ? 'verify' : 'incremental');
        $runId = Db::insert('INSERT INTO scan_run (started_at, mode) VALUES (?, ?)', [Db::now(), $mode]);
        $t0 = microtime(true);
        $outcome = 'ok';
        $preflights = [];
        $exit = 0;
        $error = null;

        $scanned = [];   // music folder id => scanned OK this run
        try {
            if (($lost = $this->covers->findLost()) > 0) {
                ($this->log)("covers: files missing for $lost, making them again");
            }
            foreach (Db::all('SELECT * FROM music_folder WHERE enabled = 1 ORDER BY sort_order') as $mf) {
                $pf = Preflight::check($mf);
                $preflights[$mf['name']] = $pf;
                foreach ($pf['checks'] as $c) {
                    ($this->log)(sprintf('preflight %s: %-20s %s  %s', $mf['name'], $c['check'], $c['ok'] ? 'ok  ' : 'FAIL', $c['detail']));
                }
                if (!$pf['ok']) {
                    $outcome = 'aborted_preflight';
                    $exit = 2;
                    if ($failing !== 'aborted_preflight' && !$this->dryRun) {
                        $failed = array_filter($pf['checks'], static fn (array $c): bool => !$c['ok']);
                        Alerts::record("Library \u{201C}{$mf['name']}\u{201D} was not scanned", implode('. ', array_column($failed, 'detail'))
                            . '. Nothing in it was changed. Check that it is mounted.');
                    }
                    continue;   // never scan a folder that failed; others may still be scanned
                }
                $this->scanMusicFolder($mf, $pf['top_count']);
                $scanned[(int) $mf['id']] = true;
            }
            $this->buildTagIndexes($scanned);
        } catch (\Throwable $e) {
            $outcome = 'failed';
            $exit = 1;
            $error = mb_substr($e->getMessage(), 0, 1000);
            ($this->log)('scan failed: ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
            if ($failing !== 'failed' && !$this->dryRun) {
                Alerts::record('Scan failed', $error);
            }
        }

        if ($redo !== null && $outcome === 'ok' && !$this->dryRun) {
            Settings::rederived($redo);
        }
        $this->stats['covers_generated'] = $this->covers->generated;
        Db::run('UPDATE scan_run SET finished_at = ?, outcome = ?, preflight_json = ?, folders_seen = ?, folders_changed = ?, tracks_added = ?, tracks_changed = ?, tracks_missing = ?, covers_generated = ?, albums_without_art = ?, health_issues = ?, error = ? WHERE id = ?', [
            Db::now(), $outcome, json_encode($preflights), $this->stats['folders_seen'], $this->stats['folders_changed'],
            $this->stats['tracks_added'], $this->stats['tracks_changed'], $this->stats['tracks_missing'],
            $this->stats['covers_generated'], $this->stats['albums_without_art'], $this->stats['health_issues'], $error, $runId,
        ]);
        ($this->log)(sprintf('scan %s (%s) in %.1fs: folders %d seen / %d changed, tracks +%d ~%d missing %d, covers %d, albums without art %d, health issues %d',
            $outcome, $mode, microtime(true) - $t0, $this->stats['folders_seen'], $this->stats['folders_changed'],
            $this->stats['tracks_added'], $this->stats['tracks_changed'], $this->stats['tracks_missing'],
            $this->stats['covers_generated'], $this->stats['albums_without_art'], $this->stats['health_issues']));
        flock($lock, LOCK_UN);
        return $exit;
    }

    private function scanMusicFolder(array $mf, int $topCount): void
    {
        $this->mf = $mf;
        $this->root = rtrim((string) $mf['path'], '/');
        $this->folders = $this->children = $this->seenFolder = $this->changed = $this->missingTracks = $this->created = $this->pending = [];
        $this->checkpoints = 0;
        $mfId = (int) $mf['id'];

        foreach (Db::all('SELECT id, parent_id, path, name, slug, url_path, mtime, present, own_cover_id, artist_image_id FROM folder WHERE music_folder_id = ?', [$mfId]) as $row) {
            $this->folders[$row['path']] = $row;
            if ($row['parent_id'] !== null && $row['present']) {
                $this->children[(int) $row['parent_id']][] = $row['name'];
            }
        }

        // Transactions:
        //  - additions and updates are committed after each top-level (artist) folder, so a
        //    failure late in a long scan keeps everything before it, and the next run resumes
        //    (committed folders are unchanged, so they're skipped);
        //  - marking anything missing happens only at the end, after the whole walk succeeded
        //    (a read error part-way throws, so nothing is marked);
        //  - --dry-run uses one transaction and always rolls back.
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            $this->walk('', null);
            $this->detectRenames();

            // Folders not seen are gone: mark them, and every present track in them.
            $goneFolders = [];
            foreach ($this->folders as $row) {
                if ($row['present'] && !isset($this->seenFolder[(int) $row['id']])) {
                    $goneFolders[] = (int) $row['id'];
                }
            }
            foreach (array_chunk($goneFolders, 500) as $chunk) {
                $in = implode(',', array_fill(0, count($chunk), '?'));
                foreach (Db::all("SELECT id FROM track WHERE present = 1 AND folder_id IN ($in)", $chunk) as $t) {
                    $this->missingTracks[(int) $t['id']] = true;
                }
            }

            $missing = count($this->missingTracks);
            $now = Db::now();
            foreach (array_chunk(array_keys($this->missingTracks), 500) as $chunk) {
                $in = implode(',', array_fill(0, count($chunk), '?'));
                Db::run("UPDATE track SET present = 0, missing_since = ? WHERE id IN ($in)", array_merge([$now], $chunk));
            }
            foreach (array_chunk($goneFolders, 500) as $chunk) {
                $in = implode(',', array_fill(0, count($chunk), '?'));
                Db::run("UPDATE folder SET present = 0, missing_since = ? WHERE id IN ($in)", array_merge([$now], $chunk));
            }
            $this->stats['tracks_missing'] += $missing;

            // --rederive: rebuild albums and health for every folder from the DB (no file reads),
            // e.g. after changing collection_folders or the health rules.
            if ($this->rederive) {
                foreach (Db::all('SELECT id FROM folder WHERE music_folder_id = ? AND present = 1 AND track_count > 0', [$mfId]) as $r) {
                    $this->pending[(int) $r['id']] = true;
                }
                foreach (Db::all('SELECT t.id, t.filename, t.disc_no, t.track_no, t.sort_key FROM track t JOIN folder f ON f.id = t.folder_id WHERE f.music_folder_id = ?', [$mfId]) as $t) {
                    $k = PathInfo::sortKey((string) $t['filename'], $t['disc_no'] === null ? null : (int) $t['disc_no'], $t['track_no'] === null ? null : (int) $t['track_no']);
                    if ($k !== (int) $t['sort_key']) {
                        Db::run('UPDATE track SET sort_key = ? WHERE id = ?', [$k, $t['id']]);
                    }
                }
            }
            // Always rebuilt (cheap, idempotent): also repairs whatever an interrupted run left.
            $this->derivePending();
            // Additional libraries: the tag index is built after the run, once per library
            // (a library may span several music folders): see run().
            if (($mf['kind'] ?? 'main') !== 'extra') {
                Derive::artists();
                $this->stats['health_issues'] += Health::library($mfId);
                $this->stats['albums_without_art'] += (int) Db::value('SELECT COUNT(*) FROM album a JOIN folder f ON f.id = a.folder_id WHERE f.music_folder_id = ? AND f.present = 1 AND a.cover_id IS NULL', [$mfId]);
            }

            if ($this->dryRun) {
                $pdo->rollBack();
                ($this->log)("dry run: rolled back");
            } else {
                Db::run('UPDATE music_folder SET last_good_top_count = ?, last_good_scan_at = ? WHERE id = ?', [$topCount, $now, $mfId]);
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Tag indexes of additional libraries, each over all its music folders, only when every
     * one of them scanned OK this run (else the old index stays). Not in dry runs.
     */
    private function buildTagIndexes(array $scanned): void
    {
        if ($this->dryRun) {
            return;
        }
        foreach (\Laf\Libraries::all() as $lib) {
            if ($lib['kind'] !== 'extra') {
                continue;
            }
            if (array_diff($lib['mf_ids'], array_keys($scanned))) {
                ($this->log)("{$lib['name']}: tag index not rebuilt (not every folder scanned OK)");
                continue;
            }
            Db::tx(function () use ($lib): void {
                $this->stats['albums_without_art'] += LibIndex::build($lib, $this->covers, $this->tags, $this->rederive);
            });
            ($this->log)(sprintf('%s: tag index %d artists, %d albums', $lib['name'],
                Db::value('SELECT COUNT(*) FROM lib_artist WHERE music_folder_id = ? AND album_count > 0', [$lib['id']]),
                Db::value('SELECT COUNT(*) FROM lib_album WHERE music_folder_id = ? AND song_count > 0', [$lib['id']])));
        }
    }

    /** Covers, albums and health for folders changed since the last checkpoint. */
    private function derivePending(): void
    {
        $mfId = (int) $this->mf['id'];
        Derive::covers($mfId);
        if ($this->pending && ($this->mf['kind'] ?? 'main') === 'extra') {
            // Additional libraries: no folder albums, no health checks (LibIndex at the end).
            $this->pending = [];
            $this->extraArt = [];
        }
        if ($this->pending) {
            $ids = array_keys($this->pending);
            Derive::albums($mfId, $ids);
            $this->stats['health_issues'] += Health::check($mfId, $ids, $this->root, $this->extraArt);
            $this->pending = [];
            $this->extraArt = [];
        }
    }

    /** After each top-level folder: derive and commit what's been added so far (not in dry runs). */
    private function checkpoint(): void
    {
        if ($this->dryRun || !$this->pending) {
            return;
        }
        $this->derivePending();
        $pdo = Db::pdo();
        $pdo->commit();
        $pdo->beginTransaction();
        if (++$this->checkpoints % 50 === 0) {
            ($this->log)(sprintf('progress: %d folders, +%d tracks, %d covers, %d MB',
                $this->stats['folders_seen'], $this->stats['tracks_added'], $this->covers->generated, memory_get_usage(true) >> 20));
        }
    }

    /** Recursive walk. Unchanged directories (same mtime) reuse their known children. */
    private function walk(string $rel, ?array $parent): void
    {
        $abs = $rel === '' ? $this->root : "$this->root/$rel";
        $st = @stat($abs);
        if ($st === false) {
            throw new \RuntimeException("cannot stat directory: $abs");
        }
        $mtime = (int) $st['mtime'];
        $row = $this->folders[$rel] ?? null;
        $isChanged = $this->verify || $row === null || (int) $row['mtime'] !== $mtime || !$row['present']
            || isset($this->covers->lost[(int) $row['own_cover_id']]) || isset($this->covers->lost[(int) $row['artist_image_id']]);

        $listing = null;
        if (!$isChanged) {
            $subdirs = $this->children[(int) $row['id']] ?? [];
            // Same mtime but a remembered subfolder is gone (e.g. deleted within the same
            // second as the last scan): re-list instead of trusting the cache. An unmounted
            // library never gets here; preflight already refused it.
            foreach ($subdirs as $d) {
                if (!is_dir("$abs/$d")) {
                    $isChanged = true;
                    break;
                }
            }
        }
        if ($isChanged) {
            $listing = Walker::list($abs);
            $subdirs = $listing['dirs'];
        }

        // A changed folder's mtime is recorded only after its whole subtree is done (below),
        // so a scan interrupted inside it leaves it 'changed' and the next run re-lists it.
        if ($row === null) {
            $row = $this->createFolder($rel, $parent, 0);
        } elseif ($isChanged) {
            Db::run('UPDATE folder SET present = 1, missing_since = NULL, scanned_at = ? WHERE id = ?', [Db::now(), $row['id']]);
            if (!$row['present']) {
                Db::run('UPDATE track SET present = 1, missing_since = NULL WHERE folder_id = ? AND missing_since IS NOT NULL', [$row['id']]);
            }
        }
        $id = (int) $row['id'];
        $this->seenFolder[$id] = true;
        $this->stats['folders_seen']++;

        if ($isChanged) {
            $this->changed[$id] = true;
            $this->pending[$id] = true;
            $this->stats['folders_changed']++;
            $this->processFiles($row, $rel, $listing);
        }

        sort($subdirs, SORT_STRING);
        foreach ($subdirs as $d) {
            $this->walk($rel === '' ? $d : "$rel/$d", $row);
            if ($rel === '') {
                $this->checkpoint();
            }
        }
        if ($isChanged) {
            Db::run('UPDATE folder SET mtime = ? WHERE id = ?', [$mtime, $id]);
        }
    }

    /** @return array<string, true> addresses at / that belong to other main libraries */
    private static function librarySlugs(): array
    {
        return array_fill_keys(array_column(Db::all("SELECT slug FROM music_folder WHERE slug <> '' AND kind = 'main'"), 'slug'), true);
    }

    private function createFolder(string $rel, ?array $parent, int $mtime): array
    {
        $mfId = (int) $this->mf['id'];
        $name = $rel === '' ? (string) $this->mf['name'] : basename($rel);
        if ($parent === null) {
            $slug = '';
            // Additional libraries are browsed by tags under /lib/<slug>/; their folders sit
            // below that, so they can never collide with a main-library URL.
            $urlPath = ($this->mf['kind'] ?? 'main') === 'extra' ? \Laf\Libraries::folderRoot($mfId) : (string) $this->mf['slug'];
        } else {
            $taken = array_flip(array_column(Db::all('SELECT slug FROM folder WHERE parent_id = ?', [$parent['id']]), 'slug'));
            $topLevel = $parent['path'] === '' && $this->mf['slug'] === '';
            $taken += $topLevel ? self::librarySlugs() : [];
            $slug = Slug::unique(Slug::make($name), $taken, $topLevel);
            $urlPath = ltrim(($parent['url_path'] === '' ? '' : $parent['url_path'] . '/') . $slug, '/');
        }
        $now = Db::now();
        $id = Db::insert('INSERT INTO folder (music_folder_id, parent_id, path, path_hash, name, sort_name, slug, url_path, url_hash, mtime, created_at, scanned_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)', [
            $mfId, $parent['id'] ?? null, $rel, sha1("$mfId:$rel", true), $name, Slug::sortName($name), $slug, $urlPath, sha1($urlPath, true), $mtime, $now, $now,
        ]);
        $row = ['id' => $id, 'parent_id' => $parent['id'] ?? null, 'path' => $rel, 'name' => $name, 'slug' => $slug, 'url_path' => $urlPath,
            'mtime' => $mtime, 'present' => 1, 'own_cover_id' => null, 'artist_image_id' => null];
        $this->folders[$rel] = $row;
        $this->created[$id] = true;
        return $row;
    }

    /**
     * A folder that vanished and one that appeared in the same run, holding the
     * same audio files (names + sizes), is a rename. Keep the old row and its
     * track IDs (so stars, playlists and play history survive), move it to the
     * new path, and remember the old URL for a 301. Folders without tracks of
     * their own (artist folders) match when all their child folders matched.
     */
    private function detectRenames(): void
    {
        $gone = [];
        foreach ($this->folders as $row) {
            $id = (int) $row['id'];
            if ($row['present'] && !isset($this->seenFolder[$id]) && !isset($this->created[$id])) {
                $gone[$id] = $row;
            }
        }
        if (!$gone || !$this->created) {
            return;
        }
        $print = static function (int $fid, bool $presentOnly): ?string {
            $rows = Db::all('SELECT filename, size FROM track WHERE folder_id = ?' . ($presentOnly ? ' AND present = 1' : '') . ' ORDER BY filename', [$fid]);
            return $rows ? sha1(json_encode($rows)) : null;
        };
        $goneByPrint = [];
        foreach ($gone as $gid => $g) {
            if (($fp = $print($gid, true)) !== null) {
                $goneByPrint[$fp][] = $gid;
            }
        }
        $pairs = [];   // new id => old id
        foreach (array_keys($this->created) as $nid) {
            $fp = $print($nid, false);
            if ($fp !== null && !empty($goneByPrint[$fp])) {
                $pairs[$nid] = array_shift($goneByPrint[$fp]);
            }
        }
        // Track-less folders whose children all matched into the same old parent.
        $byIdOld = [];
        foreach ($gone as $gid => $g) {
            $byIdOld[$gid] = $g;
        }
        $changedPass = true;
        while ($changedPass) {
            $changedPass = false;
            foreach (array_keys($this->created) as $nid) {
                if (isset($pairs[$nid]) || $print($nid, false) !== null) {
                    continue;
                }
                $kids = array_column(Db::all('SELECT id FROM folder WHERE parent_id = ?', [$nid]), 'id');
                if (!$kids) {
                    continue;
                }
                $oldParents = [];
                foreach ($kids as $k) {
                    $old = $pairs[(int) $k] ?? null;
                    $oldParents[] = $old !== null ? ($byIdOld[$old]['parent_id'] ?? null) : null;
                }
                $op = array_unique($oldParents);
                if (count($op) === 1 && $op[0] !== null && isset($gone[(int) $op[0]]) && !in_array((int) $op[0], $pairs, true)) {
                    $pairs[$nid] = (int) $op[0];
                    $changedPass = true;
                }
            }
        }
        if (!$pairs) {
            return;
        }

        // Deepest first: a child pair moves its kept row out from under the old parent
        // before that parent is re-pointed, so sibling slugs never collide.
        $depth = static fn (int $nid) => substr_count((string) Db::value('SELECT path FROM folder WHERE id = ?', [$nid]), '/');
        uksort($pairs, static fn ($a, $b) => $depth($b) <=> $depth($a));
        $now = Db::now();
        foreach ($pairs as $nid => $gid) {
            $n = Db::one('SELECT * FROM folder WHERE id = ?', [$nid]);
            $g = $gone[$gid];
            // Tracks: keep old rows, drop the fresh duplicates.
            Db::run('DELETE FROM health_issue WHERE folder_id = ?', [$nid]);
            Db::run('DELETE FROM track WHERE folder_id = ?', [$nid]);
            Db::run('UPDATE track SET present = 1, missing_since = NULL WHERE folder_id = ?', [$gid]);
            Db::run('UPDATE folder SET parent_id = ? WHERE parent_id = ?', [$gid, $nid]);
            Db::run('DELETE FROM folder WHERE id = ?', [$nid]);
            // Slug: recompute among the new siblings.
            $taken = array_flip(array_column(Db::all('SELECT slug FROM folder WHERE parent_id <=> ? AND id <> ?', [$n['parent_id'], $gid]), 'slug'));
            $parentRow = $n['parent_id'] !== null ? Db::one('SELECT path, url_path FROM folder WHERE id = ?', [$n['parent_id']]) : null;
            $topLevel = $parentRow !== null && $parentRow['path'] === '' && $this->mf['slug'] === '';
            $taken += $topLevel ? self::librarySlugs() : [];
            $slug = Slug::unique(Slug::make((string) $n['name']), $taken, $topLevel);
            $url = ltrim((($parentRow['url_path'] ?? '') === '' ? '' : $parentRow['url_path'] . '/') . $slug, '/');
            Db::run('UPDATE folder SET parent_id = ?, path = ?, path_hash = ?, name = ?, sort_name = ?, slug = ?, url_path = ?, url_hash = ?, mtime = ?,
                     own_cover_id = ?, artist_image_id = ?, track_count = ?, present = 1, missing_since = NULL, scanned_at = ? WHERE id = ?', [
                $n['parent_id'], $n['path'], $n['path_hash'], $n['name'], $n['sort_name'], $slug, $url, sha1($url, true), $n['mtime'],
                $n['own_cover_id'], $n['artist_image_id'], $n['track_count'], $now, $gid,
            ]);
            if ($g['url_path'] !== $url) {
                Db::run('INSERT INTO folder_slug_old (url_hash, url_path, folder_id, retired_at) VALUES (?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE folder_id = VALUES(folder_id), retired_at = VALUES(retired_at)',
                    [sha1((string) $g['url_path'], true), $g['url_path'], $gid, $now]);
                // A folder that once lived at the new URL must not keep redirecting it away.
                Db::run('DELETE FROM folder_slug_old WHERE url_hash = ?', [sha1($url, true)]);
            }
            // Bookkeeping: the old id is now the seen, changed folder.
            unset($this->created[$nid], $this->changed[$nid], $this->seenFolder[$nid]);
            $this->seenFolder[$gid] = true;
            $this->changed[$gid] = true;
            $this->pending[$gid] = true;
            unset($this->pending[$nid]);
            $this->stats['tracks_added'] -= (int) $n['track_count'];
            $this->stats['folders_renamed'] = ($this->stats['folders_renamed'] ?? 0) + 1;
            ($this->log)("rename: {$g['path']} -> {$n['path']}");
        }
    }

    /** Diff a changed folder's audio files against the DB and pick its own cover and artist image. */
    private function processFiles(array $folder, string $rel, array $listing): void
    {
        $fid = (int) $folder['id'];
        $mfId = (int) $this->mf['id'];
        $existing = [];
        foreach (Db::all('SELECT id, filename, size, mtime, present, has_embedded_art FROM track WHERE folder_id = ?', [$fid]) as $t) {
            $existing[$t['filename']] = $t;
        }

        $embedded = null;   // [relPath, bytes, mtime] of first track with embedded art
        $wantEmbedded = Covers::pickAlbumImage($listing['images']) === null;
        $count = 0;
        foreach ($listing['audio'] as $file => $st) {
            $count++;
            $relFile = $rel === '' ? $file : "$rel/$file";
            $old = $existing[$file] ?? null;
            unset($existing[$file]);
            $same = $old && (int) $old['size'] === $st['size'] && (int) $old['mtime'] === $st['mtime'];
            if ($same) {
                if (!$old['present']) {
                    Db::run('UPDATE track SET present = 1, missing_since = NULL WHERE id = ?', [$old['id']]);
                }
                if ($wantEmbedded && $embedded === null && $old['has_embedded_art']) {
                    $pic = $this->tags->read("$this->root/$relFile")['picture'];
                    if ($pic !== null) {
                        $embedded = [$relFile, $pic, $st['mtime']];
                    }
                }
                continue;
            }
            $r = $this->tags->read("$this->root/$relFile");
            if ($wantEmbedded && $embedded === null && $r['picture'] !== null) {
                $embedded = [$relFile, $r['picture'], $st['mtime']];
            }
            $this->upsertTrack($fid, $file, $st, $r, $old);
        }
        // Files gone from a changed folder.
        foreach ($existing as $t) {
            if ($t['present']) {
                $this->missingTracks[(int) $t['id']] = true;
            }
        }

        $own = null;
        $img = $a = null;
        if (($img = Covers::pickAlbumImage($listing['images'])) !== null) {
            $own = $this->covers->fromFile($mfId, "$this->root/" . ($rel === '' ? $img : "$rel/$img"), $rel === '' ? $img : "$rel/$img", $listing['images'][$img]);
        } elseif ($embedded !== null) {
            $own = $this->covers->fromBytes($mfId, $embedded[0], $embedded[1], $embedded[2]);
        }
        $artistImg = null;
        if (($a = Covers::pickArtistImage($listing['images'])) !== null) {
            $artistImg = $this->covers->fromFile($mfId, "$this->root/" . ($rel === '' ? $a : "$rel/$a"), $rel === '' ? $a : "$rel/$a", $listing['images'][$a]);
        }
        Db::run('UPDATE folder SET own_cover_id = ?, artist_image_id = ?, track_count = ? WHERE id = ?', [$own, $artistImg, $count, $fid]);
        // Only the front cover is kept: any other image here is extra artwork.
        $keep = array_filter([$img ?? null, $a ?? null]);
        $this->extraArt[$fid] = array_values(array_diff(array_keys($listing['images']), $keep));
    }

    private function upsertTrack(int $fid, string $file, array $st, array $r, ?array $old): void
    {
        $cols = $r['cols'];
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $cols['title'] ??= pathinfo($file, PATHINFO_FILENAME);
        $cols['title'] = mb_substr((string) $cols['title'], 0, 500);
        foreach (['artist', 'album_artist', 'album', 'composer', 'artist_sort', 'album_sort', 'title_sort'] as $k) {
            if ($cols[$k] !== null) {
                $cols[$k] = mb_substr($cols[$k], 0, 500);
            }
        }
        $raw = $r['raw'];
        if ($r['error'] !== null) {
            $raw['_getid3_error'] = $r['error'];
        }
        $json = json_encode($raw, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $data = $cols + [
            'size' => $st['size'], 'mtime' => $st['mtime'], 'suffix' => $ext,
            'content_type' => Walker::AUDIO[$ext] ?? 'application/octet-stream', 'tags_json' => $json,
            'sort_key' => PathInfo::sortKey($file, $cols['disc_no'], $cols['track_no']),
        ];
        if ($old) {
            $set = implode(', ', array_map(static fn ($k) => "`$k` = ?", array_keys($data)));
            Db::run("UPDATE track SET $set, present = 1, missing_since = NULL WHERE id = ?", array_merge(array_values($data), [$old['id']]));
            $this->stats['tracks_changed']++;
        } else {
            $data['folder_id'] = $fid;
            $data['filename'] = $file;
            $data['created_at'] = Db::now();
            $keys = implode(', ', array_map(static fn ($k) => "`$k`", array_keys($data)));
            $qs = implode(', ', array_fill(0, count($data), '?'));
            Db::run("INSERT INTO track ($keys) VALUES ($qs)", array_values($data));
            $this->stats['tracks_added']++;
        }
    }
}
