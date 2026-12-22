<?php
declare(strict_types=1);

namespace Laf\Api;

use Laf\Db;
use Laf\Media\Plays;

/** Playlists, stars and ratings, scrobbling, bookmarks, play queue. */
final class Social
{
    // --- Playlists ---------------------------------------------------------

    private static function playlistRow(int $id): ?array
    {
        $row = Db::one('SELECT p.*, u.username AS owner FROM playlist p JOIN user u ON u.id = p.owner_id WHERE p.id = ?', [$id]);
        if (!$row || ((int) $row['owner_id'] !== Lib::$uid && $row['visibility'] !== 'shared' && !Lib::admin())) {
            return null;
        }
        return $row;
    }

    private static function editable(array $p): bool
    {
        return (int) $p['owner_id'] === Lib::$uid || Lib::admin();
    }

    private static function playlistEntry(array $p): array
    {
        $cover = Db::value('SELECT f.cover_id FROM playlist_track pt JOIN track t ON t.id = pt.track_id JOIN folder f ON f.id = t.folder_id
                            WHERE pt.playlist_id = ? AND f.cover_id IS NOT NULL AND ' . Lib::songVisible() . ' ORDER BY pt.position LIMIT 1', [$p['id']]);
        // Counts of what this API user gets: playlists are shared across libraries, but
        // songs from additional libraries (and missing files) are not in the API.
        $agg = Db::one('SELECT COUNT(*) n, COALESCE(SUM(t.duration_s), 0) d FROM playlist_track pt JOIN track t ON t.id = pt.track_id JOIN folder f ON f.id = t.folder_id
                        WHERE pt.playlist_id = ? AND ' . Lib::songVisible(), [$p['id']]);
        return [
            'id' => (string) $p['id'],
            'name' => (string) $p['name'],
            'comment' => (string) ($p['comment'] ?? ''),
            'owner' => (string) $p['owner'],
            'public' => $p['visibility'] === 'shared',
            'songCount' => (int) $agg['n'],
            'duration' => (int) $agg['d'],
            'created' => Lib::date($p['created_at']),
            'changed' => Lib::date($p['changed_at']),
            'coverArt' => Lib::coverId($cover),
            'readonly' => !self::editable($p),
        ];
    }

    public static function playlists(Request $r): array
    {
        $name = $r->get('username');
        if ($name !== null && strcasecmp($name, (string) Lib::$user['username']) !== 0) {
            if (!Lib::admin()) {
                throw ApiError::notAuthorised();
            }
            $rows = Db::all('SELECT p.*, u.username AS owner FROM playlist p JOIN user u ON u.id = p.owner_id WHERE u.username = ? ORDER BY p.name', [$name]);
        } else {
            $rows = Db::all("SELECT p.*, u.username AS owner FROM playlist p JOIN user u ON u.id = p.owner_id WHERE p.owner_id = ? OR p.visibility = 'shared' ORDER BY p.name", [Lib::$uid]);
        }
        return ['playlists' => ['playlist' => array_map([self::class, 'playlistEntry'], $rows)]];
    }

    private static function full(array $p): array
    {
        $ids = array_column(Db::all('SELECT track_id FROM playlist_track WHERE playlist_id = ? ORDER BY position', [$p['id']]), 'track_id');
        return self::playlistEntry($p) + ['entry' => Lib::songsByIds($ids)];
    }

    public static function playlist(Request $r): array
    {
        $p = ($id = Lib::parseNum($r->require('id'))) !== null ? self::playlistRow($id) : null;
        if (!$p) {
            throw ApiError::notFound('Playlist not found');
        }
        return ['playlist' => self::full($p)];
    }

    /** Only tracks this user can see go into a playlist. @return list<int> */
    private static function visibleTrackIds(array $raw): array
    {
        return array_map(static fn ($s) => (int) $s['id'], Lib::songsByIds(array_filter(array_map([Lib::class, 'parseNum'], $raw), static fn ($v) => $v !== null)));
    }

    private static function writeTracks(int $playlistId, array $trackIds): void
    {
        Db::tx(static function () use ($playlistId, $trackIds): void {
            Db::run('DELETE FROM playlist_track WHERE playlist_id = ?', [$playlistId]);
            foreach (array_chunk(array_values($trackIds), 500, true) as $chunk) {
                $vals = [];
                $params = [];
                foreach ($chunk as $pos => $tid) {
                    $vals[] = '(?, ?, ?)';
                    array_push($params, $playlistId, $pos, $tid);
                }
                Db::run('INSERT INTO playlist_track (playlist_id, position, track_id) VALUES ' . implode(',', $vals), $params);
            }
            Db::run('UPDATE playlist p SET track_count = (SELECT COUNT(*) FROM playlist_track WHERE playlist_id = p.id),
                       duration_s = (SELECT COALESCE(SUM(t.duration_s), 0) FROM playlist_track pt JOIN track t ON t.id = pt.track_id WHERE pt.playlist_id = p.id),
                       changed_at = ? WHERE p.id = ?', [Db::now(), $playlistId]);
        });
    }

    private static function currentTracks(int $playlistId): array
    {
        return array_map('intval', array_column(Db::all('SELECT track_id FROM playlist_track WHERE playlist_id = ? ORDER BY position', [$playlistId]), 'track_id'));
    }

    /**
     * Which positions of the stored playlist this API user can see. A client's song
     * indexes count only those (songs in other libraries and missing files are hidden), so edits must map
     * through this, and replacing the list must keep the hidden songs.
     * @return array<int,bool> position => visible
     */
    private static function visibleMask(array $current): array
    {
        $vis = array_flip(array_map(static fn ($s) => (int) $s['id'], Lib::songsByIds($current)));
        return array_map(static fn ($tid) => isset($vis[$tid]), $current);
    }

    /** Replace the visible songs with $new, keeping hidden ones at their positions. */
    private static function replaceVisible(array $current, array $new): array
    {
        $mask = self::visibleMask($current);
        $out = array_values($new);
        foreach ($current as $pos => $tid) {
            if (!$mask[$pos]) {
                array_splice($out, min($pos, count($out)), 0, [$tid]);
            }
        }
        return $out;
    }

    public static function createPlaylist(Request $r): array
    {
        if (!(int) (Lib::$user['can_playlist'] ?? 0)) {
            throw ApiError::notAuthorised('Playlists are not enabled for this account');
        }
        $songs = self::visibleTrackIds($r->all('songId'));
        if (($pid = $r->get('playlistId')) !== null && $pid !== '') {
            $p = ($n = Lib::parseNum($pid)) !== null ? self::playlistRow($n) : null;
            if (!$p) {
                throw ApiError::notFound('Playlist not found');
            }
            if (!self::editable($p)) {
                throw ApiError::notAuthorised('Only the owner can change this playlist');
            }
            if (($name = $r->get('name')) !== null && trim($name) !== '') {
                Db::run('UPDATE playlist SET name = ? WHERE id = ?', [mb_substr(trim($name), 0, 255), $p['id']]);
            }
            $id = (int) $p['id'];
        } else {
            $name = trim($r->require('name'));
            $now = Db::now();
            $id = Db::insert("INSERT INTO playlist (owner_id, name, visibility, created_at, changed_at) VALUES (?, ?, 'private', ?, ?)", [Lib::$uid, mb_substr($name, 0, 255), $now, $now]);
        }
        self::writeTracks($id, isset($p) && $p ? self::replaceVisible(self::currentTracks($id), $songs) : $songs);
        return ['playlist' => self::full(self::playlistRow($id))];
    }

    public static function updatePlaylist(Request $r): array
    {
        $p = ($n = Lib::parseNum($r->require('playlistId'))) !== null ? self::playlistRow($n) : null;
        if (!$p) {
            throw ApiError::notFound('Playlist not found');
        }
        if (!self::editable($p)) {
            throw ApiError::notAuthorised('Only the owner can change this playlist');
        }
        $set = [];
        $params = [];
        if (($name = $r->get('name')) !== null && trim($name) !== '') {
            $set[] = 'name = ?';
            $params[] = mb_substr(trim($name), 0, 255);
        }
        if ($r->has('comment')) {
            $set[] = 'comment = ?';
            $params[] = mb_substr((string) $r->get('comment'), 0, 1000);
        }
        if ($r->has('public')) {
            $set[] = 'visibility = ?';
            $params[] = $r->bool('public') ? 'shared' : 'private';
        }
        if ($set) {
            $set[] = 'changed_at = ?';
            $params[] = Db::now();
            $params[] = $p['id'];
            Db::run('UPDATE playlist SET ' . implode(', ', $set) . ' WHERE id = ?', $params);
        }
        $remove = array_flip(array_map('intval', array_filter($r->all('songIndexToRemove'), 'ctype_digit')));
        $add = self::visibleTrackIds($r->all('songIdToAdd'));
        if ($remove || $add) {
            $tracks = [];
            $current = self::currentTracks((int) $p['id']);
            $mask = self::visibleMask($current);
            $v = 0;   // index among the songs the client sees
            foreach ($current as $pos => $tid) {
                if ($mask[$pos] && isset($remove[$v++])) {
                    continue;
                }
                $tracks[] = $tid;
            }
            self::writeTracks((int) $p['id'], array_merge($tracks, $add));
        }
        return [];
    }

    public static function deletePlaylist(Request $r): array
    {
        $p = ($n = Lib::parseNum($r->require('id'))) !== null ? self::playlistRow($n) : null;
        if (!$p) {
            throw ApiError::notFound('Playlist not found');
        }
        if (!self::editable($p)) {
            throw ApiError::notAuthorised('Only the owner can delete this playlist');
        }
        Db::run('DELETE FROM playlist WHERE id = ?', [$p['id']]);
        return [];
    }

    // --- Stars and ratings -------------------------------------------------

    /** @return list<array{0: string, 1: int}> (kind, ref_id) pairs; albums are stored on their folder. */
    private static function targets(Request $r): array
    {
        $out = [];
        foreach ($r->all('id') as $raw) {
            if (($d = Lib::parseDir($raw)) !== null) {
                if (Lib::folder($d)) {
                    $out[] = ['folder', $d];
                }
            } elseif (($n = Lib::parseNum($raw)) !== null && Lib::songsByIds([$n])) {
                $out[] = ['track', $n];
            }
        }
        foreach ($r->all('albumId') as $raw) {
            $a = ($n = Lib::parseNum($raw)) !== null ? (Lib::albumRows('a.id = ?', [$n])[0] ?? null)
                : (($d = Lib::parseDir($raw)) !== null ? (Lib::albumRows('a.folder_id = ?', [$d])[0] ?? null) : null);
            if ($a) {
                $out[] = ['folder', (int) $a['folder_id']];
            }
        }
        foreach ($r->all('artistId') as $raw) {
            if (($n = Lib::parseNum($raw)) !== null && Lib::artistRows('ar.id = ?', [$n])) {
                $out[] = ['artist', $n];
            } elseif (($d = Lib::parseDir($raw)) !== null && Lib::folder($d)) {
                $out[] = ['folder', $d];
            }
        }
        return $out;
    }

    public static function star(Request $r): array
    {
        foreach (self::targets($r) as [$kind, $ref]) {
            Db::run('INSERT IGNORE INTO star (user_id, kind, ref_id, starred_at) VALUES (?, ?, ?, ?)', [Lib::$uid, $kind, $ref, Db::now()]);
        }
        return [];
    }

    public static function unstar(Request $r): array
    {
        foreach (self::targets($r) as [$kind, $ref]) {
            Db::run('DELETE FROM star WHERE user_id = ? AND kind = ? AND ref_id = ?', [Lib::$uid, $kind, $ref]);
        }
        return [];
    }

    public static function setRating(Request $r): array
    {
        $rating = $r->int('rating', -1);
        $r->require('id');
        if ($rating < 0 || $rating > 5) {
            throw new ApiError(ApiError::GENERIC, 'rating must be 0-5');
        }
        foreach (array_slice(self::targets($r), 0, 1) as [$kind, $ref]) {
            if ($rating === 0) {
                Db::run('DELETE FROM rating WHERE user_id = ? AND kind = ? AND ref_id = ?', [Lib::$uid, $kind, $ref]);
            } else {
                Db::run('INSERT INTO rating (user_id, kind, ref_id, rating) VALUES (?, ?, ?, ?) AS n ON DUPLICATE KEY UPDATE rating = n.rating', [Lib::$uid, $kind, $ref, $rating]);
            }
            return [];
        }
        throw ApiError::notFound();
    }

    // --- Scrobble: now playing, or a play -----------------------------------

    public static function scrobble(Request $r): array
    {
        $ids = $r->all('id');
        if (!$ids) {
            throw new ApiError(ApiError::MISSING, 'Required parameter is missing: id');
        }
        $times = $r->all('time');
        $submission = $r->bool('submission', true);
        $client = mb_substr((string) (Lib::$user['client'] ?? 'unknown'), 0, 100);
        foreach ($ids as $i => $raw) {
            $tid = Lib::parseNum($raw);
            if ($tid === null || !Lib::songsByIds([$tid])) {
                continue;
            }
            if (!$submission) {
                Plays::nowPlaying(Lib::$uid, $tid, $client);
                continue;
            }
            $ms = isset($times[$i]) && ctype_digit($times[$i]) ? (int) $times[$i] : 0;
            Plays::record(Lib::$uid, $tid, $client, $ms > 0 ? intdiv($ms, 1000) : null);
        }
        return [];
    }

    // --- Bookmarks -----------------------------------------------------------

    public static function bookmarks(): array
    {
        $rows = Db::all('SELECT track_id, position_ms, comment, changed_at FROM bookmark WHERE user_id = ? ORDER BY changed_at DESC', [Lib::$uid]);
        $out = [];
        foreach ($rows as $b) {
            $song = Lib::songsByIds([(int) $b['track_id']])[0] ?? null;
            if ($song) {
                $out[] = [
                    'position' => (int) $b['position_ms'],
                    'username' => (string) Lib::$user['username'],
                    'comment' => $b['comment'],
                    'created' => Lib::date($b['changed_at']),
                    'changed' => Lib::date($b['changed_at']),
                    'entry' => $song,
                ];
            }
        }
        return ['bookmarks' => ['bookmark' => $out]];
    }

    public static function createBookmark(Request $r): array
    {
        $tid = Lib::parseNum($r->require('id'));
        if ($tid === null || !Lib::songsByIds([$tid])) {
            throw ApiError::notFound('Song not found');
        }
        $pos = $r->int('position', 0, 0);
        Db::run('INSERT INTO bookmark (user_id, track_id, position_ms, comment, changed_at) VALUES (?, ?, ?, ?, ?) AS n
                 ON DUPLICATE KEY UPDATE position_ms = n.position_ms, comment = n.comment, changed_at = n.changed_at',
            [Lib::$uid, $tid, $pos, mb_substr((string) $r->get('comment', ''), 0, 500) ?: null, Db::now()]);
        return [];
    }

    public static function deleteBookmark(Request $r): array
    {
        $tid = Lib::parseNum($r->require('id'));
        Db::run('DELETE FROM bookmark WHERE user_id = ? AND track_id = ?', [Lib::$uid, (int) $tid]);
        return [];
    }

    // --- Play queue ----------------------------------------------------------

    public static function playQueue(): array
    {
        $q = Db::one('SELECT * FROM play_queue WHERE user_id = ?', [Lib::$uid]);
        if (!$q) {
            return [];
        }
        $ids = array_column(Db::all('SELECT track_id FROM play_queue_track WHERE user_id = ? ORDER BY position', [Lib::$uid]), 'track_id');
        return ['playQueue' => [
            'current' => $q['current_track_id'] !== null ? (string) $q['current_track_id'] : null,
            'position' => (int) $q['position_ms'],
            'username' => (string) Lib::$user['username'],
            'changed' => Lib::date($q['changed_at']),
            'changedBy' => (string) ($q['changed_by'] ?? ''),
            'entry' => Lib::songsByIds($ids),
        ]];
    }

    public static function savePlayQueue(Request $r): array
    {
        $ids = self::visibleTrackIds($r->all('id'));
        $current = Lib::parseNum($r->get('current'));
        $client = mb_substr((string) (Lib::$user['client'] ?? 'unknown'), 0, 100);
        Db::tx(static function () use ($ids, $current, $r, $client): void {
            Db::run('DELETE FROM play_queue_track WHERE user_id = ?', [Lib::$uid]);
            if (!$ids) {
                Db::run('DELETE FROM play_queue WHERE user_id = ?', [Lib::$uid]);
                return;
            }
            foreach (array_chunk($ids, 500, true) as $chunk) {
                $vals = [];
                $params = [];
                foreach ($chunk as $pos => $tid) {
                    $vals[] = '(?, ?, ?)';
                    array_push($params, Lib::$uid, $pos, $tid);
                }
                Db::run('INSERT INTO play_queue_track (user_id, position, track_id) VALUES ' . implode(',', $vals), $params);
            }
            Db::run('INSERT INTO play_queue (user_id, current_track_id, position_ms, changed_at, changed_by) VALUES (?, ?, ?, ?, ?) AS n
                     ON DUPLICATE KEY UPDATE current_track_id = n.current_track_id, position_ms = n.position_ms, changed_at = n.changed_at, changed_by = n.changed_by',
                [Lib::$uid, $current !== null && in_array($current, $ids, true) ? $current : $ids[0], $r->int('position', 0, 0), Db::now(), $client]);
        });
        return [];
    }
}
