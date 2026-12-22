<?php
declare(strict_types=1);

namespace Laf\Web;

use Laf\Audit;
use Laf\Db;

/**
 * Playlists for the web UI: private (owner only) or shared (everyone can see and play;
 * only the owner or an admin edits; anyone can copy). Same rules as the Subsonic API.
 */
final class Playlists
{
    /** Own + shared playlists, with a 2x2 cover mosaic (first four distinct album covers). */
    public static function visible(int $userId): array
    {
        $rows = Db::all("SELECT p.id, p.name, p.comment, p.visibility, p.track_count, p.duration_s, p.changed_at, p.owner_id, u.username AS owner
                         FROM playlist p JOIN user u ON u.id = p.owner_id
                         WHERE p.owner_id = ? OR p.visibility = 'shared' ORDER BY (p.owner_id = ?) DESC, p.name", [$userId, $userId]);
        foreach ($rows as &$r) {
            $r['covers'] = array_column(Db::all('SELECT DISTINCT cv.sha1 FROM playlist_track pt JOIN track t ON t.id = pt.track_id JOIN folder f ON f.id = t.folder_id
                                                 JOIN cover cv ON cv.id = f.cover_id WHERE pt.playlist_id = ? ORDER BY pt.position LIMIT 4', [$r['id']]), 'sha1');
        }
        return $rows;
    }

    /** A playlist the user may see, or null. */
    public static function get(int $id, int $userId): ?array
    {
        return Db::one("SELECT p.*, u.username AS owner FROM playlist p JOIN user u ON u.id = p.owner_id WHERE p.id = ? AND (p.owner_id = ? OR p.visibility = 'shared')", [$id, $userId]);
    }

    public static function canEdit(array $p, array $session): bool
    {
        return (int) $p['owner_id'] === (int) $session['user_id'] || ($session['role'] ?? '') === 'admin';
    }

    public static function tracks(int $id, int $userId): array
    {
        return Library::trackRows($userId, 'pt.playlist_id = ?', [$id], 'pt.position', '', 'JOIN playlist_track pt ON pt.track_id = t.id', ', pt.position');
    }

    /** Only songs from the user's own libraries are kept. */
    public static function create(int $userId, string $name, string $visibility, array $trackIds): int
    {
        $now = Db::now();
        $id = Db::insert('INSERT INTO playlist (owner_id, name, visibility, created_at, changed_at) VALUES (?, ?, ?, ?, ?)',
            [$userId, self::cleanName($name), $visibility === 'shared' ? 'shared' : 'private', $now, $now]);
        self::setTracks($id, Library::ownIds($userId, $trackIds));
        Audit::log('playlist_created', $userId, ['id' => $id]);
        return $id;
    }

    /** Replace the whole track list (used for add, remove and reorder). Only visible tracks are kept. */
    public static function setTracks(int $id, array $trackIds): void
    {
        $ids = array_values(array_filter(array_map('intval', $trackIds), static fn ($x) => $x > 0));
        Db::tx(static function () use ($id, $ids): void {
            Db::run('DELETE FROM playlist_track WHERE playlist_id = ?', [$id]);
            foreach (array_chunk($ids, 500, true) as $chunk) {
                $vals = [];
                $args = [];
                foreach ($chunk as $pos => $tid) {
                    $vals[] = '(?, ?, ?)';
                    array_push($args, $id, $pos, $tid);
                }
                Db::run('INSERT INTO playlist_track (playlist_id, position, track_id) SELECT v.p, v.pos, v.t FROM (SELECT ? p, ? pos, ? t' . str_repeat(' UNION ALL SELECT ?, ?, ?', count($chunk) - 1) . ') v JOIN track tr ON tr.id = v.t', $args);
            }
            $agg = Db::one('SELECT COUNT(*) n, COALESCE(SUM(t.duration_s), 0) d FROM playlist_track pt JOIN track t ON t.id = pt.track_id WHERE pt.playlist_id = ?', [$id]);
            Db::run('UPDATE playlist SET track_count = ?, duration_s = ?, changed_at = ? WHERE id = ?', [$agg['n'], $agg['d'], Db::now(), $id]);
        });
    }

    /**
     * Remove/reorder from the web page. The page lists only songs this user can see
     * (playlists span libraries; missing files are hidden), so only those may move or go;
     * the others stay at their positions.
     */
    public static function setVisibleOrder(int $id, int $userId, array $newOrder): void
    {
        $current = self::trackIds($id);
        $visible = array_flip(array_map('intval', array_column(self::tracks($id, $userId), 'id')));
        $out = array_values(array_filter(array_map('intval', $newOrder), static fn ($t) => isset($visible[$t])));
        foreach ($current as $pos => $tid) {
            if (!isset($visible[$tid])) {
                array_splice($out, min($pos, count($out)), 0, [$tid]);
            }
        }
        self::setTracks($id, $out);
    }

    /** Only songs the user can see may be added. */
    public static function addVisible(int $id, int $userId, array $trackIds): void
    {
        $ids = array_values(array_filter(array_map('intval', $trackIds), static fn ($x) => $x > 0));
        if (!$ids) {
            return;
        }
        $ok = array_flip(array_map('intval', array_column(Library::trackRows($userId, 't.id IN (' . implode(',', $ids) . ')', [], 't.id'), 'id')));
        self::setTracks($id, array_merge(self::trackIds($id), array_values(array_filter($ids, static fn ($t) => isset($ok[$t])))));
    }

    public static function trackIds(int $id): array
    {
        return array_map('intval', array_column(Db::all('SELECT track_id FROM playlist_track WHERE playlist_id = ? ORDER BY position', [$id]), 'track_id'));
    }

    public static function update(int $id, string $name, ?string $comment, string $visibility): void
    {
        Db::run('UPDATE playlist SET name = ?, comment = ?, visibility = ?, changed_at = ? WHERE id = ?',
            [self::cleanName($name), $comment === null || trim($comment) === '' ? null : mb_substr(trim($comment), 0, 1000), $visibility === 'shared' ? 'shared' : 'private', Db::now(), $id]);
    }

    public static function delete(int $id, int $userId): void
    {
        Db::run('DELETE FROM playlist WHERE id = ?', [$id]);
        Audit::log('playlist_deleted', $userId, ['id' => $id]);
    }

    private static function cleanName(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        return mb_substr($name !== '' ? $name : 'New playlist', 0, 255);
    }
}
