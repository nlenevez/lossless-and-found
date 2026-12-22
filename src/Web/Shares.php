<?php
declare(strict_types=1);

namespace Laf\Web;

use Laf\Audit;
use Laf\Config;
use Laf\Crypto;
use Laf\Db;

/**
 * Share links: a public link to an album, folder or playlist that
 * plays in any browser, no account needed.
 *
 *  - The token is 128 random bits; only its SHA-256 is looked up, and it is kept
 *    encrypted (secretbox) so the owner can copy the link again from Settings > Shares.
 *  - Everything is checked again on every request, as the owner: the owner must still
 *    be enabled and allowed to share, and the music must still be in a library they can
 *    use. Streams count against the owner's caps and per-hour limits.
 *  - Listening only: no downloads, no file names or paths, no owner name on the page.
 */
final class Shares
{
    public const KINDS = ['folder', 'lib_album', 'playlist'];
    /** Expiry choices: days => label (0 = never). */
    public const EXPIRY = [1 => '1 day', 7 => '1 week', 30 => '1 month', 365 => '1 year', 0 => 'Never'];
    private const MAX_TRACKS = 1000;

    public static function canShare(?array $s): bool
    {
        if (!$s) {
            return false;
        }
        return ($s['role'] ?? '') === 'admin' || (bool) Db::value('SELECT can_share FROM user WHERE id = ? AND disabled_at IS NULL', [$s['user_id']]);
    }

    /** @return array{url:string, id:int} @throws \InvalidArgumentException */
    public static function create(array $s, string $kind, int $refId, int $days): array
    {
        if (!self::canShare($s)) {
            throw new \InvalidArgumentException('Share links are not enabled for this account.');
        }
        if (!in_array($kind, self::KINDS, true) || !array_key_exists($days, self::EXPIRY)) {
            throw new \InvalidArgumentException('Unknown share.');
        }
        $uid = (int) $s['user_id'];
        $title = self::title($kind, $refId, $uid);
        if ($title === null || !self::tracks(['kind' => $kind, 'ref_id' => $refId], $uid)) {
            throw new \InvalidArgumentException('Nothing to share there.');
        }
        $token = sodium_bin2base64(random_bytes(16), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $id = Db::insert('INSERT INTO share (token_hash, token_enc, owner_id, kind, ref_id, title, created_at, expires_at) VALUES (?,?,?,?,?,?,?,?)', [
            hash('sha256', $token, true), Crypto::encrypt($token), $uid, $kind, $refId, mb_substr($title, 0, 500), Db::now(),
            $days > 0 ? gmdate('Y-m-d H:i:s', time() + $days * 86400) : null,
        ]);
        Audit::log('share_created', $uid, ['share' => $id, 'kind' => $kind, 'ref' => $refId, 'days' => $days]);
        return ['url' => self::url($token), 'id' => $id];
    }

    public static function url(string $token): string
    {
        return rtrim((string) Config::get('base_url', ''), '/') . '/share/' . $token;
    }

    /**
     * A live share by token, with its owner. Null if unknown, revoked, or the owner may
     * no longer share; ['expired' => true] once past its expiry.
     */
    public static function resolve(string $token): ?array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{22}$/', $token)) {
            return null;
        }
        $sh = Db::one('SELECT * FROM share WHERE token_hash = ? AND revoked_at IS NULL', [hash('sha256', $token, true)]);
        if (!$sh) {
            return null;
        }
        $owner = Db::one('SELECT * FROM user WHERE id = ? AND disabled_at IS NULL', [$sh['owner_id']]);
        if (!$owner || ($owner['role'] !== 'admin' && !$owner['can_share'])) {
            return null;
        }
        if ($sh['expires_at'] !== null && strtotime($sh['expires_at'] . ' UTC') < time()) {
            return ['expired' => true];
        }
        return ['share' => $sh, 'owner' => $owner];
    }

    /** What is shared, as the owner sees it now (trackRows rows). */
    public static function tracks(array $sh, int $ownerId): array
    {
        $ref = (int) $sh['ref_id'];
        $lim = 'LIMIT ' . self::MAX_TRACKS;
        switch ($sh['kind']) {
            case 'folder':
                return Library::tracksBelow($ref, $ownerId, self::MAX_TRACKS);
            case 'lib_album':
                return Library::trackRows($ownerId, 't.lib_album_id = ?', [$ref], 'COALESCE(t.disc_no, 0), COALESCE(t.track_no, 0), t.title', $lim);
            case 'playlist':
                return Playlists::get($ref, $ownerId) ? array_slice(Playlists::tracks($ref, $ownerId), 0, self::MAX_TRACKS) : [];
        }
        return [];
    }

    /** Heading for the share page and the Shares list; null if the owner can't see it. */
    public static function title(string $kind, int $refId, int $ownerId): ?string
    {
        $mfs = implode(',', Library::folders($ownerId) ?: [0]);
        return match ($kind) {
            'folder' => Db::value("SELECT name FROM folder WHERE id = ? AND present = 1 AND music_folder_id IN ($mfs)", [$refId]) ?: null,
            'lib_album' => Db::value("SELECT CONCAT(ar.name, ' – ', a.name) FROM lib_album a JOIN lib_artist ar ON ar.id = a.lib_artist_id WHERE a.id = ? AND a.music_folder_id IN ($mfs)", [$refId]) ?: null,
            'playlist' => ($p = Playlists::get($refId, $ownerId)) ? (string) $p['name'] : null,
            default => null,
        };
    }

    /** Shares for Settings > Shares: the user's own, or everyone's for an admin. */
    public static function listFor(array $s): array
    {
        $admin = ($s['role'] ?? '') === 'admin';
        $rows = Db::all('SELECT sh.id, sh.token_enc, sh.kind, sh.ref_id, sh.title, sh.created_at, sh.expires_at, sh.revoked_at, sh.visits, sh.last_visited_at, u.username AS owner
                         FROM share sh JOIN user u ON u.id = sh.owner_id' . ($admin ? '' : ' WHERE sh.owner_id = ?') . ' ORDER BY sh.revoked_at IS NOT NULL, sh.created_at DESC',
            $admin ? [] : [$s['user_id']]);
        foreach ($rows as &$r) {
            $tok = Crypto::decrypt((string) $r['token_enc']);
            $r['url'] = $tok === null ? null : self::url($tok);
            unset($r['token_enc']);
            $r['expired'] = $r['expires_at'] !== null && strtotime($r['expires_at'] . ' UTC') < time();
        }
        return $rows;
    }

    public static function revoke(int $id, array $s): bool
    {
        $admin = ($s['role'] ?? '') === 'admin';
        $n = Db::run('UPDATE share SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL' . ($admin ? '' : ' AND owner_id = ?'),
            $admin ? [Db::now(), $id] : [Db::now(), $id, $s['user_id']])->rowCount();
        if ($n) {
            Audit::log('share_revoked', (int) $s['user_id'], ['share' => $id]);
        }
        return $n > 0;
    }

    public static function visited(int $id): void
    {
        Db::run('UPDATE share SET visits = visits + 1, last_visited_at = ? WHERE id = ?', [Db::now(), $id]);
    }
}
